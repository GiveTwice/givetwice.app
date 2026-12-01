<?php

use App\Actions\FetchGiftDetailsAction;
use App\Actions\ProcessGiftImageAction;
use App\Events\GiftFetchCompleted;
use App\Models\Gift;
use App\Models\User;
use GiveTwice\ProductInfoFetcher\DataTransferObjects\ProductInfo;
use GiveTwice\ProductInfoFetcher\DataTransferObjects\TransportAttempt;
use GiveTwice\ProductInfoFetcher\Enum\FetchOutcome;
use GiveTwice\ProductInfoFetcher\HeadlessBrowser\HeadlessFetcher;
use GiveTwice\ProductInfoFetcher\HeadlessBrowser\HeadlessFetchResult;
use GiveTwice\ProductInfoFetcher\ProductInfoFetcher;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Spatie\SlackAlerts\Facades\SlackAlert;

beforeEach(function () {
    Queue::fake();
    Event::fake([GiftFetchCompleted::class]);
});

function mockFetcher(ProductInfo $productInfo): ProductInfoFetcher
{
    $fetcher = Mockery::mock(ProductInfoFetcher::class);
    $fetcher->shouldReceive('fetchResult')->once()->andReturn($productInfo);

    return $fetcher;
}

function mockFetcherThrows(Throwable $exception): ProductInfoFetcher
{
    $fetcher = Mockery::mock(ProductInfoFetcher::class);
    $fetcher->shouldReceive('fetchResult')->andThrow($exception);

    return $fetcher;
}

function firecrawlProduct(array $json, int $statusCode = 200, ?string $ogImage = null): array
{
    return ['success' => true, 'data' => [
        'json' => [
            'isProductPage' => true,
            'name' => 'Product',
            'description' => null,
            'price' => 19.99,
            'currency' => 'EUR',
            'imageUrls' => ['https://img.example/product.jpg'],
            ...$json,
        ],
        'metadata' => ['statusCode' => $statusCode, 'url' => 'https://shop.example/product', 'ogImage' => $ogImage],
    ]];
}

function fakeBolApi(array $product = [], array $responses = []): void
{
    Http::fake([
        'login.bol.com/token*' => Http::response(['access_token' => 'bol-token', 'token_type' => 'Bearer', 'expires_in' => 299]),
        'api.bol.com/marketing/catalog/v1/products/*/to-ean' => Http::response(['ean' => '9789002279998']),
        'api.bol.com/marketing/catalog/v1/products/*/media' => Http::response(['ean' => '9789002279998', 'images' => [
            ['order' => 2, 'renditions' => [
                ['width' => 1200, 'height' => 1200, 'url' => 'https://media.s-bol.com/def/1200x1200.jpg'],
            ]],
            ['order' => 1, 'renditions' => [
                ['width' => 550, 'height' => 778, 'url' => 'https://media.s-bol.com/abc/550x778.jpg'],
                ['width' => 848, 'height' => 1200, 'url' => 'https://media.s-bol.com/abc/848x1200.jpg'],
                ['width' => 42, 'height' => 60, 'url' => 'https://media.s-bol.com/abc/42x60.jpg'],
            ]],
        ]]),
        'api.bol.com/marketing/catalog/v1/products/*' => Http::response([
            'title' => 'De Buurtpolitie 19 - Hotel Edelweiss',
            'description' => '<h3>Het team van de buurtpolitie &amp; een hotel.</h3><p>Spannend!</p>',
            'url' => 'https://www.bol.com/be/nl/p/de-buurtpolitie-19-hotel-edelweiss/9300000116221247/',
            'image' => ['mimeType' => 'image/jpeg', 'width' => 550, 'height' => 778, 'url' => 'https://media.s-bol.com/abc/550x778.jpg'],
            'rating' => 4.6,
            'offer' => ['price' => 7.99, 'deliveryDescription' => 'Op voorraad'],
            ...$product,
        ]),
        ...$responses,
    ]);
}

function actionWithFetchers(Gift $gift, Response $direct, ?Response $proxied = null, ?Response $home = null): FetchGiftDetailsAction
{
    return new class($gift, $direct, $proxied, $home) extends FetchGiftDetailsAction
    {
        public function __construct(Gift $gift, private Response $direct, private ?Response $proxied, private ?Response $home)
        {
            parent::__construct($gift);
        }

        protected function createHomeFetcher(): ProductInfoFetcher
        {
            return (new ProductInfoFetcher($this->gift->url))->setClient(new Client(['handler' => HandlerStack::create(new MockHandler(array_filter([$this->home])))]));
        }

        protected function createDirectFetcher(): ProductInfoFetcher
        {
            return (new ProductInfoFetcher($this->gift->url))->setClient(new Client(['handler' => HandlerStack::create(new MockHandler([$this->direct]))]));
        }

        protected function createFetcher(): ProductInfoFetcher
        {
            return (new ProductInfoFetcher($this->gift->url))->setClient(new Client(['handler' => HandlerStack::create(new MockHandler(array_filter([$this->proxied])))]));
        }
    };
}

function mockImageAction(bool $fromUrlSuccess = false): ProcessGiftImageAction
{
    $imageAction = Mockery::mock(ProcessGiftImageAction::class);
    $imageAction->shouldReceive('fromUrl')->andReturn($fromUrlSuccess);
    $imageAction->shouldReceive('dispatchCompletedEvent');

    return $imageAction;
}

describe('FetchGiftDetailsAction', function () {

    describe('job configuration', function () {
        it('runs on the fetch queue', function () {
            $gift = Gift::factory()->for(User::factory())->create();

            FetchGiftDetailsAction::dispatch($gift);

            Queue::assertPushedOn('fetch', FetchGiftDetailsAction::class);
        });

        it('runs a job queued before the Firecrawl flag existed as an ordinary fetch', function () {
            $job = (new ReflectionClass(FetchGiftDetailsAction::class))->newInstanceWithoutConstructor();

            expect($job->viaFirecrawl)->toBeFalse()->and($job->tries())->toBe(4);
        });
    });

    describe('successful fetch', function () {
        it('sets fetch_status to fetching before making request', function () {
            $gift = Gift::factory()->for(User::factory())->create(['fetch_status' => 'pending']);

            $statusDuringFetch = null;
            $fetcher = Mockery::mock(ProductInfoFetcher::class);
            $fetcher->shouldReceive('fetchResult')->andReturnUsing(function () use ($gift, &$statusDuringFetch) {
                $statusDuringFetch = $gift->fresh()->fetch_status;

                return new ProductInfo(outcome: FetchOutcome::Success, name: 'Test');
            });

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction());

            expect($statusDuringFetch)->toBe('fetching');
        });

        it('updates gift with fetched product details', function () {
            $gift = Gift::factory()->for(User::factory())->create([
                'title' => 'Original Title',
                'description' => null,
                'price_in_cents' => null,
            ]);

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success,
                name: 'Fetched Product Name',
                description: 'Fetched description',
                priceInCents: 4999,
                priceCurrency: 'USD',
            ));

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction());

            expect($gift->fresh())
                ->title->toBe('Fetched Product Name')
                ->description->toBe('Fetched description')
                ->price_in_cents->toBe(4999)
                ->currency->toBe('USD');
        });

        it('updates rating and review count when available', function () {
            $gift = Gift::factory()->for(User::factory())->create([
                'rating' => null,
                'review_count' => null,
            ]);

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success,
                name: 'Product',
                rating: 4.5,
                reviewCount: 127,
            ));

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction());

            expect($gift->fresh())
                ->rating->toBe('4.5')
                ->review_count->toBe(127);
        });

        it('sets fetch_status to completed', function () {
            $gift = Gift::factory()->for(User::factory())->create();

            (new FetchGiftDetailsAction($gift))
                ->setFetcher(mockFetcher(new ProductInfo(outcome: FetchOutcome::Success, name: 'Test')))
                ->handle(mockImageAction());

            expect($gift->fresh()->fetch_status)->toBe('completed');
        });

        it('sets fetched_at timestamp', function () {
            $gift = Gift::factory()->for(User::factory())->create(['fetched_at' => null]);

            (new FetchGiftDetailsAction($gift))
                ->setFetcher(mockFetcher(new ProductInfo(outcome: FetchOutcome::Success, name: 'Test')))
                ->handle(mockImageAction());

            expect($gift->fresh()->fetched_at)->not->toBeNull();
        });

        it('clears fetch_error on success', function () {
            $gift = Gift::factory()->for(User::factory())->create([
                'fetch_error' => ['summary' => 'Previous error'],
                'fetch_attempts' => 2,
            ]);

            (new FetchGiftDetailsAction($gift))
                ->setFetcher(mockFetcher(new ProductInfo(outcome: FetchOutcome::Success, name: 'Test')))
                ->handle(mockImageAction());

            expect($gift->fresh())
                ->fetch_error->toBeNull()
                ->fetch_status->toBe('completed');
        });

        it('dispatches completed event', function () {
            $gift = Gift::factory()->for(User::factory())->create();

            $imageAction = Mockery::mock(ProcessGiftImageAction::class);
            $imageAction->shouldReceive('fromUrl')->andReturn(false);
            $imageAction->shouldReceive('dispatchCompletedEvent')->once();

            (new FetchGiftDetailsAction($gift))
                ->setFetcher(mockFetcher(new ProductInfo(outcome: FetchOutcome::Success, name: 'Test')))
                ->handle($imageAction);
        });
    });

    describe('data handling', function () {
        it('truncates long descriptions to 1500 characters', function () {
            $gift = Gift::factory()->for(User::factory())->create();

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success,
                name: 'Test',
                description: str_repeat('a', 2000),
            ));

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction());

            expect(strlen($gift->fresh()->description))->toBe(1500); // 1497 + '...'
        });

        it('keeps original title if fetched title is empty', function () {
            $gift = Gift::factory()->for(User::factory())->create(['title' => 'My Original Title']);

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success, name: '', priceInCents: 1500));

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction());

            expect($gift->fresh()->title)->toBe('My Original Title');
        });

        it('keeps original description if fetched description is null', function () {
            $gift = Gift::factory()->for(User::factory())->create(['description' => 'My original description']);

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success, name: 'Test', description: null));

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction());

            expect($gift->fresh()->description)->toBe('My original description');
        });

        it('keeps original currency if fetched currency is null', function () {
            $gift = Gift::factory()->for(User::factory())->create(['currency' => 'EUR']);

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success, name: 'Test', priceInCents: 1999, priceCurrency: null));

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction());

            expect($gift->fresh()->currency)->toBe('EUR');
        });
    });

    describe('image handling', function () {
        it('tries to add image from fetched URLs', function () {
            $gift = Gift::factory()->for(User::factory())->create();

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success,
                name: 'Test',
                allImageUrls: ['https://example.com/product.jpg'],
            ));

            $imageAction = Mockery::mock(ProcessGiftImageAction::class);
            $imageAction->shouldReceive('fromUrl')
                ->withArgs(fn ($g, $url) => $g->id === $gift->id && $url === 'https://example.com/product.jpg')
                ->once()
                ->andReturn(true);
            $imageAction->shouldReceive('dispatchCompletedEvent');

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle($imageAction);
        });

        it('updates original_image_url when image download succeeds', function () {
            $gift = Gift::factory()->for(User::factory())->create(['original_image_url' => null]);

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success,
                name: 'Test',
                allImageUrls: ['https://example.com/success.jpg'],
            ));

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction(fromUrlSuccess: true));

            expect($gift->fresh()->original_image_url)->toBe('https://example.com/success.jpg');
        });

        it('does not update original_image_url when image download fails', function () {
            $gift = Gift::factory()->for(User::factory())->create(['original_image_url' => null]);

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success,
                name: 'Test',
                allImageUrls: ['https://example.com/fail.jpg'],
            ));

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle(mockImageAction(fromUrlSuccess: false));

            expect($gift->fresh()->original_image_url)->toBeNull();
        });

        it('tries multiple images until one succeeds', function () {
            $gift = Gift::factory()->for(User::factory())->create(['original_image_url' => null]);

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success,
                name: 'Test',
                allImageUrls: [
                    'https://example.com/first.jpg',
                    'https://example.com/second.jpg',
                    'https://example.com/third.jpg',
                ],
            ));

            $imageAction = Mockery::mock(ProcessGiftImageAction::class);
            $imageAction->shouldReceive('fromUrl')
                ->with($gift, 'https://example.com/first.jpg')
                ->once()
                ->andReturn(false);
            $imageAction->shouldReceive('fromUrl')
                ->with($gift, 'https://example.com/second.jpg')
                ->once()
                ->andReturn(true);
            $imageAction->shouldReceive('dispatchCompletedEvent');

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle($imageAction);

            expect($gift->fresh()->original_image_url)->toBe('https://example.com/second.jpg');
        });

        it('skips image URLs that are empty or not web addresses', function () {
            $gift = Gift::factory()->for(User::factory())->create();

            $fetcher = mockFetcher(new ProductInfo(outcome: FetchOutcome::Success,
                name: 'Test',
                allImageUrls: ['', null, 'false', 'https://example.com/valid.jpg'],
            ));

            $imageAction = Mockery::mock(ProcessGiftImageAction::class);
            $imageAction->shouldReceive('fromUrl')
                ->with($gift, 'https://example.com/valid.jpg')
                ->once()
                ->andReturn(true);
            $imageAction->shouldReceive('dispatchCompletedEvent');

            (new FetchGiftDetailsAction($gift))
                ->setFetcher($fetcher)
                ->handle($imageAction);
        });
    });

    describe('outcomes', function () {
        it('uses package detection for HTTP walls, removed pages and storefronts', function (int $status, string $html, string $outcome) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://example.com/product']);
            $http = new MockHandler([new Response($status, [], $html)]);
            $fetcher = (new ProductInfoFetcher($gift->url))->setClient(new Client(['handler' => HandlerStack::create($http)]));
            $images = Mockery::mock(ProcessGiftImageAction::class);
            $images->shouldNotReceive('fromUrl');
            $images->shouldReceive('dispatchCompletedEvent')->once();

            (new FetchGiftDetailsAction($gift))->setFetcher($fetcher)->handle($images);

            expect($http->count())->toBe(0);
            expect($gift->fresh())->fetch_status->toBe('failed')->title->toBe($gift->suggestedTitle())
                ->fetch_error->toHaveKey('outcome', $outcome);
        })->with([
            'access denied' => [200, '<title>Access denied</title>', 'blocked'],
            'robot check' => [200, '<title>Robot Check</title>', 'blocked'],
            'captcha' => [200, '<h1>CAPTCHA</h1>', 'blocked'],
            'forbidden' => [403, '<h1>Forbidden</h1>', 'blocked'],
            'rate limited' => [429, '<h1>Too many requests</h1>', 'blocked'],
            'consent' => [200, '<h1>Before you continue</h1>', 'consent'],
            'not found' => [404, '<title>Not found</title>', 'removed'],
            'gone' => [410, '<title>Gone</title>', 'removed'],
            'storefront' => [200, '<title>Welcome to our storefront</title>', 'incomplete'],
        ]);

        it('keeps the name and photo of a product page without a price', function (string $url, string $finalUrl) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => $url]);
            $product = new ProductInfo(name: 'Cadeaubon', description: 'Kies zelf het bedrag.', imageUrl: 'https://shop.example/bon.jpg',
                allImageUrls: ['https://shop.example/bon.jpg'], finalUrl: $finalUrl, httpStatus: 200, outcome: FetchOutcome::Incomplete);

            (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher($product))->handle(mockImageAction(fromUrlSuccess: true));

            expect($gift->fresh())->fetch_status->toBe('completed')->title->toBe('Cadeaubon')
                ->description->toBe('Kies zelf het bedrag.')->price_in_cents->toBeNull()
                ->original_image_url->toBe('https://shop.example/bon.jpg')->fetch_error->toBeNull();
        })->with([
            'a product page' => ['https://shop.example/cadeaubon/', 'https://shop.example/cadeaubon'],
            'a product addressed by a query string' => ['https://shop.example/?product=bon', 'https://shop.example/?product=bon'],
        ]);

        it('does not keep a page without a price that only names the shop', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.zalando.be/rayi-small-wallet-beige-ab1234.html', 'title' => 'My wish']);
            $product = new ProductInfo(name: 'Zalando', imageUrl: 'https://www.zalando.be/logo.png', finalUrl: $gift->url, httpStatus: 200, outcome: FetchOutcome::Incomplete);
            $images = Mockery::mock(ProcessGiftImageAction::class);
            $images->shouldNotReceive('fromUrl');
            $images->shouldReceive('dispatchCompletedEvent')->once();

            (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher($product))->handle($images);

            expect($gift->fresh())->fetch_status->toBe('failed')->title->toBe('My wish');
        });

        it('ignores a page without a price that is not the page the link asked for', function (string $finalUrl, string $url = 'https://shop.example/product/123') {
            config(['services.firecrawl.key' => 'fc-test']);
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => $url, 'title' => 'My wish']);
            $product = new ProductInfo(name: 'Online shop', imageUrl: 'https://shop.example/logo.png',
                finalUrl: $finalUrl, httpStatus: 200, outcome: FetchOutcome::Incomplete);
            $images = Mockery::mock(ProcessGiftImageAction::class);
            $images->shouldNotReceive('fromUrl');
            $images->shouldReceive('dispatchCompletedEvent')->once();

            (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher($product))->handle($images);

            expect($gift->fresh())->fetch_status->toBe('failed')->title->toBe('My wish');
            Queue::assertPushed(FetchGiftDetailsAction::class, fn (FetchGiftDetailsAction $job): bool => $job->viaFirecrawl);
        })->with([
            'redirected to the home page' => 'https://shop.example/',
            'redirected to a category' => 'https://shop.example/c/lamps',
            'a root link redirected to the home page' => ['https://shop.example/', 'https://shop.example/?product=bon'],
            'a product route redirected to a category route' => ['https://shop.example/index.php?route=product/category&path=7', 'https://shop.example/index.php?route=product/product&product_id=42'],
        ]);

        it('finishes terminal outcomes without retrying or importing page metadata', function (FetchOutcome $outcome, ?int $status) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['title' => 'My wish']);
            $images = Mockery::mock(ProcessGiftImageAction::class);
            $images->shouldNotReceive('fromUrl');
            $images->shouldReceive('dispatchCompletedEvent')->once();
            $product = new ProductInfo(name: 'Wall title', outcome: $outcome, httpStatus: $status);

            (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher($product))->handle($images);

            expect($gift->fresh())->fetch_status->toBe('failed')
                ->title->toBe('My wish')->fetch_attempts->toBe(1)
                ->fetched_at->not->toBeNull()
                ->fetch_error->toEqual(['summary' => 'Product fetch: '.$outcome->value, 'outcome' => $outcome->value, 'status_code' => $status]);
        })->with([
            'forbidden' => [FetchOutcome::Blocked, 403],
            'rate limited' => [FetchOutcome::Blocked, 429],
            'challenge' => [FetchOutcome::Blocked, 200],
            'consent' => [FetchOutcome::Consent, 200],
            'removed' => [FetchOutcome::Removed, 404],
            'gone' => [FetchOutcome::Removed, 410],
        ]);

        it('retries error outcomes including transport timeouts', function (?int $status, bool $timedOut) {
            $gift = Gift::factory()->pending()->for(User::factory())->create();
            $images = Mockery::mock(ProcessGiftImageAction::class);
            $images->shouldNotReceive('dispatchCompletedEvent');
            $product = new ProductInfo(outcome: FetchOutcome::Error, httpStatus: $status,
                attempts: [new TransportAttempt('http', $status, $gift->url, 15, $timedOut, 'http_error')]);

            expect(fn () => (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher($product))->handle($images))
                ->toThrow(RuntimeException::class, 'Product fetch: error');
            expect($gift->fresh())->fetch_status->toBe('fetching')->fetch_attempts->toBe(1)
                ->fetch_error->toHaveKey('outcome', 'error');
        })->with([[500, false], [503, false], [null, true], [null, false]]);

        it('marks an exhausted error as failed and emits the completion event', function () {
            $gift = Gift::factory()->fetching()->for(User::factory())->create([
                'fetch_error' => ['summary' => 'Product fetch: error', 'outcome' => 'error'],
            ]);
            SlackAlert::shouldReceive('message')->once();

            (new FetchGiftDetailsAction($gift))->failed(new RuntimeException('Product fetch: error'));

            expect($gift->fresh())->fetch_status->toBe('failed')->fetched_at->not->toBeNull();
            Event::assertDispatched(GiftFetchCompleted::class);
        });

        it('records unexpected failures without leaking exception URLs', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create();
            $exception = new RuntimeException('Failed https://example.com?secret=value#private');
            Log::spy();

            expect(fn () => (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcherThrows($exception))->handle(mockImageAction()))
                ->toThrow(RuntimeException::class);

            expect($gift->fresh())->fetch_status->toBe('fetching')
                ->fetch_error->toBe(['summary' => 'Unexpected: RuntimeException']);
            Log::shouldHaveReceived('info')->with('Gift fetch attempt', Mockery::on(fn (array $data): bool => $data['outcome'] === 'error' && ! str_contains(json_encode($data), 'secret')))->once();
        });

        it('accepts usable data from a timed out browser without retrying and logs redacted transport diagnostics', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://example.com/product?token=input#private']);
            $product = new ProductInfo(name: 'Product', priceInCents: 0, imageUrl: 'https://example.com/image.jpg',
                outcome: FetchOutcome::Success, finalUrl: 'https://user:password@example.com/final?token=final#private', httpStatus: 200,
                attempts: [
                    new TransportAttempt('http', 403, 'https://example.com/product?token=http#private', 12),
                    new TransportAttempt('browser', 200, 'https://example.com/final?token=browser#private', 15000, true, 'navigation_timeout'),
                ]);
            Log::spy();

            (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher($product))->handle(mockImageAction());

            expect($gift->fresh())->fetch_status->toBe('completed')->price_in_cents->toBe(0);
            Log::shouldHaveReceived('info')->with('Gift fetch attempt', Mockery::on(fn (array $data): bool => $data['outcome'] === 'success' && $data['http_status'] === 200
                && $data['final_url'] === 'https://example.com/final'
                && $data['attempts'] === [
                    ['transport' => 'http', 'statusCode' => 403, 'finalUrl' => 'https://example.com/product', 'durationMs' => 12.0, 'timedOut' => false, 'error' => null],
                    ['transport' => 'browser', 'statusCode' => 200, 'finalUrl' => 'https://example.com/final', 'durationMs' => 15000.0, 'timedOut' => true, 'error' => 'navigation_timeout'],
                ] && ! str_contains(json_encode($data), 'token') && ! str_contains(json_encode($data), 'password')))->once();
        });

        it('keeps safeguards for titles the package does not recognize', function (string $title) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['title' => 'My wish']);
            (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher(new ProductInfo(name: $title, outcome: FetchOutcome::Success)))
                ->handle(mockImageAction());
            expect($gift->fresh())->title->toBe('My wish')->fetch_status->toBe('failed');
        })->with(['Just a moment', "Women's & Men's Clothing, Shop Online Fashion | SHEIN"]);
    });

    describe('Firecrawl fallback', function () {
        beforeEach(function () {
            config(['services.firecrawl.key' => 'fc-test']);
        });

        it('finishes the gift right away and leaves Firecrawl to a background job', function (ProductInfo $product, string $status) {
            $gift = Gift::factory()->pending()->for(User::factory())->create();
            Http::fake();

            (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher($product))->handle(mockImageAction());

            Http::assertNothingSent();
            expect($gift->fresh()->fetch_status)->toBe($status);
            Queue::assertPushed(FetchGiftDetailsAction::class, fn (FetchGiftDetailsAction $job): bool => $job->viaFirecrawl && $job->gift->is($gift));
        })->with([
            'blocked' => [fn () => new ProductInfo(outcome: FetchOutcome::Blocked, httpStatus: 403), 'failed'],
            'incomplete' => [fn () => new ProductInfo(outcome: FetchOutcome::Incomplete), 'failed'],
            'no price' => [fn () => new ProductInfo(name: 'Cadeaubon', imageUrl: 'https://img.example/bon.jpg', outcome: FetchOutcome::Incomplete), 'completed'],
            'consent without product data' => [fn () => new ProductInfo(name: 'Cookie wall', outcome: FetchOutcome::Consent), 'failed'],
            'unrecognized challenge title' => [fn () => new ProductInfo(name: 'Just a moment', outcome: FetchOutcome::Success), 'failed'],
        ]);

        it('does not start Firecrawl when our own fetch settles the gift', function (ProductInfo $product) {
            $gift = Gift::factory()->pending()->for(User::factory())->create();

            (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher($product))->handle(mockImageAction());

            Queue::assertNotPushed(FetchGiftDetailsAction::class, fn (FetchGiftDetailsAction $job): bool => $job->viaFirecrawl);
        })->with([
            'success' => fn () => new ProductInfo(name: 'Product', outcome: FetchOutcome::Success),
            'removed' => fn () => new ProductInfo(outcome: FetchOutcome::Removed, httpStatus: 404),
            'consent with product data' => fn () => new ProductInfo(name: 'Product', priceInCents: 100, imageUrl: 'https://img.example/a.jpg', outcome: FetchOutcome::Consent),
        ]);

        it('does not start Firecrawl while the job will retry an error', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create();

            expect(fn () => (new FetchGiftDetailsAction($gift))->setFetcher(mockFetcher(new ProductInfo(outcome: FetchOutcome::Error)))->handle(mockImageAction()))
                ->toThrow(RuntimeException::class);

            Queue::assertNotPushed(FetchGiftDetailsAction::class, fn (FetchGiftDetailsAction $job): bool => $job->viaFirecrawl);
        });

        it('does not start Firecrawl without an API key', function () {
            config(['services.firecrawl.key' => null]);
            $gift = Gift::factory()->pending()->for(User::factory())->create();

            (new FetchGiftDetailsAction($gift))
                ->setFetcher(mockFetcher(new ProductInfo(outcome: FetchOutcome::Blocked, httpStatus: 403)))
                ->handle(mockImageAction());

            Queue::assertNotPushed(FetchGiftDetailsAction::class, fn (FetchGiftDetailsAction $job): bool => $job->viaFirecrawl);
            expect($gift->fresh())->fetch_status->toBe('failed');
        });

        it('leaves a link that a shop API answers to that API', function () {
            config(['services.bol.client_id' => 'bol-id', 'services.bol.client_secret' => 'bol-secret']);
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/be/nl/p/product/9300000116221247/']);
            fakeBolApi(['offer' => null]);
            SlackAlert::shouldReceive('message')->once();

            (new FetchGiftDetailsAction($gift))->handle(mockImageAction());
            (new FetchGiftDetailsAction($gift))->failed(new RuntimeException('Product fetch: error'));

            Queue::assertNotPushed(FetchGiftDetailsAction::class, fn (FetchGiftDetailsAction $job): bool => $job->viaFirecrawl);
        });

        it('starts Firecrawl after the last retry of an error', function () {
            $gift = Gift::factory()->fetching()->for(User::factory())->create();
            SlackAlert::shouldReceive('message')->once();

            (new FetchGiftDetailsAction($gift))->failed(new RuntimeException('Product fetch: error'));

            Queue::assertPushed(FetchGiftDetailsAction::class, fn (FetchGiftDetailsAction $job): bool => $job->viaFirecrawl);
        });

        it('fills the gift from Firecrawl in the background', function () {
            $gift = Gift::factory()->for(User::factory()->state(['locale_preference' => 'nl']))->create([
                'url' => 'https://shop.example/product', 'fetch_status' => 'failed', 'title' => 'Product',
            ]);
            Http::fake(['api.firecrawl.dev/*' => Http::response(firecrawlProduct([
                'name' => ' AIR FORCE 1 ',
                'price' => 99.95,
                'currency' => 'eur',
                'imageUrls' => ['https://img.example/thumb.jpg'],
            ], ogImage: 'https://img.example/og.jpg'))]);
            $images = Mockery::mock(ProcessGiftImageAction::class);
            $images->shouldReceive('fromUrl')->with(Mockery::any(), 'https://img.example/og.jpg')->once()->andReturn(true);
            $images->shouldReceive('dispatchCompletedEvent')->once();

            (new FetchGiftDetailsAction($gift, viaFirecrawl: true))->handle($images);

            expect($gift->fresh())
                ->fetch_status->toBe('completed')
                ->title->toBe('AIR FORCE 1')
                ->price_in_cents->toBe(9995)
                ->currency->toBe('EUR')
                ->original_image_url->toBe('https://img.example/og.jpg');
            Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer fc-test')
                && $request['url'] === $gift->url
                && $request['location']['languages'] === ['nl-BE']);
        });

        it('leaves the gift as it was when Firecrawl gets no product either', function (mixed $response) {
            $gift = Gift::factory()->for(User::factory())->create([
                'title' => 'Cadeaubon', 'fetch_status' => 'completed', 'price_in_cents' => null,
            ]);
            Http::fake(['api.firecrawl.dev/*' => $response]);
            $images = Mockery::mock(ProcessGiftImageAction::class);
            $images->shouldNotReceive('fromUrl');
            $images->shouldNotReceive('dispatchCompletedEvent');

            (new FetchGiftDetailsAction($gift, viaFirecrawl: true))->handle($images);

            expect($gift->fresh())->fetch_status->toBe('completed')->title->toBe('Cadeaubon');
            Queue::assertNotPushed(FetchGiftDetailsAction::class, fn (FetchGiftDetailsAction $job): bool => $job->viaFirecrawl);
        })->with([
            'out of credits' => fn () => Http::response(['success' => false, 'code' => 'insufficient_credits'], 402),
            'connection failure' => fn () => Http::failedConnection(),
            'server error' => fn () => Http::response(['success' => false, 'code' => 'UNKNOWN_ERROR'], 500),
            'shop answered 403' => fn () => Http::response(firecrawlProduct(['name' => 'Access denied'], 403)),
            'not a product page' => fn () => Http::response(firecrawlProduct(['isProductPage' => false])),
            'no product name' => fn () => Http::response(firecrawlProduct(['name' => ''])),
            'no price' => fn () => Http::response(firecrawlProduct(['price' => null])),
            'zero price' => fn () => Http::response(firecrawlProduct(['price' => 0])),
            'no photo' => fn () => Http::response(firecrawlProduct(['imageUrls' => []])),
        ]);

        it('does not mark the gift failed when the background run crashes', function () {
            $gift = Gift::factory()->for(User::factory())->create(['title' => 'Cadeaubon', 'fetch_status' => 'completed']);
            SlackAlert::shouldReceive('message')->never();

            (new FetchGiftDetailsAction($gift, viaFirecrawl: true))->failed(new RuntimeException('boom'));

            expect($gift->fresh()->fetch_status)->toBe('completed');
        });
    });

    describe('bol.com API', function () {
        beforeEach(function () {
            config(['services.bol.client_id' => 'bol-id', 'services.bol.client_secret' => 'bol-secret']);
        });

        it('fills a bol.com gift from the API without fetching the shop', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create([
                'url' => 'https://www.bol.com/be/nl/p/de-buurtpolitie-19-hotel-edelweiss/9300000116221247/',
            ]);
            fakeBolApi();
            $fetcher = Mockery::mock(ProductInfoFetcher::class);
            $fetcher->shouldNotReceive('fetchResult');
            Log::spy();

            (new FetchGiftDetailsAction($gift))->setFetcher($fetcher)->handle(mockImageAction(fromUrlSuccess: true));

            expect($gift->fresh())
                ->fetch_status->toBe('completed')
                ->title->toBe('De Buurtpolitie 19 - Hotel Edelweiss')
                ->description->toBe("Het team van de buurtpolitie & een hotel.\nSpannend!")
                ->price_in_cents->toBe(799)
                ->rating->toEqual(4.6)
                ->original_image_url->toBe('https://media.s-bol.com/abc/848x1200.jpg');
            Http::assertSent(fn ($request): bool => str_contains($request->url(), 'products/9300000116221247/to-ean')
                && $request->hasHeader('Authorization', 'Bearer bol-token'));
            Log::shouldHaveReceived('info')->with('Gift fetch attempt', Mockery::on(
                fn (array $data): bool => array_column($data['attempts'], 'transport') === ['bol-api']
            ))->once();
        });

        it('keeps a title with a < sign whole', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/be/nl/p/product/9300000116221247/']);
            fakeBolApi(['title' => 'USB-C kabel <1m']);

            (new FetchGiftDetailsAction($gift))->handle(mockImageAction());

            expect($gift->fresh()->title)->toBe('USB-C kabel <1m');
        });

        it('keeps the name and photo of a sold-out bol product', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/be/nl/p/other-slug/9300000116221247/']);
            fakeBolApi(['offer' => null]);

            (new FetchGiftDetailsAction($gift))->handle(mockImageAction(fromUrlSuccess: true));

            expect($gift->fresh())->fetch_status->toBe('completed')->title->toBe('De Buurtpolitie 19 - Hotel Edelweiss')
                ->price_in_cents->toBeNull()->original_image_url->toBe('https://media.s-bol.com/abc/848x1200.jpg');
        });

        it('asks for the country and language of the link', function (string $path, string $country, string $language) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => "https://www.bol.com{$path}"]);
            fakeBolApi();

            (new FetchGiftDetailsAction($gift))->handle(mockImageAction());

            Http::assertSent(fn ($request): bool => str_contains($request->url(), 'products/9789002279998?')
                && $request['country-code'] === $country
                && $request->hasHeader('Accept-Language', $language));
        })->with([
            'Belgium in Dutch' => ['/be/nl/p/product/9300000116221247/', 'BE', 'nl-BE'],
            'Belgium in French' => ['/be/fr/p/produit/9300000116221247/', 'BE', 'fr-BE'],
            'the Netherlands' => ['/nl/nl/p/product/9300000116221247/', 'NL', 'nl-NL'],
        ]);

        it('reuses one access token for several gifts', function () {
            fakeBolApi();

            foreach (range(1, 2) as $i) {
                $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => "https://www.bol.com/be/nl/p/product-{$i}/930000011622124{$i}/"]);
                (new FetchGiftDetailsAction($gift))->handle(mockImageAction());
                expect($gift->fresh()->fetch_status)->toBe('completed');
            }

            expect(Http::recorded(fn ($request): bool => str_contains($request->url(), 'login.bol.com')))->toHaveCount(1);
        });

        it('uses the photo from the product when bol has no larger one', function (mixed $media) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/be/nl/p/product/9300000116221247/']);
            fakeBolApi(responses: ['api.bol.com/marketing/catalog/v1/products/*/media' => $media]);

            (new FetchGiftDetailsAction($gift))->handle(mockImageAction(fromUrlSuccess: true));

            expect($gift->fresh())->fetch_status->toBe('completed')
                ->original_image_url->toBe('https://media.s-bol.com/abc/550x778.jpg');
        })->with([
            'media failed' => fn () => Http::response(null, 500),
            'no media' => fn () => Http::response(['ean' => '9789002279998', 'images' => []]),
            'connection failure' => fn () => Http::failedConnection(),
        ]);

        it('fetches the link the normal way when it is not a bol.com product page', function (string $url) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => $url]);
            Http::fake();

            (new FetchGiftDetailsAction($gift))
                ->setFetcher(mockFetcher(new ProductInfo(name: 'Product', outcome: FetchOutcome::Success)))
                ->handle(mockImageAction());

            Http::assertNothingSent();
            expect($gift->fresh())->fetch_status->toBe('completed');
        })->with([
            'another shop' => 'https://shop.example/p/product/9300000116221247/',
            'a bol.com search page' => 'https://www.bol.com/be/nl/s/?searchtext=lego',
        ]);

        it('fetches bol.com links the normal way without API credentials', function (string $missing) {
            config(["services.bol.{$missing}" => null]);
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/be/nl/p/product/9300000116221247/']);
            Http::fake();

            (new FetchGiftDetailsAction($gift))
                ->setFetcher(mockFetcher(new ProductInfo(outcome: FetchOutcome::Blocked, httpStatus: 403)))
                ->handle(mockImageAction());

            Http::assertNothingSent();
            expect($gift->fresh())->fetch_status->toBe('failed');
        })->with(['client_id', 'client_secret']);

        it('fails without retrying when bol has no such product', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/be/nl/p/product/9300000116221247/', 'title' => 'My wish']);
            fakeBolApi(responses: ['api.bol.com/marketing/catalog/v1/products/*/to-ean' => Http::response(['status' => 404], 404)]);
            $fetcher = Mockery::mock(ProductInfoFetcher::class);
            $fetcher->shouldNotReceive('fetchResult');

            (new FetchGiftDetailsAction($gift))->setFetcher($fetcher)->handle(mockImageAction());

            expect($gift->fresh())->fetch_status->toBe('failed')->title->toBe('My wish')
                ->and($gift->fresh()->fetch_error['outcome'])->toBe('removed');
        });

        it('retries when the bol API fails', function (array $responses) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/be/nl/p/product/9300000116221247/']);
            fakeBolApi(responses: $responses);

            expect(fn () => (new FetchGiftDetailsAction($gift))->handle(mockImageAction()))
                ->toThrow(RuntimeException::class, 'Product fetch: error');
        })->with([
            'server error' => fn () => ['api.bol.com/marketing/catalog/v1/products/*/to-ean' => Http::response(null, 503)],
            'connection failure' => fn () => ['api.bol.com/marketing/catalog/v1/products/*/to-ean' => Http::failedConnection()],
            'token request failed' => fn () => ['login.bol.com/token*' => Http::response(['error' => 'invalid_client'], 401)],
        ]);

        it('asks for a new access token after bol rejects the old one', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/be/nl/p/product/9300000116221247/']);
            fakeBolApi(responses: [
                'login.bol.com/token*' => Http::sequence()
                    ->push(['access_token' => 'expired-token', 'expires_in' => 299])
                    ->push(['access_token' => 'fresh-token', 'expires_in' => 299]),
                'api.bol.com/marketing/catalog/v1/products/*/to-ean' => Http::sequence()
                    ->push(null, 401)
                    ->push(['ean' => '9789002279998']),
            ]);

            expect(fn () => (new FetchGiftDetailsAction($gift))->handle(mockImageAction()))->toThrow(RuntimeException::class);
            (new FetchGiftDetailsAction($gift))->handle(mockImageAction());

            expect($gift->fresh()->fetch_status)->toBe('completed');
            Http::assertSent(fn ($request): bool => str_contains($request->url(), 'to-ean') && $request->hasHeader('Authorization', 'Bearer fresh-token'));
        });
    });

    describe('direct fetch before the proxy', function () {
        beforeEach(function () {
            config(['services.gift_fetcher.proxy' => 'http://proxy.example.test:3128']);
        });

        it('uses the direct answer when the shop serves our server', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://shop.example/sjaal']);
            $page = '<title>Sjaal</title><script type="application/ld+json">{"@type":"Product","name":"Colsjaal","image":"https://shop.example/sjaal.jpg","offers":{"price":"26.20","priceCurrency":"EUR"}}</script>';
            Log::spy();

            actionWithFetchers($gift, new Response(200, [], $page))->handle(mockImageAction());

            expect($gift->fresh())->fetch_status->toBe('completed')->title->toBe('Colsjaal')->price_in_cents->toBe(2620);
            Log::shouldHaveReceived('info')->with('Gift fetch attempt', Mockery::on(
                fn (array $data): bool => array_column($data['attempts'], 'transport') === ['direct']
            ))->once();
        });

        it('goes through the proxy when the shop blocks our server', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://shop.example/sjaal']);
            $page = '<script type="application/ld+json">{"@type":"Product","name":"Colsjaal","image":"https://shop.example/sjaal.jpg","offers":{"price":"26.20","priceCurrency":"EUR"}}</script>';
            Log::spy();

            actionWithFetchers($gift, new Response(403, [], '<title>Access denied</title>'), new Response(200, [], $page))->handle(mockImageAction());

            expect($gift->fresh())->fetch_status->toBe('completed')->title->toBe('Colsjaal');
            Log::shouldHaveReceived('info')->with('Gift fetch attempt', Mockery::on(
                fn (array $data): bool => array_column($data['attempts'], 'transport') === ['direct', 'http']
            ))->once();
        });
    });

    describe('home connection as the last route', function () {
        beforeEach(function () {
            config(['services.gift_fetcher.proxy' => 'http://proxy.example.test:3128', 'services.gift_fetcher.home_proxy' => 'http://127.0.0.1:1055']);
        });

        it('fetches through the home connection when the shop blocks our server and our proxy', function () {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://shop.example/sjaal']);
            $page = '<script type="application/ld+json">{"@type":"Product","name":"Colsjaal","image":"https://shop.example/sjaal.jpg","offers":{"price":"26.20","priceCurrency":"EUR"}}</script>';
            Log::spy();

            actionWithFetchers($gift, new Response(403), new Response(403), new Response(200, [], $page))->handle(mockImageAction());

            expect($gift->fresh())->fetch_status->toBe('completed')->title->toBe('Colsjaal');
            Log::shouldHaveReceived('info')->with('Gift fetch attempt', Mockery::on(
                fn (array $data): bool => array_column($data['attempts'], 'transport') === ['direct', 'http', 'home']
            ))->once();
        });

        it('keeps the blocked result when the home connection gets no further', function (Response $home) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://shop.example/sjaal']);

            actionWithFetchers($gift, new Response(403), new Response(403), $home)->handle(mockImageAction());

            expect($gift->fresh())->fetch_status->toBe('failed')->fetch_error->toHaveKey('outcome', 'blocked');
        })->with([
            'blocked at home too' => fn () => new Response(403),
            'home connection down' => fn () => new Response(502),
        ]);

        it('leaves the home connection alone when it is not set up or not needed', function (?string $homeProxy, int $proxiedStatus) {
            config(['services.gift_fetcher.home_proxy' => $homeProxy]);
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://shop.example/sjaal']);
            Log::spy();

            actionWithFetchers($gift, new Response(403), new Response($proxiedStatus, [], '<title>Sjaal</title>'))->handle(mockImageAction());

            Log::shouldHaveReceived('info')->with('Gift fetch attempt', Mockery::on(
                fn (array $data): bool => array_column($data['attempts'], 'transport') === ['direct', 'http']
            ))->once();
        })->with([
            'not set up' => [null, 403],
            'our proxy got through' => ['http://127.0.0.1:1055', 200],
        ]);
    });

    describe('Amazon browser policy', function () {
        it('preserves the configured proxy and the single 403 browser fallback', function () {
            config(['services.gift_fetcher.proxy' => 'http://proxy.example.test:3128']);
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://www.bol.com/product']);
            $action = new class($gift) extends FetchGiftDetailsAction
            {
                public function configuredFetcher(): ProductInfoFetcher
                {
                    return parent::createFetcher();
                }
            };
            $http = new MockHandler([new Response(403, [], '<title>Access denied</title>')]);
            $browser = Mockery::mock(HeadlessFetcher::class);
            $browser->shouldReceive('setTimeout', 'setUserAgent', 'setHeaders')->andReturnSelf();
            $browser->shouldReceive('setProxy')->with('http://proxy.example.test:3128')->once()->andReturnSelf();
            $browser->shouldReceive('fetch')->with($gift->url)->once()
                ->andReturn(new HeadlessFetchResult('<title>Access denied</title>', 403, $gift->url));
            $fetcher = $action->configuredFetcher()->setClient(new Client(['handler' => HandlerStack::create($http)]))->setHeadlessFetcher($browser);

            $action->setFetcher($fetcher)->handle(mockImageAction());

            expect($http->getLastOptions()['proxy'])->toBe('http://proxy.example.test:3128');
            expect($http->count())->toBe(0);
            expect($gift->fresh())->fetch_status->toBe('failed')->fetch_error->toHaveKey('outcome', 'blocked');
        });

        it('makes one direct browser navigation after an HTTP challenge and never loops', function (string $domain, string $browserHtml, string $expectedStatus) {
            $url = 'https://www.'.$domain.'/dp/EXAMPLE?tag=private#fragment';
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => $url]);
            $http = new MockHandler([new Response(200, [], '<title>Robot Check</title>')]);
            $browser = Mockery::mock(HeadlessFetcher::class);
            $browser->shouldReceive('setTimeout', 'setUserAgent', 'setHeaders')->andReturnSelf();
            $browser->shouldReceive('fetch')->with($url)->once()->andReturn(new HeadlessFetchResult($browserHtml, 200, $url));
            $fetcher = (new ProductInfoFetcher($url))->setClient(new Client(['handler' => HandlerStack::create($http)]))->setHeadlessFetcher($browser);
            Log::spy();

            (new FetchGiftDetailsAction($gift))->setFetcher($fetcher)->handle(mockImageAction());

            expect($http->count())->toBe(0);
            expect($gift->fresh()->fetch_status)->toBe($expectedStatus);
            Log::shouldHaveReceived('info')->with('Gift fetch attempt', Mockery::on(fn (array $data): bool => array_column($data['attempts'], 'transport') === ['http', 'browser']
                && $data['attempts'][0]['finalUrl'] === 'https://www.'.$domain.'/dp/EXAMPLE'))->once();
        })->with(['amazon.com.be', 'amazon.nl', 'amazon.de', 'amazon.fr'])->with([
            'product' => ['<script type="application/ld+json">{"@type":"Product","name":"Product","image":"https://example.com/image.jpg","offers":{"price":"19.99","priceCurrency":"EUR"}}</script>', 'completed'],
            'challenge' => ['<title>Robot Check</title>', 'failed'],
            'consent' => ['<h1>Before you continue</h1>', 'failed'],
        ]);

        it('does not start a browser for consent, removed, rate limits, non Amazon hosts or an existing browser attempt', function (string $host, FetchOutcome $outcome, int $status, string $transport) {
            $gift = Gift::factory()->pending()->for(User::factory())->create(['url' => 'https://'.$host.'/product']);
            $product = new ProductInfo(outcome: $outcome, httpStatus: $status, attempts: [new TransportAttempt($transport, $status, $gift->url, 10)]);
            $fetcher = mockFetcher($product);
            $fetcher->shouldNotReceive('preferHeadless');

            (new FetchGiftDetailsAction($gift))->setFetcher($fetcher)->handle(mockImageAction());
            expect($gift->fresh()->fetch_status)->toBe('failed');
        })->with([
            ['www.amazon.com.be', FetchOutcome::Consent, 200, 'http'],
            ['www.amazon.com.be', FetchOutcome::Removed, 404, 'http'],
            ['www.amazon.com.be', FetchOutcome::Blocked, 429, 'http'],
            ['www.amazon.com.be', FetchOutcome::Blocked, 200, 'browser'],
            ['www.bol.com', FetchOutcome::Blocked, 200, 'http'],
            ['www.amazon.com.be.example.com', FetchOutcome::Blocked, 200, 'http'],
        ]);
    });
});
