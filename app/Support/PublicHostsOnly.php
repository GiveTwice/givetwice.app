<?php

namespace App\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle middleware that lets a request reach public internet addresses only.
 * Users paste the links we fetch, and a link or one of its redirects can point into our own
 * network, such as the cloud metadata service. Every hop passes through this check.
 * curl is then pinned to the checked address, so a second DNS answer cannot swap in a private one.
 */
class PublicHostsOnly
{
    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $uri = $request->getUri();

            // curl decodes percent-encoded and international host names before it connects.
            // Only a plain ASCII name is sure to be the same name that curl looks up for the pin.
            // A leading hyphen would make curl read the pin as an instruction to remove one.
            if (! preg_match('/^[a-z0-9][a-z0-9.-]*$/i', $uri->getHost())) {
                return Create::rejectionFor(new ConnectException('Not a plain host name: '.$uri->getHost(), $request));
            }

            $ip = gethostbyname($uri->getHost());

            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                return Create::rejectionFor(new ConnectException('Not a public address: '.$uri->getHost(), $request));
            }

            $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
            $options['curl'][CURLOPT_RESOLVE] = ["{$uri->getHost()}:{$port}:{$ip}"];

            return $handler($request, $options);
        };
    }
}
