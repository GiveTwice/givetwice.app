<?php

namespace App\Support;

use GiveTwice\ProductInfoFetcher\DataTransferObjects\ProductInfo;
use GiveTwice\ProductInfoFetcher\DataTransferObjects\TransportAttempt;
use GiveTwice\ProductInfoFetcher\Enum\FetchOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Fetches product details through Firecrawl when a shop blocks our own fetch.
 *
 * Firecrawl loads the page with its own browsers and proxies, and a language model reads the product fields from it.
 * That gets past shops like Zalando, which block our server. It does not get past bol.com.
 * A scrape with JSON extraction costs 5 credits. A scrape that returns no page costs nothing.
 */
class FirecrawlProductFetcher
{
    public function isEnabled(): bool
    {
        return filled(config('services.firecrawl.key'));
    }

    public function fetch(string $url): ProductInfo
    {
        $started = microtime(true);

        try {
            // After 90 seconds (the queue's retry_after), Redis gives the job to a second worker.
            // Our own fetch can already take 40 of those. So Firecrawl gets 30 seconds, and we wait 35 for its answer.
            $response = Http::withToken(config('services.firecrawl.key'))
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(35)
                ->post('https://api.firecrawl.dev/v2/scrape', [
                    'url' => $url,
                    'formats' => [[
                        'type' => 'json',
                        // Firecrawl makes every field required. So each field allows null, or the model invents a value on a page without a product.
                        'prompt' => 'Extract the product on this page. Set isProductPage to true only when the page shows one product a person can buy. '
                            .'For a captcha, an error page, a home page or a category page, set it to false and every other field to null. '
                            .'Use the price the buyer pays now, not a crossed-out price.',
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'isProductPage' => ['type' => 'boolean'],
                                'name' => ['type' => ['string', 'null']],
                                'description' => ['type' => ['string', 'null']],
                                'price' => ['type' => ['number', 'null']],
                                'currency' => ['type' => ['string', 'null'], 'description' => 'ISO 4217 code, like EUR'],
                                'imageUrls' => ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                        ],
                    ]],
                    'proxy' => 'auto',
                    'location' => ['country' => 'BE'],
                    'timeout' => 30000,
                ]);
        } catch (ConnectionException) {
            return $this->failure($started, null, null, 'connection_failed');
        }

        if (! $response->successful()) {
            return $this->failure($started, $response->status(), null, $response->json('code') ?? 'http_'.$response->status());
        }

        $statusCode = $response->json('data.metadata.statusCode');
        $finalUrl = $response->json('data.metadata.url');
        $attempt = $this->attempt($started, $statusCode, $finalUrl);

        if (in_array($statusCode, [404, 410], true)) {
            return new ProductInfo(finalUrl: $finalUrl, httpStatus: $statusCode, outcome: FetchOutcome::Removed, attempts: [$attempt]);
        }

        if ($statusCode >= 400) {
            return new ProductInfo(finalUrl: $finalUrl, httpStatus: $statusCode, outcome: FetchOutcome::Blocked, attempts: [$attempt]);
        }

        $product = $response->json('data.json') ?? [];
        $imageUrls = $this->imageUrls($response->json('data.metadata.ogImage'), $product['imageUrls'] ?? []);

        $result = new ProductInfo(
            name: $this->text($product['name'] ?? null),
            description: $this->text($product['description'] ?? null),
            url: $url,
            priceInCents: $this->priceInCents($product['price'] ?? null),
            priceCurrency: $this->currency($product['currency'] ?? null),
            imageUrl: $imageUrls[0] ?? null,
            allImageUrls: $imageUrls,
            finalUrl: $finalUrl,
            httpStatus: $statusCode,
            attempts: [$attempt],
        );

        if (($product['isProductPage'] ?? false) !== true) {
            return $result;
        }

        // The same rule our own fetcher uses: a product counts once it has a name, a price and a photo.
        $result->outcome = $result->hasProductData() ? FetchOutcome::Success : FetchOutcome::Incomplete;

        return $result;
    }

    private function priceInCents(mixed $price): ?int
    {
        if (! is_numeric($price)) {
            return null;
        }

        if ($price <= 0) {
            return null;
        }

        return (int) round($price * 100);
    }

    /**
     * Puts the og:image first, because the images the model picks from the page are often small thumbnails.
     *
     * @return list<string>
     */
    private function imageUrls(mixed $ogImage, mixed $pageImages): array
    {
        return collect([...(array) $ogImage, ...(array) $pageImages])
            ->filter(fn (mixed $url): bool => is_string($url) && Str::startsWith($url, ['https://', 'http://']))
            ->unique()
            ->values()
            ->all();
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return trim($value) === '' ? null : trim($value);
    }

    private function currency(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $currency = strtoupper(trim($value));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;
    }

    private function failure(float $started, ?int $statusCode, ?string $finalUrl, string $error, bool $timedOut = false): ProductInfo
    {
        return new ProductInfo(
            httpStatus: $statusCode,
            outcome: FetchOutcome::Error,
            attempts: [$this->attempt($started, $statusCode, $finalUrl, $error, $timedOut)],
        );
    }

    private function attempt(float $started, ?int $statusCode, ?string $finalUrl, ?string $error = null, bool $timedOut = false): TransportAttempt
    {
        return new TransportAttempt('firecrawl', $statusCode, $finalUrl, round((microtime(true) - $started) * 1000), $timedOut, $error);
    }
}
