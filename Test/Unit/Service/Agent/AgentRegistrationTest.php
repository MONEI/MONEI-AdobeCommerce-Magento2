<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Model\Config\Source\ModuleVersion;
use Monei\MoneiPayment\Service\Agent\AgentRegistration;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\FakeCurl;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\MemoryConfigAdapter;
use Monei\MoneiPayment\Test\Unit\Service\Connect\MemoryFlagStore;
use PHPUnit\Framework\TestCase;

/**
 * Contract test 18 (registration part): the PUT /agent-shops/self calls, the stored state and the retry rule.
 *
 * Edges faked: the curl client, the Magento cache, the lock, the flag table, committed core_config_data (the DB
 * adapter) and the config cache (ScopeConfigInterface), kept apart so a read of the wrong one fails.
 * Stores 1 and 2 are in website 1 (default store 1), store 3 in website 2. Every test names the bug it catches.
 */
class AgentRegistrationTest extends TestCase
{
    private const PROD_PUT = 'https://api.monei.com/v1/agent-shops/self';
    private const TEST_KEY = 'payment/monei/test_api_key';
    private const TEST_SECRET = 'payment/monei/test_signing_secret';
    private const LIVE_KEY = 'payment/monei/production_api_key';
    private const LIVE_SECRET = 'payment/monei/production_signing_secret';
    private const TOGGLE = 'payment/monei/agent_enabled';
    private const MODE = 'payment/monei/mode';

    /**
     * @var MemoryFlagStore
     */
    private MemoryFlagStore $flags;

    /**
     * @var MemoryConfigAdapter
     */
    private MemoryConfigAdapter $db;

    /**
     * The config cache, keyed "<scope>/<scope id>/<path>"
     *
     * @var array<string, string>
     */
    private array $cachedConfig = [];

    /**
     * Magento cache entries: [data, lifetime]
     *
     * @var array<string, array{0: string, 1: int|null}>
     */
    private array $cache = [];

    /**
     * @var array[]
     */
    private array $requests = [];

    /**
     * @var callable(array): array{0: int, 1: string}
     */
    private $server;

    /**
     * The secure link base URL of each store view
     *
     * @var array<int, string>
     */
    private array $linkUrls = [
        1 => 'https://shop.example/',
        2 => 'https://shop.example/',
        3 => 'https://outlet.example/',
    ];

    /**
     * @var bool web/seo/use_rewrites
     */
    private bool $rewrites = true;

    /**
     * @var bool Store codes in URLs
     */
    private bool $storeInUrl = false;

    /**
     * @var bool
     */
    private bool $lockFree = true;

    protected function setUp(): void
    {
        putenv('MONEI_API_ENVIRONMENT');
        $this->flags = new MemoryFlagStore();
        $this->db = new MemoryConfigAdapter();
        $this->db->rows['default/0/' . self::MODE] = '1';
        $this->server = $this->monei(200);
    }

    protected function tearDown(): void
    {
        putenv('MONEI_API_ENVIRONMENT');
    }

    /**
     * Bug: a wrong host, path, method, header or field name, a redirect followed to another host, no timeout, or
     * no copy of the signing secret, so MONEI signs with a key the shop cannot verify.
     */
    public function testRegisterSendsTheLiteralPutAndKeepsTheShopAndTheSecretCopy(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';

        $registration = $this->registration();
        $registration->saveToggle('default', 0);

        $this->assertSame([[
            'method' => 'PUT',
            'url' => self::PROD_PUT,
            'headers' => ['Authorization' => 'mk_test_a', 'Content-Type' => 'application/json'],
            'body' => '{"installPrefix":"","enabled":true}',
            'timeout' => 4,
            'followRedirects' => false,
        ]], $this->puts());
        $expected = [
            'scope' => 'default',
            'scopeId' => 0,
            'mode' => 'test',
            'agentShopId' => 'as_1',
            'profileUrl' => 'https://shops.monei.com/as_1',
            'enabled' => true,
            'installPrefix' => '',
            'host' => 'shop.example',
            'storeId' => 1,
            'signingSecret' => 'mksec_a',
        ];
        $this->assertSame($expected, $registration->state('default', 0, 'test'));
        $this->assertSame($expected, $registration->registrationFor(1, 'test'));
    }

    /**
     * Contract test 21. Bug: a dev integration key registers on the prod API and gets a 401.
     */
    public function testDevEnvironmentSendsToTheDevApi(): void
    {
        putenv('MONEI_API_ENVIRONMENT=dev');
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';

        $this->registration()->saveToggle('default', 0);

        $this->assertSame(
            ['https://api.monei-dev.com/v1/agent-shops/availability', 'https://api.monei-dev.com/v1/agent-shops/self'],
            array_column($this->requests, 'url')
        );
    }

    /**
     * Contract lines 59 and 79. Bug: the prefix misses the subdirectory, `index.php` or the store code, or takes
     * the script name of a cron run (`/magento`), so MONEI calls a path the shop does not answer.
     *
     * @dataProvider storefronts
     */
    public function testInstallPrefixIsTheStorefrontPath(
        string $linkUrl,
        bool $rewrites,
        bool $storeInUrl,
        string $body
    ): void {
        $this->linkUrls[1] = $linkUrl;
        $this->rewrites = $rewrites;
        $this->storeInUrl = $storeInUrl;
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';

        $this->registration()->saveToggle('default', 0);

        $this->assertSame([$body], array_column($this->puts(), 'body'));
    }

    public function storefronts(): array
    {
        return [
            'root' => ['https://shop.example/', true, false, '{"installPrefix":"","enabled":true}'],
            'subdirectory' => ['https://shop.example/shop/', true, false, '{"installPrefix":"\/shop","enabled":true}'],
            'index.php' => ['https://shop.example/', false, false, '{"installPrefix":"\/index.php","enabled":true}'],
            'store code' => [
                'https://shop.example/shop/',
                false,
                true,
                '{"installPrefix":"\/shop\/index.php\/default","enabled":true}',
            ],
        ];
    }

    /**
     * Bug: toggle off sends the prefix of today's URL instead of the registered one (the old AgentShop stays
     * advertised), or acts on the config cache, which still says on when the commit callback runs; or the secret
     * copy goes, so a replay of a paid attempt fails to verify after toggle off.
     */
    public function testToggleOffSendsDisabledWithTheStoredPrefixFromTheCommittedRow(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->register('default', 0, 'test', '/old');
        $this->db->rows['default/0/' . self::TOGGLE] = '0';
        $this->cachedConfig['default/0/' . self::TOGGLE] = '1';

        $registration = $this->registration();
        $registration->saveToggle('default', 0);

        $this->assertSame(['{"installPrefix":"\/old","enabled":false}'], array_column($this->puts(), 'body'));
        $this->assertFalse($registration->state('default', 0, 'test')['enabled']);
        $this->assertSame('mksec_old', $registration->registrationFor(1, 'test')['signingSecret']);
    }

    /**
     * Bug: the re-register after a key switch reads the key from the config cache, so MONEI keeps signing with
     * the old key.
     */
    public function testAfterSwitchSendsThePassedKeyWhileTheConfigCacheHasTheOldOne(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_new', 'mksec_new');
        $this->cachedConfig['default/0/' . self::TEST_KEY] = 'mk_test_old';
        $this->cachedConfig['default/0/' . self::TEST_SECRET] = 'mksec_old';
        $this->db->rows['default/0/' . self::TOGGLE] = '1';

        $registration = $this->registration();
        $registration->afterSwitch('default', 0, 'test', ['apiKey' => 'mk_test_new', 'signingSecret' => 'mksec_new']);

        $this->assertSame(['mk_test_new'], $this->authorizations());
        $this->assertSame('mksec_new', $registration->state('default', 0, 'test')['signingSecret']);
    }

    /**
     * Bug: the callback of an older switch runs last and registers its key, so MONEI signs with a replaced key.
     */
    public function testTwoSwitchesWhoseCallbacksRunInReverseOrderLeaveTheNewerKey(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_2', 'mksec_2');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';

        $registration = $this->registration();
        $registration->afterSwitch('default', 0, 'test', ['apiKey' => 'mk_test_2', 'signingSecret' => 'mksec_2']);
        $registration->afterSwitch('default', 0, 'test', ['apiKey' => 'mk_test_1', 'signingSecret' => 'mksec_1']);

        $this->assertSame(['mk_test_2'], $this->authorizations());
        $this->assertSame('mksec_2', $registration->state('default', 0, 'test')['signingSecret']);
    }

    /**
     * Bug: a mode change at the default scope leaves the new mode of a website that inherits `mode` unregistered,
     * or toggle off deregisters only the current mode.
     */
    public function testModeChangeAtDefaultRegistersTheInheritingWebsiteAndToggleOffDeregistersBothModes(): void
    {
        $this->connect('websites', 1, 'test', 'mk_test_w1', 'mksec_test');
        $this->connect('websites', 1, 'live', 'mk_live_w1', 'mksec_live');
        $this->db->rows['websites/1/' . self::TOGGLE] = '1';
        $registration = $this->registration();
        $registration->saveToggle('websites', 1);

        $this->db->rows['default/0/' . self::MODE] = '2';
        $registration->afterModeChange('default', 0);
        $this->db->rows['websites/1/' . self::TOGGLE] = '0';
        $registration->saveToggle('websites', 1);

        $this->assertSame(
            [
                ['mk_test_w1', '{"installPrefix":"","enabled":true}'],
                ['mk_live_w1', '{"installPrefix":"","enabled":true}'],
                ['mk_test_w1', '{"installPrefix":"","enabled":false}'],
                ['mk_live_w1', '{"installPrefix":"","enabled":false}'],
            ],
            array_map(fn (array $put): array => [$put['headers']['Authorization'], $put['body']], $this->puts())
        );
    }

    /**
     * Bug: a retry sends the value that failed, so it re-enables a shop that the merchant turned off meanwhile.
     */
    public function testRetryAfterTheToggleWentOffSendsDisabled(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->server = $this->monei(503);
        $registration = $this->registration();
        $registration->saveToggle('default', 0);

        $this->db->rows['default/0/' . self::TOGGLE] = '0';
        $this->server = $this->monei(200);
        $registration->retry();

        $this->assertSame(
            ['{"installPrefix":"","enabled":true}', '{"installPrefix":"","enabled":false}'],
            array_column($this->puts(), 'body')
        );
    }

    /**
     * Bug: the process dies between the config commit and its callback, and the toggle never registers.
     */
    public function testAPendingMarkFromTheSaveIsSentByTheRetry(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $registration = $this->registration();
        $registration->markPending('default', 0);

        $registration->retry();

        $this->assertSame(['{"installPrefix":"","enabled":true}'], array_column($this->puts(), 'body'));
        $this->assertTrue($registration->state('default', 0, 'test')['enabled']);
    }

    /**
     * Bug: a change of `use_rewrites`, store codes in URLs or the base URL leaves the AgentShop on the old path;
     * or every admin page load sends a PUT.
     */
    public function testAdminLoadReRegistersAChangedInstallPrefixOnce(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->register('default', 0, 'test', '');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->rewrites = false;

        $registration = $this->registration();
        $registration->reconcile();
        $registration->reconcile();

        $this->assertSame(['{"installPrefix":"\/index.php","enabled":true}'], array_column($this->puts(), 'body'));
    }

    /**
     * Bug: each admin page load sends again a call that MONEI refused for good, or sends a failed call twice
     * (once as a retry, once as a reconcile).
     *
     * @dataProvider refusedOnAdminLoad
     */
    public function testAdminLoadDoesNotResendAFailedCall(string $toggle, int $status): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->register('default', 0, 'test', '/old');
        $this->db->rows['default/0/' . self::TOGGLE] = $toggle;
        $this->server = $this->monei($status);

        $registration = $this->registration();
        $registration->reconcile();
        $registration->reconcile();

        $this->assertCount($status === 503 ? 2 : 1, $this->puts());
    }

    public function refusedOnAdminLoad(): array
    {
        return [
            'a new prefix refused' => ['1', 400],
            'a deregister refused' => ['0', 401],
            'a temporary failure: one retry per load' => ['1', 503],
        ];
    }

    /**
     * Bug: a toggle save that waits out the lock of another call is lost, so the shop stays as it was.
     */
    public function testALockWaitThatRunsOutIsSentByTheRetry(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->lockFree = false;
        $registration = $this->registration();
        $registration->saveToggle('default', 0);
        $puts = count($this->puts());

        $this->lockFree = true;
        $registration->retry();

        $this->assertSame(0, $puts);
        $this->assertSame(['{"installPrefix":"","enabled":true}'], array_column($this->puts(), 'body'));
    }

    /**
     * Bug: a temporary failure is never retried, a final one is retried forever, or a refused key shows no
     * "Reconnect with MONEI".
     *
     * @dataProvider registerFailures
     */
    public function testRegisterFailureFollowsTheRetryRule(int $status, array $failedState, int $putsAfterRetry): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->server = $this->monei($status);
        $registration = $this->registration();
        $registration->saveToggle('default', 0);
        $state = $registration->state('default', 0, 'test');

        $registration->retry();

        $this->assertSame(['scope' => 'default', 'scopeId' => 0, 'mode' => 'test'] + $failedState, $state);
        $this->assertCount($putsAfterRetry, $this->puts());
    }

    public function registerFailures(): array
    {
        $retried = ['mayBeRegistered' => true, 'installPrefix' => ''];

        return [
            'no answer' => [0, ['httpStatus' => 0, 'pending' => true] + $retried, 2],
            '429' => [429, ['httpStatus' => 429, 'pending' => true] + $retried, 2],
            '503' => [503, ['httpStatus' => 503, 'pending' => true] + $retried, 2],
            '400' => [400, ['httpStatus' => 400], 1],
            '409' => [409, ['httpStatus' => 409], 1],
            '401' => [401, ['httpStatus' => 401, 'reconnect' => true], 1],
            '403' => [403, ['httpStatus' => 403, 'reconnect' => true], 1],
        ];
    }

    /**
     * Bug: a toggle-off deregister that failed for a while leaves the shop advertised; or a 401 on a deregister
     * asks for a reconnect while the feature is off.
     *
     * @dataProvider deregisterFailures
     */
    public function testToggleOffDeregisterFailureFollowsTheRetryRule(int $status, array $failedFields, int $puts): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->register('default', 0, 'test', '');
        $this->db->rows['default/0/' . self::TOGGLE] = '0';
        $this->server = $this->monei($status);
        $registration = $this->registration();
        $registration->saveToggle('default', 0);
        $state = $registration->state('default', 0, 'test');

        $this->server = $this->monei(200);
        $registration->retry();

        $this->assertSame(
            $failedFields,
            array_intersect_key($state, ['httpStatus' => 0, 'pending' => 0, 'reconnect' => 0])
        );
        $this->assertCount($puts, $this->puts());
    }

    public function deregisterFailures(): array
    {
        return [
            '503 is retried' => [503, ['httpStatus' => 503, 'pending' => false], 2],
            '401 sets no reconnect prompt' => [401, ['httpStatus' => 401], 1],
        ];
    }

    /**
     * Bug: a failed Disconnect deregister is retried with a key the shop no longer has, keeps the signing secret,
     * or hides from the admin that MONEI still advertises the AgentShop.
     */
    public function testFailedDisconnectDeregisterNamesTheShopAndIsNotRetried(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->register('default', 0, 'test', '');
        $this->server = $this->monei(503);
        $registration = $this->registration();

        $advertised = $registration->disconnect('default', 0, ['live' => '', 'test' => 'mk_test_a']);
        $registration->retry();

        $this->assertSame(['https://shops.monei.com/as_old'], $advertised);
        $this->assertSame(['{"installPrefix":"","enabled":false}'], array_column($this->puts(), 'body'));
        $this->assertSame([], $registration->state('default', 0, 'test'));
    }

    /**
     * Contract line 46. Bug: after a manual key replacement MONEI keeps signing with the old key, the shop keeps
     * verifying with it, or no "Reconnect with MONEI" shows while agent sales are on.
     *
     * @dataProvider replacements
     */
    public function testManualKeyReplacementDeregistersWithTheOldKeyAndDropsTheRegistration(
        string $toggle,
        array $left
    ): void {
        $this->connect('default', 0, 'test', 'pk_test_manual', '');
        $this->register('default', 0, 'test', '');
        $this->db->rows['default/0/' . self::TOGGLE] = $toggle;
        $registration = $this->registration();

        $advertised = $registration->retire('default', 0, 'test', 'mk_test_old');

        $this->assertNull($advertised);
        $this->assertSame(['mk_test_old'], $this->authorizations());
        $this->assertSame(['{"installPrefix":"","enabled":false}'], array_column($this->puts(), 'body'));
        $this->assertSame($left, $registration->state('default', 0, 'test'));
        $this->assertNull($registration->registrationFor(1, 'test'));
    }

    public function replacements(): array
    {
        return [
            'agent sales on' => ['1', ['scope' => 'default', 'scopeId' => 0, 'mode' => 'test', 'reconnect' => true]],
            'agent sales off' => ['0', []],
        ];
    }

    /**
     * Bug: a 404 (MONEI turned agent checkout off) is retried every 5 minutes, asks for a reconnect, or keeps a
     * cached "available" that shows the toggle.
     */
    public function testPut404IsNotRetriedAndClearsTheAvailabilityCache(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->server = $this->monei(404, 200);
        $registration = $this->registration();
        $registration->saveToggle('default', 0);
        $registration->retry();

        $this->server = $this->monei(404, 404);
        $isAvailable = $this->registration()->isAvailable();

        $this->assertFalse($isAvailable);
        $this->assertCount(1, $this->puts());
        $this->assertSame(
            ['scope' => 'default', 'scopeId' => 0, 'mode' => 'test', 'httpStatus' => 404],
            $registration->state('default', 0, 'test')
        );
    }

    /**
     * Bug: every admin page load calls MONEI, the answer is kept for longer than the contract's 1 hour, or the
     * toggle (or the retry of its pending mark) registers while MONEI has agent checkout off.
     */
    public function testAvailabilityIsCachedForOneHourAndToggleOnWhileItIsOffIsRefused(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->server = $this->monei(200, 404);

        $first = $this->registration()->isAvailable();
        $registration = $this->registration();
        $registration->markPending('default', 0);
        $registration->saveToggle('default', 0);
        $registration->retry();

        $this->assertFalse($first);
        $this->assertSame([], $this->puts());
        $this->assertSame(['https://api.monei.com/v1/agent-shops/availability'], array_column($this->requests, 'url'));
        $this->assertSame(['no', 3600], $this->cache['monei_agent_availability']);
    }

    /**
     * Bug: a manual (non-`mk_`) key or a key with no signing secret registers, so MONEI advertises a shop whose
     * calls the shop cannot verify.
     *
     * @dataProvider unsignableKeys
     */
    public function testAKeyMoneiCannotSignForNeverRegisters(string $key, string $secret): void
    {
        $this->connect('default', 0, 'test', $key, $secret);
        $this->db->rows['default/0/' . self::TOGGLE] = '1';

        $registration = $this->registration();
        $registration->saveToggle('default', 0);

        $this->assertSame([], $this->puts());
        $this->assertTrue($registration->state('default', 0, 'test')['reconnect']);
    }

    public function unsignableKeys(): array
    {
        return [
            'manual key' => ['pk_test_manual', 'mksec_a'],
            'no signing secret' => ['mk_test_a', ''],
        ];
    }

    /**
     * Bug: two scopes with the same storefront fight over one AgentShop: each register moves it to its own key.
     */
    public function testASecondRegistrationWithTheSameHostPrefixAndModeIsRefused(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_default', 'mksec_default');
        $this->register('default', 0, 'test', '');
        $this->connect('websites', 1, 'test', 'mk_test_w1', 'mksec_w1');
        $this->db->rows['websites/1/' . self::TOGGLE] = '1';

        $registration = $this->registration();
        $registration->saveToggle('websites', 1);

        $this->assertSame([], $this->puts());
        $this->assertSame('default/0', $registration->state('websites', 1, 'test')['duplicateOf']);
    }

    /**
     * Get a registration over the fake edges
     *
     * @return AgentRegistration
     */
    private function registration(): AgentRegistration
    {
        $curlFactory = $this->createMock(CurlFactory::class);
        $curlFactory->method('create')->willReturnCallback(function () {
            return new FakeCurl(function (array $request): array {
                $this->requests[] = $request;
                return ($this->server)($request);
            });
        });

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn ($id) => $this->cache[$id][0] ?? false);
        $cache->method('save')->willReturnCallback(function ($data, $id, $tags = [], $lifetime = null) {
            $this->cache[$id] = [$data, $lifetime];
            return true;
        });
        $cache->method('remove')->willReturnCallback(function ($id) {
            unset($this->cache[$id]);
            return true;
        });

        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturnCallback(fn () => $this->lockFree);
        $lock->method('unlock')->willReturn(true);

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

        $apiClient = new MoneiApiClient(
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(MoneiPaymentModuleConfigInterface::class),
            $this->createMock(Logger::class),
            $this->createMock(ModuleVersion::class),
            $this->createMock(ProductMetadataInterface::class)
        );

        return new AgentRegistration(
            $curlFactory,
            $cache,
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
     * Get a store manager with stores 1 and 2 in website 1 and store 3 in website 2
     *
     * @return StoreManagerInterface
     */
    private function storeManager(): StoreManagerInterface
    {
        $stores = [];
        foreach ([1 => 1, 2 => 1, 3 => 2] as $storeId => $websiteId) {
            $store = $this->createMock(Store::class);
            $store->method('getId')->willReturn($storeId);
            $store->method('getWebsiteId')->willReturn($websiteId);
            $store->method('getCode')->willReturn($storeId === 1 ? 'default' : 'store' . $storeId);
            $store->method('getConfig')->willReturnCallback(fn ($path) => [
                'web/secure/base_link_url' => $this->linkUrls[$storeId],
                'web/unsecure/base_link_url' => 'http://wrong.example/',
                'web/seo/use_rewrites' => $this->rewrites ? '1' : '0',
            ][$path] ?? null);
            $store->method('isUseStoreInUrl')->willReturnCallback(fn () => $this->storeInUrl);
            // What a cron run builds with rewrites off: the script name in place of index.php.
            $store->method('getBaseUrl')->willReturn('https://shop.example/magento/');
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
        $storeManager->method('getStore')->willReturnCallback(fn ($id) => $stores[(int) $id]);
        $storeManager->method('getWebsite')->willReturnCallback(fn ($id) => $websites[(int) $id]);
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
    private function monei(int $putStatus, int $availabilityStatus = 200): callable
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
    private function connect(string $scope, int $scopeId, string $mode, string $key, string $secret): void
    {
        $live = $mode === 'live';
        $this->db->rows[$scope . '/' . $scopeId . '/' . ($live ? self::LIVE_KEY : self::TEST_KEY)] = $key;
        $this->db->rows[$scope . '/' . $scopeId . '/' . ($live ? self::LIVE_SECRET : self::TEST_SECRET)] = $secret;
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
    private function register(string $scope, int $scopeId, string $mode, string $prefix): void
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
    private function puts(): array
    {
        return array_values(array_filter($this->requests, fn (array $request): bool => $request['method'] === 'PUT'));
    }

    /**
     * @return string[] The Authorization header of each PUT
     */
    private function authorizations(): array
    {
        return array_map(fn (array $put): string => $put['headers']['Authorization'], $this->puts());
    }
}
