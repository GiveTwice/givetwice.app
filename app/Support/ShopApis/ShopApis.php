<?php

namespace App\Support\ShopApis;

/**
 * Picks the shop API that can answer for a gift's link.
 */
class ShopApis
{
    /**
     * @param  iterable<ShopApi>  $apis  in order of preference
     */
    public function __construct(private readonly iterable $apis) {}

    public function for(string $url): ?ShopApi
    {
        foreach ($this->apis as $api) {
            if ($api->supports($url)) {
                return $api;
            }
        }

        return null;
    }
}
