<?php

namespace App\Support\ShopApis;

use GiveTwice\ProductInfoFetcher\DataTransferObjects\ProductInfo;
use GiveTwice\ProductInfoFetcher\DataTransferObjects\TransportAttempt;
use GiveTwice\ProductInfoFetcher\Enum\FetchOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Fetches product details for a bol.com link through bol's Marketing Catalog API.
 *
 * bol.com blocks every request to its website from a data centre, including our proxy and Firecrawl.
 * Its affiliate API answers from anywhere, with the same title, price and photo as the product page.
 */
class BolShopApi implements ShopApi
{
    private const TOKEN_CACHE_KEY = 'bol-api-token';

    /**
     * Only product pages have a bol product id. A search page or a category page goes through the normal fetch.
     */
    public function supports(string $url): bool
    {
        if (blank(config('services.bol.client_id'))) {
            return false;
        }

        if (blank(config('services.bol.client_secret'))) {
            return false;
        }

        return $this->productPage($url) !== null;
    }

    public function fetch(string $url): ProductInfo
    {
        $page = $this->productPage($url) ?? throw new InvalidArgumentException("Not a bol.com product page: {$url}");

        $started = microtime(true);

        try {
            $catalog = $this->catalog($page['language']);
            $toEan = $catalog->get("products/{$page['bolProductId']}/to-ean");

            if (! $toEan->successful()) {
                return $this->failure($started, $toEan);
            }

            $ean = $toEan->json('ean');
            $response = $catalog->get("products/{$ean}", [
                'country-code' => $page['country'],
                'include-image' => 'true',
                'include-offer' => 'true',
                'include-rating' => 'true',
            ]);
        } catch (ConnectionException) {
            return new ProductInfo(outcome: FetchOutcome::Error, attempts: [$this->attempt($started, null, null, 'connection_failed')]);
        } catch (RequestException $exception) {
            // Only the token request throws this. bol's login can fail for a moment, so the job tries again.
            $status = $exception->response->status();

            return new ProductInfo(httpStatus: $status, outcome: FetchOutcome::Error, attempts: [$this->attempt($started, $status, null, "token_http_{$status}")]);
        }

        if (! $response->successful()) {
            return $this->failure($started, $response);
        }

        $imageUrl = $response->json('image.url');
        $imageUrls = collect([$this->largestPhoto($catalog, $ean), $imageUrl])
            ->filter(fn (mixed $url): bool => is_string($url))
            ->unique()
            ->values()
            ->all();
        $finalUrl = $response->json('url') ?? $url;

        $product = new ProductInfo(
            name: $this->text($response->json('title')),
            description: $this->text($response->json('description')),
            url: $url,
            priceInCents: $this->priceInCents($response->json('offer.price')),
            priceCurrency: 'EUR',
            imageUrl: is_string($imageUrl) ? $imageUrl : null,
            allImageUrls: $imageUrls,
            gtin: $ean,
            rating: is_numeric($response->json('rating')) ? (float) $response->json('rating') : null,
            finalUrl: $finalUrl,
            httpStatus: $response->status(),
            attempts: [$this->attempt($started, $response->status(), $finalUrl)],
        );

        // A product without an offer is out of stock, so it has no price. It then fails like any other incomplete product.
        $product->outcome = $product->hasProductData() ? FetchOutcome::Success : FetchOutcome::Incomplete;

        return $product;
    }

    /**
     * The product answer only holds a photo of 550 pixels. The media answer also has 1200 pixels,
     * which is sharper on the gift page. Without it, the 550 pixel photo is still good enough.
     */
    private function largestPhoto(PendingRequest $catalog, string $ean): ?string
    {
        try {
            $response = $catalog->get("products/{$ean}/media");
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $url = collect($response->json('images.0.renditions'))
            ->sortByDesc('width')
            ->value('url');

        return is_string($url) ? $url : null;
    }

    /**
     * Reads the bol product id, the country and the language from a link like
     * https://www.bol.com/be/nl/p/some-product/9300000116221247/.
     *
     * @return array{bolProductId: string, country: string, language: string}|null
     */
    private function productPage(string $url): ?array
    {
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');

        if (! in_array($host, ['bol.com', 'www.bol.com'], true)) {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH) ?? '';

        if (preg_match('#/p/[^/]+/(\d+)#', $path, $matches) !== 1) {
            return null;
        }

        $segments = explode('/', trim($path, '/'));

        // The API only knows French for Belgium.
        if ($segments[0] !== 'be') {
            return ['bolProductId' => $matches[1], 'country' => 'NL', 'language' => 'nl-NL'];
        }

        $language = $segments[1] === 'fr' ? 'fr-BE' : 'nl-BE';

        return ['bolProductId' => $matches[1], 'country' => 'BE', 'language' => $language];
    }

    private function catalog(string $language): PendingRequest
    {
        return Http::baseUrl('https://api.bol.com/marketing/catalog/v1/')
            ->withToken($this->accessToken())
            ->withHeaders(['Accept-Language' => $language])
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10);
    }

    /**
     * bol asks clients to reuse a token until it expires,
     * and may block an IP address that asks for a new one on every request.
     */
    private function accessToken(): string
    {
        $token = Cache::get(self::TOKEN_CACHE_KEY);

        if (is_string($token)) {
            return $token;
        }

        $response = Http::withBasicAuth(config('services.bol.client_id'), config('services.bol.client_secret'))
            ->acceptJson()
            ->timeout(10)
            ->post('https://login.bol.com/token?grant_type=client_credentials')
            ->throw();

        $token = (string) $response->json('access_token');

        // We stop using the token 30 seconds early, so it cannot expire halfway through a fetch.
        Cache::put(self::TOKEN_CACHE_KEY, $token, max(1, (int) $response->json('expires_in', 299) - 30));

        return $token;
    }

    /**
     * A 404 means bol has no such product. Anything else might pass, so the job tries again.
     */
    private function failure(float $started, Response $response): ProductInfo
    {
        if ($response->status() === 401) {
            Cache::forget(self::TOKEN_CACHE_KEY);
        }

        return new ProductInfo(
            httpStatus: $response->status(),
            outcome: $response->status() === 404 ? FetchOutcome::Removed : FetchOutcome::Error,
            attempts: [$this->attempt($started, $response->status(), null, 'http_'.$response->status())],
        );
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
     * bol sends descriptions as HTML. A gift description is plain text.
     */
    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $withBreaks = preg_replace('#<br\s*/?>|</(p|li|h[1-6]|div)>#i', "\n", $value) ?? $value;
        $text = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace("/\n{3,}/", "\n\n", preg_replace('/[ \t]+/', ' ', $text) ?? $text) ?? $text);

        return $text === '' ? null : $text;
    }

    private function attempt(float $started, ?int $statusCode, ?string $finalUrl, ?string $error = null): TransportAttempt
    {
        return new TransportAttempt('bol-api', $statusCode, $finalUrl, round((microtime(true) - $started) * 1000), error: $error);
    }
}
