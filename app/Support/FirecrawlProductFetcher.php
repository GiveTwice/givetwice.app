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
 * Firecrawl loads the page with its own browsers and proxies. A language model then reads the product fields from it.
 * That gets past shops like Zalando, which block our server. It does not get past bol.com.
 * A scrape with JSON extraction costs 5 credits. A scrape that returns no page costs nothing.
 */
class FirecrawlProductFetcher
{
    public function fetch(string $url, string $locale): ProductInfo
    {
        $started = microtime(true);

        try {
            // Horizon stops a fetch job after 120 seconds. Our own fetch can already take 40 of those,
            // and the photo downloads come after this call. So Firecrawl gets 45 seconds, and we wait 50 for its answer.
            $response = Http::withToken(config('services.firecrawl.key'))
                ->acceptJson()
                ->timeout(50)
                ->post('https://api.firecrawl.dev/v2/scrape', [
                    'url' => $url,
                    'formats' => [[
                        'type' => 'json',
                        // Firecrawl makes every field required. So each field allows null.
                        // Otherwise the model invents a value on a page without a product.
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
                    // Firecrawl's cache can hold a copy of the page fetched from another country, with that country's prices.
                    // So we always ask for a fresh page from Belgium, in the language of the person who added the gift.
                    'location' => ['country' => 'BE', 'languages' => [$locale.'-BE']],
                    'maxAge' => 0,
                    'timeout' => 45000,
                ]);
        } catch (ConnectionException) {
            return $this->failure($started, null, 'connection_failed');
        }

        if (! $response->successful()) {
            return $this->failure($started, $response->status(), $response->json('code') ?? 'http_'.$response->status());
        }

        $statusCode = $response->json('data.metadata.statusCode');
        $finalUrl = $response->json('data.metadata.url');
        $attempt = $this->attempt($started, $statusCode, $finalUrl);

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

        // Our own fetcher uses the same rule. A product only counts when it has a name, a price and a photo.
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
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }

    private function currency(mixed $value): ?string
    {
        $currency = strtoupper($this->text($value) ?? '');

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;
    }

    private function failure(float $started, ?int $statusCode, string $error): ProductInfo
    {
        return new ProductInfo(outcome: FetchOutcome::Error, attempts: [$this->attempt($started, $statusCode, null, $error)]);
    }

    private function attempt(float $started, ?int $statusCode, ?string $finalUrl, ?string $error = null): TransportAttempt
    {
        return new TransportAttempt('firecrawl', $statusCode, $finalUrl, round((microtime(true) - $started) * 1000), error: $error);
    }
}
