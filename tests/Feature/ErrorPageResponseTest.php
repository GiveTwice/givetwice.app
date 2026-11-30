<?php

use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

it('returns the session expiry recovery view with the correct status', function () {
    config(['app.debug' => false]);
    $recoveryViewRendered = false;
    View::composer('errors::419', function () use (&$recoveryViewRendered): void {
        $recoveryViewRendered = true;
    });

    Route::get('/nl/session-expiry-preview', function (): never {
        throw new TokenMismatchException;
    });

    $this->get('/nl/session-expiry-preview')
        ->assertStatus(419);

    expect($recoveryViewRendered)->toBeTrue();
});

it('sends the user back to the page with the form, never to the address that only accepts a post', function (?string $referer, string $expected) {
    config(['app.debug' => false]);
    Route::post('/en/session-expiry-form', function (): never {
        throw new TokenMismatchException;
    });

    $response = $this->withHeaders($referer ? ['referer' => url($referer)] : [])->post('/en/session-expiry-form')->assertStatus(419);

    preg_match('/<a href="([^"]+)" class="btn-primary/', $response->getContent(), $match);
    expect($match[1])->toBe(url($expected));
})->with([
    'from the form page' => ['/en/settings', '/en/settings'],
    'without a referer' => [null, '/en'],
    'referer is the post address' => ['/en/session-expiry-form', '/en'],
]);
