<?php

namespace App\Actions;

use App\Models\Gift;
use App\Support\FirecrawlProductFetcher;
use App\Support\PublicHostsOnly;
use App\Support\ShopApis\ShopApis;
use GiveTwice\ProductInfoFetcher\DataTransferObjects\ProductInfo;
use GiveTwice\ProductInfoFetcher\DataTransferObjects\TransportAttempt;
use GiveTwice\ProductInfoFetcher\Enum\FetchOutcome;
use GiveTwice\ProductInfoFetcher\ProductInfoFetcher;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use RuntimeException;
use Spatie\SlackAlerts\Facades\SlackAlert;
use Throwable;

#[Queue('fetch')]
#[Backoff([5, 30, 60])]
class FetchGiftDetailsAction implements ShouldQueue
{
    use Queueable;

    private ?ProductInfoFetcher $fetcher = null;

    /**
     * Says whether this run only tries Firecrawl. A job queued before this flag existed has no
     * value for it in its payload, and unserializing skips the constructor, so it defaults here.
     */
    public bool $viaFirecrawl = false;

    public function __construct(public readonly Gift $gift, bool $viaFirecrawl = false)
    {
        $this->viaFirecrawl = $viaFirecrawl;
    }

    /**
     * Gives the Firecrawl run a single try, because every Firecrawl call is paid.
     */
    public function tries(): int
    {
        return $this->viaFirecrawl ? 1 : 4;
    }

    public function setFetcher(ProductInfoFetcher $fetcher): self
    {
        $this->fetcher = $fetcher;

        return $this;
    }

    public function handle(ProcessGiftImageAction $imageAction): void
    {
        if ($this->viaFirecrawl) {
            $this->fillFromFirecrawl($imageAction);

            return;
        }

        $started = microtime(true);
        $status = 'failed';
        $product = null;
        $this->gift->update(['fetch_status' => 'fetching']);

        try {
            $product = $this->fetchFromShopApi() ?? $this->withoutOtherPageDetails($this->fetchFromShopPage());

            if ($this->keepsDetails($product)) {
                $this->applyProduct($product, $imageAction);
                $status = $this->completesGift($product) ? 'completed' : 'failed';
            } else {
                $error = $this->outcomeError($product);
                if ($product->outcome === FetchOutcome::Error) {
                    throw new RuntimeException($error['summary']);
                }

                $this->markAsFailed($error);
            }
        } catch (Throwable $e) {
            $this->recordAttempt($product ? $this->outcomeError($product) : [
                'summary' => 'Unexpected: '.get_class($e),
            ]);

            throw $e;
        } finally {
            $this->logAttempt($product, $status, $started);
        }

        $imageAction->dispatchCompletedEvent($this->gift);

        if ($this->needsFirecrawl($product)) {
            $this->startFirecrawl();
        }
    }

    /**
     * Tries Firecrawl after our own fetch got no full product.
     *
     * Firecrawl often takes 30 seconds or more. So it runs in its own job, after the gift already shows what our own fetch found.
     * It only changes the gift when it finds a full product, and never the fields the user edited.
     */
    private function fillFromFirecrawl(ProcessGiftImageAction $imageAction): void
    {
        $started = microtime(true);
        $product = app(FirecrawlProductFetcher::class)->fetch($this->gift->url, $this->gift->user->preferredLocale());

        if ($product->outcome !== FetchOutcome::Success) {
            $this->logAttempt($product, 'unchanged', $started);

            return;
        }

        $this->applyProduct($product, $imageAction);
        $this->logAttempt($product, 'completed', $started);
        $imageAction->dispatchCompletedEvent($this->gift);
    }

    /**
     * Says whether Firecrawl should try the link after our own fetch.
     * Error outcomes are left out. The job retries those itself, and failed() starts Firecrawl after the last try.
     */
    private function needsFirecrawl(ProductInfo $product): bool
    {
        if ($product->outcome === FetchOutcome::Consent) {
            return ! $product->hasProductData();
        }

        return in_array($product->outcome, [FetchOutcome::Blocked, FetchOutcome::Incomplete], true);
    }

    /**
     * Starts the Firecrawl run in the background.
     * A link that a shop API answers is left alone. The API already gave the shop's own answer,
     * and Firecrawl would only pay to scrape the same shop.
     */
    private function startFirecrawl(): void
    {
        if (blank(config('services.firecrawl.key'))) {
            return;
        }

        if (app(ShopApis::class)->for($this->gift->url) !== null) {
            return;
        }

        self::dispatch($this->gift, viaFirecrawl: true);
    }

    private function logAttempt(?ProductInfo $product, string $status, float $started): void
    {
        Log::info('Gift fetch attempt', [
            'gift_id' => $this->gift->id,
            'host' => $this->gift->siteName(),
            'status' => $status,
            'outcome' => $product?->outcome->value ?? FetchOutcome::Error->value,
            'final_url' => $this->redactUrl($product?->finalUrl),
            'http_status' => $product?->httpStatus,
            'attempts' => array_map(fn (TransportAttempt $attempt): array => [
                ...$attempt->toArray(),
                'finalUrl' => $this->redactUrl($attempt->finalUrl),
            ], $product->attempts ?? []),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'attempt' => $this->attempts(),
        ]);
    }

    /**
     * Returns null when no shop API can answer for this link.
     */
    private function fetchFromShopApi(): ?ProductInfo
    {
        return app(ShopApis::class)->for($this->gift->url)?->fetch($this->gift->url);
    }

    private function fetchFromShopPage(): ProductInfo
    {
        $direct = $this->fetchDirectly();

        if ($direct === null) {
            return $this->retryFromHome($this->fetchWithFallbacks());
        }

        if (! in_array($direct->outcome, [FetchOutcome::Blocked, FetchOutcome::Error], true)) {
            return $direct;
        }

        $product = $this->fetchWithFallbacks();
        $product->attempts = [...$direct->attempts, ...$product->attempts];

        return $this->retryFromHome($product);
    }

    /**
     * Tries the link once more through the proxy at home, when the shop blocked every other route.
     * Some shops block every data-centre address, our proxy's included, but serve a home connection.
     * When the home route gets no further, the earlier result stays, so a home outage never turns
     * a blocked link into a retried error.
     */
    private function retryFromHome(ProductInfo $product): ProductInfo
    {
        if ($product->outcome !== FetchOutcome::Blocked) {
            return $product;
        }

        if (blank(config('services.gift_fetcher.home_proxy'))) {
            return $product;
        }

        $home = $this->markChallengePages($this->createHomeFetcher()->fetchResult());
        $attempts = [...$product->attempts, ...$this->relabelled($home->attempts, 'home')];

        if (in_array($home->outcome, [FetchOutcome::Blocked, FetchOutcome::Error], true)) {
            $product->attempts = $attempts;

            return $product;
        }

        $home->attempts = $attempts;

        return $home;
    }

    /**
     * @param  array<TransportAttempt>  $attempts
     * @return array<TransportAttempt>
     */
    private function relabelled(array $attempts, string $transport): array
    {
        return array_map(fn (TransportAttempt $attempt): TransportAttempt => new TransportAttempt(
            transport: $transport,
            statusCode: $attempt->statusCode,
            finalUrl: $attempt->finalUrl,
            durationMs: $attempt->durationMs,
            timedOut: $attempt->timedOut,
            error: $attempt->error,
        ), $attempts);
    }

    /**
     * Drops the details of a page the shop redirected to, because they belong to another page than the link.
     * Shops send a removed product to their home page or a category.
     * The result stays Incomplete, so Firecrawl still tries the link itself.
     */
    private function withoutOtherPageDetails(ProductInfo $product): ProductInfo
    {
        if ($product->outcome !== FetchOutcome::Incomplete) {
            return $product;
        }

        if ($product->finalUrl === null) {
            return $product;
        }

        if ($this->pageOf($product->finalUrl) === $this->pageOf($this->gift->url)) {
            return $product;
        }

        return new ProductInfo(outcome: FetchOutcome::Incomplete, finalUrl: $product->finalUrl, httpStatus: $product->httpStatus, attempts: $product->attempts);
    }

    /**
     * Returns what identifies the page a link points at: its path and its query.
     * Some shops address a product by its query, on the root or on a shared path like /index.php.
     */
    private function pageOf(string $url): string
    {
        return Uri::of($url)->path().'?'.parse_url($url, PHP_URL_QUERY);
    }

    /**
     * Asks the shop once without our proxy and without a browser, before the slower fetch through the proxy.
     * Some shops show our proxy a captcha but serve our own server. Returns null when there is no proxy to compare with.
     * It also returns null when a test set its own fetcher with setFetcher(), so the test never reaches the real shop.
     */
    private function fetchDirectly(): ?ProductInfo
    {
        if ($this->fetcher !== null) {
            return null;
        }

        if (blank(config('services.gift_fetcher.proxy'))) {
            return null;
        }

        $product = $this->markChallengePages($this->createDirectFetcher()->fetchResult());
        $product->attempts = $this->relabelled($product->attempts, 'direct');

        return $product;
    }

    private function fetchWithFallbacks(): ProductInfo
    {
        $fetcher = $this->getFetcher();
        $product = $fetcher->fetchResult();
        if ($this->shouldTryAmazonBrowser($product)) {
            $httpAttempts = $product->attempts;
            $product = $fetcher->preferHeadless()->fetchResult();
            $product->attempts = [...$httpAttempts, ...$product->attempts];
        }

        return $this->markChallengePages($product);
    }

    /**
     * Marks challenge pages that the package does not recognize as blocked.
     * Cloudflare titles its challenge page "Just a moment".
     * SHEIN shows bots its storefront, titled "... Shop Online Fashion | SHEIN", instead of the product.
     */
    private function markChallengePages(ProductInfo $product): ProductInfo
    {
        if (Str::contains($product->name ?? '', ['just a moment', 'shop online fashion'], ignoreCase: true)) {
            $product->outcome = FetchOutcome::Blocked;
        }

        return $product;
    }

    /**
     * Says whether the result completes the gift.
     * Gift cards, sold-out products and pages that hide their price have no price.
     * Their name and photo are still worth keeping.
     * Such a page needs a photo or a description, and a name other than the shop's own.
     * A storefront or a bare error page has neither.
     */
    private function completesGift(ProductInfo $product): bool
    {
        if ($product->outcome === FetchOutcome::Success) {
            return true;
        }

        if ($product->outcome !== FetchOutcome::Incomplete) {
            return false;
        }

        if (blank($product->imageUrl ?: $product->description)) {
            return false;
        }

        if (blank($product->name)) {
            return false;
        }

        $shop = Str::of((string) parse_url($this->gift->url, PHP_URL_HOST))->beforeLast('.')->afterLast('.')->lower();

        return ! $shop->exactly(Str::lower(trim($product->name)));
    }

    /**
     * Says whether the gift takes the result's details, also when they do not complete it.
     * A consent wall can still hold the full product. Its details are kept, but the gift stays failed.
     */
    private function keepsDetails(ProductInfo $product): bool
    {
        if ($this->completesGift($product)) {
            return true;
        }

        if ($product->outcome !== FetchOutcome::Consent) {
            return false;
        }

        return $product->hasProductData();
    }

    private function shouldTryAmazonBrowser(ProductInfo $product): bool
    {
        $host = strtolower(parse_url($this->gift->url, PHP_URL_HOST) ?? '');

        return $product->outcome === FetchOutcome::Blocked
            && $product->httpStatus === 200
            && count($product->attempts) === 1
            && $product->attempts[0]->transport === 'http'
            && in_array($host, [
                'amazon.com.be', 'www.amazon.com.be', 'amazon.nl', 'www.amazon.nl',
                'amazon.de', 'www.amazon.de', 'amazon.fr', 'www.amazon.fr',
            ], true);
    }

    private function applyProduct(ProductInfo $product, ProcessGiftImageAction $imageAction): void
    {
        $this->gift->getConnection()->transaction(function () use ($product): void {
            $this->gift->refreshForUpdate();
            $details = [
                'title' => $product->name ? Str::limit($product->name, 255, '') : $this->gift->title,
                'description' => $product->description ? Str::limit($product->description, 1497, '...') : $this->gift->description,
                'price_in_cents' => $product->priceInCents,
                'currency' => $product->priceCurrency ?: $this->gift->currency,
                'fetch_status' => $this->completesGift($product) ? 'completed' : 'failed',
                'fetch_error' => $this->completesGift($product) ? null : $this->outcomeError($product),
                'fetch_attempts' => $this->attempts(),
                'fetched_at' => now(),
                'rating' => $product->rating,
                'review_count' => $product->reviewCount,
            ];
            foreach ($this->gift->edited_fields ?? [] as $field) {
                unset($details[$field]);
            }
            $this->gift->update(array_filter($details, fn ($value, $field) => $value !== null || $field === 'fetch_error', ARRAY_FILTER_USE_BOTH));
        });
        $this->tryAddImageFromUrls($imageAction, $product->allImageUrls);
    }

    /** @return array{summary: string, outcome: string, status_code: ?int} */
    private function outcomeError(ProductInfo $product): array
    {
        return [
            'summary' => 'Product fetch: '.$product->outcome->value,
            'outcome' => $product->outcome->value,
            'status_code' => $product->httpStatus,
        ];
    }

    private function redactUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '');
    }

    public function failed(?Throwable $exception): void
    {
        // The gift already shows our own result. A failed Firecrawl run leaves it as it is.
        if ($this->viaFirecrawl) {
            return;
        }

        $fallback = [
            'summary' => $exception
                ? get_class($exception)
                : 'Unknown error',
        ];

        Log::error('Gift fetch permanently failed after all retries', [
            'gift_id' => $this->gift->id,
            'url' => $this->redactUrl($this->gift->url),
        ]);

        $this->markAsFailed($this->gift->fetch_error ?? $fallback);

        $adminUrl = route('admin.gifts.show', $this->gift);

        SlackAlert::message("⚠️ Gift fetch failed for <{$this->gift->url}|{$this->gift->title}> (<{$adminUrl}|#{$this->gift->id}>, owner: {$this->gift->user->email})");

        app(ProcessGiftImageAction::class)->dispatchCompletedEvent($this->gift);

        $this->startFirecrawl();
    }

    private function tryAddImageFromUrls(ProcessGiftImageAction $imageAction, array $imageUrls): void
    {
        if (in_array('image', $this->gift->fresh()->edited_fields ?? [], true)) {
            return;
        }

        foreach ($imageUrls as $imageUrl) {
            if (! Str::startsWith($imageUrl, ['https://', 'http://', '//'])) {
                continue;
            }

            $success = $imageAction->fromUrl($this->gift, $imageUrl);

            if ($success) {
                $this->gift->update(['original_image_url' => $imageUrl]);

                return;
            }
        }
    }

    private function getFetcher(): ProductInfoFetcher
    {
        return $this->fetcher ?? $this->createFetcher();
    }

    protected function createFetcher(): ProductInfoFetcher
    {
        $fetcher = $this->createDirectFetcher()->enableHeadlessFallback();
        $proxy = config('services.gift_fetcher.proxy');

        // The proxy resolves the shop itself, so it gets a plain client. A shop that only resolves from
        // Belgium, or only over IPv6, then still gets through.
        if ($proxy) {
            $fetcher->setClient(new Client)->viaProxy($proxy);
        }

        return $fetcher;
    }

    /**
     * Keeps the PublicHostsOnly client, so links to private addresses are refused before they reach
     * the home connection. The tailnet's ACL refuses the home network itself as well.
     */
    protected function createHomeFetcher(): ProductInfoFetcher
    {
        return $this->createDirectFetcher()->enableHeadlessFallback()->viaProxy(config('services.gift_fetcher.home_proxy'));
    }

    protected function createDirectFetcher(): ProductInfoFetcher
    {
        return (new ProductInfoFetcher($this->gift->url))
            // An empty proxy stops Guzzle from taking HTTP_PROXY from the environment. Through a proxy,
            // the address that PublicHostsOnly checked would not be the one the request reaches.
            ->setClient(new Client(['handler' => tap(HandlerStack::create())->push(new PublicHostsOnly), 'proxy' => '']))
            ->setUserAgent(config('services.gift_fetcher.user_agent'))
            ->setTimeout(15)
            ->setConnectTimeout(10)
            ->withExtraHeaders([
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Cache-Control' => 'max-age=0',
                'Sec-CH-UA' => '"Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"',
                'Sec-CH-UA-Mobile' => '?0',
                'Sec-CH-UA-Platform' => '"macOS"',
                'Sec-Fetch-Dest' => 'document',
                'Sec-Fetch-Mode' => 'navigate',
                'Sec-Fetch-Site' => 'none',
                'Sec-Fetch-User' => '?1',
                'Upgrade-Insecure-Requests' => '1',
            ]);
    }

    private function markAsFailed(array $error): void
    {
        $this->gift->update([
            'title' => $this->gift->title ?: $this->gift->suggestedTitle(),
            'fetch_status' => 'failed',
            'fetch_error' => $error,
            'fetch_attempts' => $this->attempts(),
            'fetched_at' => now(),
        ]);
    }

    private function recordAttempt(array $error): void
    {
        $this->gift->update([
            'fetch_error' => $error,
            'fetch_attempts' => $this->attempts(),
        ]);
    }
}
