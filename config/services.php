<?php

return [

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI'),
    ],

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    'gift_fetcher' => [
        'proxy' => env('HTTP_PROXY'),
        // A proxy that leaves through a home internet connection. Only tried when the shop blocks every other route.
        'home_proxy' => env('GIFT_FETCHER_HOME_PROXY'),
        'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    ],

    'firecrawl' => [
        'key' => env('FIRECRAWL_API_KEY'),
    ],

    'bol' => [
        'client_id' => env('BOL_CLIENT_ID'),
        'client_secret' => env('BOL_CLIENT_SECRET'),
    ],

];
