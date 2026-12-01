<?php

use App\Support\ShopApis\ShopApi;
use App\Support\ShopApis\ShopApis;
use GiveTwice\ProductInfoFetcher\DataTransferObjects\ProductInfo;

function shopApiFor(string $host): ShopApi
{
    return new class($host) implements ShopApi
    {
        public function __construct(public string $host) {}

        public function supports(string $url): bool
        {
            return str_contains($url, $this->host);
        }

        public function fetch(string $url): ProductInfo
        {
            return new ProductInfo;
        }
    };
}

it('picks the first API that supports the link', function (string $url, ?string $host) {
    $apis = new ShopApis([shopApiFor('shop-a.test'), shopApiFor('shop-b.test'), shopApiFor('shop-a.test/p')]);

    expect($apis->for($url)?->host)->toBe($host);
})->with([
    'first API' => ['https://shop-a.test/p/1', 'shop-a.test'],
    'second API' => ['https://shop-b.test/p/1', 'shop-b.test'],
    'no API' => ['https://shop-c.test/p/1', null],
]);
