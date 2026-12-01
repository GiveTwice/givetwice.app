<?php

use App\Support\PublicHostsOnly;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

function publicOnlyClient(MockHandler $mock): Client
{
    $stack = HandlerStack::create($mock);
    $stack->push(new PublicHostsOnly);

    return new Client(['handler' => $stack]);
}

it('refuses a link to a private or reserved address', function (string $url) {
    $mock = new MockHandler([new Response(200)]);

    expect(fn () => publicOnlyClient($mock)->get($url))->toThrow(ConnectException::class);
    expect($mock->count())->toBe(1);
})->with([
    'loopback' => 'http://127.0.0.1:8080/admin',
    'cloud metadata' => 'http://169.254.169.254/metadata/v1/',
    'private network' => 'http://10.0.0.5/',
    'carrier-grade NAT' => 'http://100.64.1.1/',
    'IPv6 loopback' => 'http://[::1]/',
    'unknown host' => 'http://nonexistent.invalid/',
    'percent-encoded host' => 'http://%31%32%37.0.0.1/',
    'international host' => 'http://bücher.example/',
    'leading hyphen' => 'http://-shop.example/',
]);

it('refuses a redirect from a public page into a private address', function () {
    $mock = new MockHandler([
        new Response(302, ['Location' => 'http://169.254.169.254/metadata/v1/']),
        new Response(200, [], 'secret'),
    ]);

    expect(fn () => publicOnlyClient($mock)->get('http://93.184.215.14/product'))->toThrow(ConnectException::class);
    expect($mock->count())->toBe(1);
});

it('pins curl to the public address it checked', function () {
    $mock = new MockHandler([new Response(200)]);

    publicOnlyClient($mock)->get('https://93.184.215.14/product');

    expect($mock->getLastOptions()['curl'][CURLOPT_RESOLVE])->toBe(['93.184.215.14:443:93.184.215.14']);
});
