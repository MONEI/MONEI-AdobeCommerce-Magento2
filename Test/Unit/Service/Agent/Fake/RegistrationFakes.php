<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Model\Config\Source\ModuleVersion;
use Monei\MoneiPayment\Service\Agent\AgentRegistration;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Connect\ConnectService;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Test\Unit\Service\Connect\MemoryFlagStore;

/**
 * A real AgentRegistration over fake edges: the curl client (a MONEI fake), the Magento cache, the locks, the flag
 * table, committed core_config_data (the DB adapter) and the config cache (ScopeConfigInterface), kept apart so a
 * read of the wrong one fails. Stores 1 and 2 are in website 1 (default store 1), store 3 in website 2.
 *
 * The module version is 3.4.5 and the Magento version 2.4.8-p1.
 */
trait RegistrationFakes
{
    /**
     * @var MemoryFlagStore
     */
    protected MemoryFlagStore $flags;

    /**
     * @var MemoryConfigAdapter
     */
    protected MemoryConfigAdapter $db;

    /**
     * The config cache, keyed "<scope>/<scope id>/<path>"
     *
     * @var array<string, string>
     */
    protected array $cachedConfig = [];

    /**
     * Magento cache entries: [data, lifetime]
     *
     * @var array<string, array{0: string, 1: int|null}>
     */
    protected array $cache = [];

    /**
     * The tags of each cache entry
     *
     * @var array<string, string[]>
     */
    protected array $cacheTags = [];

    /**
     * @var array[]
     */
    protected array $requests = [];

    /**
     * @var callable(array): array{0: int, 1: string}
     */
    protected $server;

    /**
     * @var string The base currency of every store view
     */
    protected string $baseCurrency = 'EUR';

    /**
     * The secure link base URL of each store view
     *
     * @var array<int, string>
     */
    protected array $linkUrls = [
        1 => 'https://shop.example/',
        2 => 'https://shop.example/',
        3 => 'https://outlet.example/',
    ];

    /**
     * @var array<int, string> The name of each store view
     */
    protected array $storeNames = [1 => 'English', 2 => 'Spanish', 3 => 'Outlet'];

    /**
     * @var bool web/seo/use_rewrites
     */
    protected bool $rewrites = true;

    /**
     * @var bool Store codes in URLs
     */
    protected bool $storeInUrl = false;

    /**
     * @var bool False: another request holds every lock
     */
    protected bool $lockFree = true;

    /**
     * Start with no flags, the test mode at the default scope (committed and cached) and a MONEI that registers
     *
     * @return void
     */
    protected function setUpRegistrationFakes(): void
    {
        putenv('MONEI_API_ENVIRONMENT');
        $this->flags = new MemoryFlagStore();
        $this->db = new MemoryConfigAdapter();
        $this->db->rows['default/0/payment/monei/mode'] = '1';
        $this->cachedConfig['default/0/payment/monei/mode'] = '1';
        $this->server = $this->monei(200);
    }

    /**
     * Get a registration over the fake edges
     *
     * @return AgentRegistration
     */
    protected function registration(): AgentRegistration
    {
        $curlFactory = $this->createMock(CurlFactory::class);
        $curlFactory->method('create')->willReturnCallback(function () {
            return new FakeCurl(function (array $request): array {
                $this->requests[] = $request;
                return ($this->server)($request);
            });
        });

        $lock = new FakeLocks();
        $lock->onLock = fn () => $this->lockFree ? null : false;

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->db);
        $resource->method('getTableName')->willReturnArgument(0);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            fn ($path, $scope = 'default', $code = null) =>
                $this->cachedConfig[$scope . '/' . (int) $code . '/' . $path]
                ?? $this->cachedConfig['default/0/' . $path]
                ?? null
        );

        $moduleVersion = $this->createMock(ModuleVersion::class);
        $moduleVersion->method('getModuleVersion')->willReturn('3.4.5');
        $magento = $this->createMock(ProductMetadataInterface::class);
        $magento->method('getVersion')->willReturn('2.4.8-p1');
        $apiClient = new MoneiApiClient(
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(MoneiPaymentModuleConfigInterface::class),
            $this->createMock(Logger::class),
            $moduleVersion,
            $magento
        );

        return new AgentRegistration(
            $curlFactory,
            $this->cacheFake(),
            $lock,
            $this->flags,
            $resource,
            $scopeConfig,
            $this->storeManager(),
            $apiClient,
            $this->createMock(Logger::class)
        );
    }

    /**
     * Get the Magento cache over $this->cache
     *
     * @return CacheInterface
     */
    protected function cacheFake(): CacheInterface
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn ($id) => $this->cache[$id][0] ?? false);
        $cache->method('save')->willReturnCallback(function ($data, $id, $tags = [], $lifetime = null) {
            $this->cache[$id] = [$data, $lifetime];
            $this->cacheTags[$id] = $tags;
            return true;
        });
        $cache->method('remove')->willReturnCallback(function ($id) {
            unset($this->cache[$id]);
            return true;
        });
        $cache->method('clean')->willReturnCallback(function ($tags = []) {
            foreach ($this->cacheTags as $id => $entryTags) {
                if (array_intersect($tags, $entryTags) !== []) {
                    unset($this->cache[$id], $this->cacheTags[$id]);
                }
            }
            return true;
        });

        return $cache;
    }

    /**
     * Get a store manager with stores 1 and 2 in website 1 and store 3 in website 2
     *
     * @return StoreManagerInterface
     */
    protected function storeManager(): StoreManagerInterface
    {
        $stores = [];
        foreach ([1 => 1, 2 => 1, 3 => 2] as $storeId => $websiteId) {
            $store = $this->createMock(Store::class);
            $store->method('getId')->willReturn($storeId);
            $store->method('getWebsiteId')->willReturn($websiteId);
            $store->method('getName')->willReturn($this->storeNames[$storeId]);
            $store->method('getCode')->willReturn($storeId === 1 ? 'default' : 'store' . $storeId);
            $store->method('getBaseCurrencyCode')->willReturnCallback(fn () => $this->baseCurrency);
            $store->method('getFrontendName')->willReturn('Shop Example');
            $store->method('getConfig')->willReturnCallback(fn ($path) => [
                'web/secure/base_link_url' => $this->linkUrls[$storeId],
                'web/unsecure/base_link_url' => 'http://wrong.example/',
                'web/seo/use_rewrites' => $this->rewrites ? '1' : '0',
            ][$path] ?? null);
            $store->method('isUseStoreInUrl')->willReturnCallback(fn () => $this->storeInUrl);
            // What a cron run builds with rewrites off: the script name in place of index.php.
            $store->method('getBaseUrl')->willReturn('https://shop.example/magento/');
            $store->method('getUrl')->willReturnCallback(fn ($route) => $this->linkUrls[$storeId] . $route . '/');
            $stores[$storeId] = $store;
        }
        $websites = [];
        foreach ([1 => 1, 2 => 3] as $websiteId => $defaultStoreId) {
            $website = $this->createMock(Website::class);
            $website->method('getId')->willReturn($websiteId);
            $website->method('getDefaultStore')->willReturn($stores[$defaultStoreId]);
            $websites[$websiteId] = $website;
        }
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(
            fn ($id) => $stores[(int) $id] ?? throw new NoSuchEntityException(__('No such store.'))
        );
        $storeManager->method('getWebsite')->willReturnCallback(
            fn ($id) => $websites[(int) $id] ?? throw new NoSuchEntityException(__('No such website.'))
        );
        $storeManager->method('getDefaultStoreView')->willReturn($stores[1]);
        $storeManager->method('getStores')->willReturn($stores);
        $storeManager->method('getWebsites')->willReturn($websites);

        return $storeManager;
    }

    /**
     * Get a MONEI fake: PUT answers $putStatus (a registered shop on 200, a transport failure on 0), the
     * availability route $availabilityStatus
     *
     * @param int $putStatus
     * @param int $availabilityStatus
     * @return callable(array): array{0: int, 1: string}
     */
    protected function monei(int $putStatus, int $availabilityStatus = 200): callable
    {
        return function (array $request) use ($putStatus, $availabilityStatus): array {
            if ($request['method'] === 'GET') {
                return [$availabilityStatus, '{"available":true}'];
            }
            if ($putStatus === 0) {
                throw new \Exception('Operation timed out');
            }
            if ($putStatus !== 200) {
                return [$putStatus, '{"status":"Error","statusCode":' . $putStatus . '}'];
            }
            $enabled = json_decode($request['body'], true)['enabled'];

            return [200, json_encode([
                'agentShopId' => 'as_1',
                'profileUrl' => 'https://shops.monei.com/as_1',
                'enabled' => $enabled,
            ])];
        };
    }

    /**
     * Write the committed key and secret of a mode at an exact scope, as Connect does
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param string $key
     * @param string $secret
     * @return void
     */
    protected function connect(string $scope, int $scopeId, string $mode, string $key, string $secret): void
    {
        $this->db->rows[$scope . '/' . $scopeId . '/' . ConnectService::path($mode, 'api_key')] = $key;
        $this->db->rows[$scope . '/' . $scopeId . '/' . ConnectService::path($mode, 'signing_secret')] = $secret;
    }

    /**
     * Store an enabled registration of an earlier register
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param string $prefix
     * @return void
     */
    protected function register(string $scope, int $scopeId, string $mode, string $prefix): void
    {
        $this->flags->set('monei_agent_registration_' . $scope . '_' . $scopeId . '_' . $mode, [
            'scope' => $scope,
            'scopeId' => $scopeId,
            'mode' => $mode,
            'agentShopId' => 'as_old',
            'profileUrl' => 'https://shops.monei.com/as_old',
            'enabled' => true,
            'installPrefix' => $prefix,
            'host' => 'shop.example',
            'storeId' => 1,
            'signingSecret' => 'mksec_old',
        ]);
    }

    /**
     * @return array[] The PUT requests sent
     */
    protected function puts(): array
    {
        return array_values(array_filter($this->requests, fn (array $request): bool => $request['method'] === 'PUT'));
    }

    /**
     * @return string[] The Authorization header of each PUT
     */
    protected function authorizations(): array
    {
        return array_map(fn (array $put): string => $put['headers']['Authorization'], $this->puts());
    }
}
