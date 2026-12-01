<?php

namespace App\Support\ShopApis;

use GiveTwice\ProductInfoFetcher\DataTransferObjects\ProductInfo;

/**
 * Fetches product details from a shop's own API instead of its website.
 *
 * We use a shop's API when the shop blocks our server, or when its API gives better data than its pages.
 * To add a shop, implement this interface and add the class to the list in AppServiceProvider.
 */
interface ShopApi
{
    /**
     * Says whether this API can answer for the link. It must not make any request.
     * Return false when the API's credentials are missing, so the gift goes through the normal fetch.
     */
    public function supports(string $url): bool;

    /**
     * Fetches the product details for a link that supports() accepted.
     * Return Success only when hasProductData() is true.
     * Return Incomplete with a name and a photo or description when the product has no price, such as a sold-out product.
     * Both mark the gift as completed and fill in what they have.
     * Return Error when a later try might work. The fetch job then tries again.
     * Any other outcome marks the gift as failed.
     */
    public function fetch(string $url): ProductInfo;
}
