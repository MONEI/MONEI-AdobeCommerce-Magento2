<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Fake;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monei\Internal\GuzzleHttp\Exception\ConnectException;
use Monei\Internal\GuzzleHttp\Handler\MockHandler;
use Monei\Internal\GuzzleHttp\Psr7\Request;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\Internal\Psr\Http\Message\RequestInterface;
use Monei\MoneiPayment\Model\Config\MoneiPaymentModuleConfig;
use Monei\MoneiPayment\Model\Config\Source\ModuleVersion;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Service\Logger\Handler;
use Monei\MoneiPayment\Service\Shared\AvailablePaymentMethods;
use Monei\MoneiPayment\Test\Unit\Service\Connect\ConfigFake;

/**
 * A real AvailablePaymentMethods over fake edges: the HTTP handler of MONEI, the Magento cache, the clock, the config
 * by scope and the log file.
 *
 * Each availablePaymentMethods() is a new page request: it shares only the cache with the others. A request without
 * an answer in the queue fails like an outage, so a test that expects no call must check $moneiKeys.
 */
trait PaymentMethodsFakes
{
    use ConfigFake;

    /**
     * @var int The Unix time
     */
    protected int $now = 1700000000;

    /**
     * The answers of MONEI, in order: a response, an exception, or a callable that gets the request
     *
     * @var MockHandler
     */
    protected MockHandler $monei;

    /**
     * @var string[] The API key of each request to MONEI, in order
     */
    protected array $moneiKeys = [];

    /**
     * Magento cache entries: [data, end time or null]
     *
     * @var array<string, array{0: string, 1: int|null}>
     */
    protected array $storedEntries = [];

    /**
     * @var bool True: the server of the Magento cache is down, so each read and write throws
     */
    protected bool $cacheIsDown = false;

    /**
     * @var string[] Each log record of any level, with its context
     */
    protected array $logLines = [];

    /**
     * Start with test mode and the key pk_test_a at the default scope
     *
     * @return void
     */
    protected function setUpPaymentMethodsFakes(): void
    {
        putenv('MONEI_API_ENVIRONMENT');
        $this->monei = new MockHandler();
        $this->config['default/0/payment/monei/mode'] = '1';
        $this->config['default/0/payment/monei/test_api_key'] = 'pk_test_a';
    }

    /**
     * Get the module as a new page request has it
     *
     * @return AvailablePaymentMethods
     */
    protected function availablePaymentMethods(): AvailablePaymentMethods
    {
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturnCallback(fn () => $this->now);

        return new AvailablePaymentMethods(
            $this->moneiApiClient(),
            new MoneiPaymentModuleConfig($this->fakeScopeConfig()),
            $this->expiringCache(),
            $dateTime,
            $this->recordingLogger()
        );
    }

    /**
     * Get the SDK factory: the calls with the short limits go to $this->monei
     *
     * @return MoneiApiClient
     */
    protected function moneiApiClient(): MoneiApiClient
    {
        $moduleVersion = $this->createMock(ModuleVersion::class);
        $moduleVersion->method('getModuleVersion')->willReturn('3.4.5');
        $magento = $this->createMock(ProductMetadataInterface::class);
        $magento->method('getVersion')->willReturn('2.4.8-p1');

        return new MoneiApiClient(
            $this->currentStoreManager(),
            new MoneiPaymentModuleConfig($this->fakeScopeConfig()),
            $this->recordingLogger(),
            $moduleVersion,
            $magento,
            function (RequestInterface $request, array $options) {
                $this->moneiKeys[] = $request->getHeaderLine('Authorization');
                return ($this->monei)($request, $options);
            }
        );
    }

    /**
     * Get a store manager that knows only the current store of the config fake
     *
     * @return StoreManagerInterface
     */
    private function currentStoreManager(): StoreManagerInterface
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturnCallback(fn () => $this->currentStore);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return $storeManager;
    }

    /**
     * Get a 200 answer with a list of methods
     *
     * @param string ...$methods
     * @return Response
     */
    protected static function methodList(string ...$methods): Response
    {
        return new Response(200, [], json_encode(['paymentMethods' => $methods, 'metadata' => new \stdClass()]));
    }

    /**
     * Get the exception of a call that took too long
     *
     * @return ConnectException
     */
    protected static function timeout(): ConnectException
    {
        return new ConnectException('cURL error 28: Operation timed out', new Request('GET', '/'));
    }

    /**
     * Get the Magento cache over $this->storedEntries: an entry is gone when its lifetime ends
     *
     * @return CacheInterface
     */
    private function expiringCache(): CacheInterface
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(function ($id) {
            $this->failWhenTheCacheIsDown();
            [$data, $end] = $this->storedEntries[$id] ?? [false, null];
            return $end === null || $this->now < $end ? $data : false;
        });
        $cache->method('save')->willReturnCallback(function ($data, $id, $tags = [], $lifetime = null) {
            $this->failWhenTheCacheIsDown();
            $this->storedEntries[$id] = [$data, $lifetime === null ? null : $this->now + $lifetime];
            return true;
        });

        return $cache;
    }

    /**
     * @return void
     */
    private function failWhenTheCacheIsDown(): void
    {
        if ($this->cacheIsDown) {
            throw new \RuntimeException('Connection to Redis failed');
        }
    }

    /**
     * Get a real Logger that writes to $this->logLines
     *
     * @return Logger
     */
    private function recordingLogger(): Logger
    {
        $handler = $this->createMock(Handler::class);
        $handler->method('isHandling')->willReturn(true);
        $handler->method('handle')->willReturnCallback(function ($record) {
            $this->logLines[] = $record['message'] . ' ' . print_r($record['context'], true);
            return true;
        });

        return new Logger($handler);
    }
}
