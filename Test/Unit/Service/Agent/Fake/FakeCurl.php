<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Framework\HTTP\Client\Curl;

/**
 * The Magento curl client with the network call replaced by a server callback.
 *
 * It replaces only makeRequest(), so the request it records is what curl would send: the method after a custom
 * method option, the headers, the body, the timeout and the redirect option.
 */
class FakeCurl extends Curl
{
    /**
     * @var callable(array): array{0: int, 1: string}
     */
    private $server;

    /**
     * @param callable(array): array{0: int, 1: string} $server Gets the request; returns the status and body, or
     *     throws for a transport failure
     */
    public function __construct(callable $server)
    {
        parent::__construct();
        $this->server = $server;
    }

    /**
     * @inheritdoc
     */
    protected function makeRequest($method, $uri, $params = [])
    {
        [$this->_responseStatus, $this->_responseBody] = ($this->server)([
            'method' => $this->_curlUserOptions[CURLOPT_CUSTOMREQUEST] ?? $method,
            'url' => $uri,
            'headers' => $this->_headers,
            'body' => $params,
            'timeout' => $this->_timeout,
            'followRedirects' => $this->_curlUserOptions[CURLOPT_FOLLOWLOCATION] ?? true,
        ]);
    }
}
