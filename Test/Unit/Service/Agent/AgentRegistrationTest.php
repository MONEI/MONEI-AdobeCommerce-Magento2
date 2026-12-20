<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent;

use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;
use PHPUnit\Framework\TestCase;

/**
 * Contract test 18 (registration part): the PUT /agent-shops/self calls, the stored state and the retry rule.
 *
 * The edges are faked as RegistrationFakes describes. Every test names the bug it catches.
 */
class AgentRegistrationTest extends TestCase
{
    use RegistrationFakes;

    private const PROD_PUT = 'https://api.monei.com/v1/agent-shops/self';
    private const TEST_KEY = 'payment/monei/test_api_key';
    private const TEST_SECRET = 'payment/monei/test_signing_secret';
    private const TOGGLE = 'payment/monei/agent_enabled';
    private const MODE = 'payment/monei/mode';
    private const USER_AGENT = 'MONEI/Magento2/3.4.5 (Magento v2.4.8-p1; PHP v' . PHP_VERSION . ')';

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
    }

    protected function tearDown(): void
    {
        putenv('MONEI_API_ENVIRONMENT');
    }

    /**
     * Bug: a wrong host, path, method, header or field name, a redirect followed to another host, no timeout, or
     * no copy of the signing secret, so MONEI signs with a key the shop cannot verify; or no SDK User-Agent, so
     * MONEI cannot tell which module version sent a call.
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
            'headers' => [
                'Authorization' => 'mk_test_a',
                'Content-Type' => 'application/json',
                'User-Agent' => self::USER_AGENT,
            ],
            'body' => '{"installPrefix":"","enabled":true}',
            'timeout' => 4,
            'followRedirects' => false,
        ]], $this->puts());
        $this->assertSame(['User-Agent' => self::USER_AGENT], $this->requests[0]['headers']);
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
     * Contract "Registration" (installPrefix) and "Routes and signature rules" (Magento base URL). Bug: the prefix misses the subdirectory, `index.php` or the store code, or takes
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
     * Contract "Registration" rule 4. Bug: a toggle save at the default scope skips a website that is its own Connect
     * scope and inherits the toggle, so MONEI keeps advertising a shop whose routes answer 404, or never lists it.
     *
     * @dataProvider inheritedToggles
     */
    public function testAToggleSaveReachesAConnectScopeBelowThatInheritsIt(
        string $toggle,
        bool $isRegistered,
        string $body
    ): void {
        $this->connect('websites', 1, 'test', 'mk_test_w1', 'mksec_w1');
        if ($isRegistered) {
            $this->register('websites', 1, 'test', '');
        }
        $this->db->rows['default/0/' . self::TOGGLE] = $toggle;

        $this->registration()->saveToggle('default', 0);

        $this->assertSame(
            [['mk_test_w1', $body]],
            array_map(fn (array $put): array => [$put['headers']['Authorization'], $put['body']], $this->puts())
        );
    }

    public function inheritedToggles(): array
    {
        return [
            'off' => ['0', true, '{"installPrefix":"","enabled":false}'],
            'on' => ['1', false, '{"installPrefix":"","enabled":true}'],
        ];
    }

    /**
     * Bug: a scope refused as a duplicate stays unregistered after the other scope turned agent sales off.
     */
    public function testAdminLoadRegistersADuplicateOnceTheOtherScopeIsOff(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_default', 'mksec_default');
        $this->register('default', 0, 'test', '');
        $this->connect('websites', 1, 'test', 'mk_test_w1', 'mksec_w1');
        $this->db->rows['websites/1/' . self::TOGGLE] = '1';
        $registration = $this->registration();
        $registration->saveToggle('websites', 1);
        $this->db->rows['default/0/' . self::TOGGLE] = '0';
        $registration->saveToggle('default', 0);

        $registration->reconcile();

        $this->assertSame(
            [['mk_test_default', '{"installPrefix":"","enabled":false}'], ['mk_test_w1', '{"installPrefix":"","enabled":true}']],
            array_map(fn (array $put): array => [$put['headers']['Authorization'], $put['body']], $this->puts())
        );
    }

    /**
     * Bug: a pending registration of a store view that was deleted is retried, and logged, every 5 minutes for ever.
     */
    public function testARetryForADeletedStoreViewDropsItsPendingMark(): void
    {
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->flags->set('monei_agent_registration_stores_9_test', [
            'scope' => 'stores',
            'scopeId' => 9,
            'mode' => 'test',
            'pending' => true,
            'httpStatus' => 0,
        ]);
        $registration = $this->registration();

        $registration->retry();

        $this->assertSame(
            ['scope' => 'stores', 'scopeId' => 9, 'mode' => 'test'],
            $registration->state('stores', 9, 'test')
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
        $retried = ['mayBeRegistered' => true, 'installPrefix' => '', 'host' => 'shop.example'];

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
     * Contract "Registration" rule 6. Bug: after a manual key replacement MONEI keeps signing with the old key, the shop keeps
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
     * Bug: a scope that registers while another scope with the same storefront waits for MONEI misses that
     * registration in its duplicate check, so both keys register one AgentShop.
     */
    public function testAScopeThatRegistersWhileAnotherRegistersTheSameStorefrontWaits(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_default', 'mksec_default');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->connect('websites', 1, 'test', 'mk_test_w1', 'mksec_w1');
        $this->db->rows['websites/1/' . self::TOGGLE] = '1';
        $registration = $this->registration();
        $moneiAnswer = $this->monei(200);
        $this->server = function (array $request) use ($registration, $moneiAnswer): array {
            if ($request['method'] === 'PUT') {
                $this->server = $moneiAnswer;
                $registration->saveToggle('websites', 1);
            }

            return $moneiAnswer($request);
        };

        $registration->saveToggle('default', 0);

        $this->assertSame(['mk_test_default'], $this->authorizations());
        $this->assertSame('default/0', $registration->state('websites', 1, 'test')['duplicateOf']);
    }

    /**
     * Bug: a scope registers a storefront while another scope's deregister of it is in flight. MONEI can apply the
     * deregister last, which disables the new registration while the shop still counts it as enabled.
     */
    public function testAScopeThatRegistersWhileAnotherDeregistersTheSameStorefrontWaits(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_default', 'mksec_default');
        $this->register('default', 0, 'test', '');
        $this->connect('websites', 1, 'test', 'mk_test_w1', 'mksec_w1');
        $this->db->rows['websites/1/' . self::TOGGLE] = '1';
        $registration = $this->registration();
        $moneiAnswer = $this->monei(200);
        $this->server = function (array $request) use ($registration, $moneiAnswer): array {
            if ($request['method'] === 'PUT') {
                $this->server = $moneiAnswer;
                $registration->saveToggle('websites', 1);
            }

            return $moneiAnswer($request);
        };

        $registration->disconnect('default', 0, ['live' => '', 'test' => 'mk_test_default']);

        $this->assertSame(['mk_test_default'], $this->authorizations());
        $this->assertSame(
            ['scope' => 'websites', 'scopeId' => 1, 'mode' => 'test', 'pending' => true, 'httpStatus' => 0],
            $registration->state('websites', 1, 'test')
        );
    }

    /**
     * Bug: a first register that got no answer may have enabled the AgentShop. Another scope with the same
     * storefront registers it with its own key, and a later toggle off of the first scope disables it.
     */
    public function testARegisterWithNoAnswerRefusesASecondRegistrationOfTheSameStorefront(): void
    {
        $this->connect('default', 0, 'test', 'mk_test_default', 'mksec_default');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $this->connect('websites', 1, 'test', 'mk_test_w1', 'mksec_w1');
        $this->db->rows['websites/1/' . self::TOGGLE] = '1';
        $this->server = $this->monei(0);
        $registration = $this->registration();
        $registration->saveToggle('default', 0);
        $this->server = $this->monei(200);

        $registration->saveToggle('websites', 1);

        $this->assertSame(['mk_test_default'], $this->authorizations());
        $this->assertSame('default/0', $registration->state('websites', 1, 'test')['duplicateOf']);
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
}
