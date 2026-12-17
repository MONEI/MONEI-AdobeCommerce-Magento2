<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Model\Config\Backend;

use Magento\Config\Model\ResourceModel\Config\Data as ConfigResource;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\Model\ActionValidator\RemoveAction;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Monei\MoneiPayment\Model\Config\Backend\AccountId;
use Monei\MoneiPayment\Model\Config\Backend\AgentToggle;
use Monei\MoneiPayment\Model\Config\Backend\ApiKey;
use Monei\MoneiPayment\Model\Config\Backend\CredentialValue;
use Monei\MoneiPayment\Registry\AccountId as RegistryAccountId;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;
use PHPUnit\Framework\TestCase;

/**
 * The backend models of the fields that Connect and Disconnect also change: the API keys (ApiKey), the account IDs
 * (AccountId), the mode (CredentialValue) and the agent sales toggle (AgentToggle).
 *
 * The AgentRegistration is real (RegistrationFakes). The config cache (the $inUse values) and the committed rows
 * are apart, as in a save: the backend models read the first, the registration the second.
 * Every test names the bug it catches.
 */
class ApiKeyTest extends TestCase
{
    use RegistrationFakes;

    private const TEST_KEY = 'payment/monei/test_api_key';
    private const LIVE_KEY = 'payment/monei/production_api_key';
    private const TOGGLE = 'payment/monei/agent_enabled';

    /** @var array[] Arguments of each config writer call, with the method name first */
    private array $writes = [];

    /** @var string[] Texts of the warnings added */
    private array $warnings = [];

    /** @var callable[] The commit callbacks of the save transaction */
    private array $commitCallbacks = [];

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
    }

    /**
     * A field at website 2, posted with $posted, with $inUse the config values in use there (by path)
     */
    private function model(string $path, string $posted, array $inUse, ?array $loaded): CredentialValue
    {
        $context = $this->createMock(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createMock(ManagerInterface::class));
        $validator = $this->createMock(RemoveAction::class);
        $validator->method('isAllowed')->willReturn(true);
        $context->method('getActionValidator')->willReturn($validator);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(function ($configPath) use ($inUse) {
            return $inUse[$configPath] ?? null;
        });
        $writer = $this->createMock(WriterInterface::class);
        foreach (['save', 'delete'] as $method) {
            $writer->method($method)->willReturnCallback(function (...$args) use ($method) {
                $this->writes[] = array_merge([$method], $args);
            });
        }
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with(CredentialValue::LOADED_PARAM)->willReturn($loaded);
        $messages = $this->createMock(MessageManager::class);
        $messages->method('createMessage')->with(MessageInterface::TYPE_WARNING)->willReturnCallback(function () {
            $message = $this->createMock(MessageInterface::class);
            $message->method('setText')->willReturnCallback(function ($text) use ($message) {
                $this->warnings[] = $text;
                return $message;
            });
            return $message;
        });
        $messages->method('addWarningMessage')->willReturnCallback(function ($text) use ($messages) {
            $this->warnings[] = (string) $text;
            return $messages;
        });
        $parents = [$context, $this->createMock(Registry::class), $config, $this->createMock(TypeListInterface::class),
            $request, $messages];
        $resource = $this->createMock(ConfigResource::class);
        $resource->method('addCommitCallback')->willReturnCallback(function (callable $callback) use ($resource) {
            $this->commitCallbacks[] = $callback;
            return $resource;
        });
        if ($path === 'payment/monei/mode') {
            $model = new CredentialValue(...array_merge($parents, [$resource]));
        } elseif ($path === self::TOGGLE) {
            $model = new AgentToggle(...array_merge($parents, [$this->registration(), $resource, $resource]));
        } elseif (strpos($path, 'account_id') !== false) {
            $model = new AccountId(...array_merge($parents, [$this->createMock(RegistryAccountId::class), $writer, $resource]));
        } else {
            $model = new ApiKey(...array_merge($parents, [$writer, $this->registration(), $resource, $resource]));
        }
        $model->setPath($path);
        $model->setScope('websites');
        $model->setScopeId(2);
        $model->setId(31);
        $model->setValue($posted);

        return $model;
    }

    /**
     * Bug: after a manual key change, v2 callbacks still verify with the secret of the replaced key; the secret is
     * deleted (the scope then inherits a parent's secret) or cleared at another scope; or a save that leaves the
     * key alone, or posts it empty (the field never shows a scoped key), drops the secret of a connected mode.
     *
     * @dataProvider savedKeys
     */
    public function testAChangedKeyClearsTheSecretOfItsModeAtItsScope(
        string $inUse,
        string $posted,
        string $saved,
        array $expectedWrites
    ): void {
        $model = $this->model(self::TEST_KEY, $posted, [self::TEST_KEY => $inUse], null);

        $model->beforeSave();
        $model->afterSave();

        $this->assertSame([$saved, $expectedWrites], [$model->getValue(), $this->writes]);
    }

    public function savedKeys(): array
    {
        $cleared = [['save', 'payment/monei/test_signing_secret', '', 'websites', 2]];

        return [
            'changed' => ['pk_test_old', 'mk_test_new', 'mk_test_new', $cleared],
            'unchanged' => ['mk_test_new', 'mk_test_new', 'mk_test_new', []],
            'empty, connected' => ['mk_test_new', '', 'mk_test_new', []],
            'empty, manual' => ['pk_test_old', '', '', $cleared],
        ];
    }

    /**
     * Bug: an inherited scoped key saved as the scope's own key (the box "Use Default" unchecked) keeps no secret,
     * so a later connect of the parent scope pairs it with another secret.
     */
    public function testAnInheritedScopedKeyMadeLocalCopiesItsSecret(): void
    {
        $model = $this->model(self::TEST_KEY, '', [self::TEST_KEY => 'mk_test_parent', 'payment/monei/test_signing_secret' => 'mksec_parent'], null);
        $model->setId(null);

        $model->beforeSave();
        $model->afterSave();

        $this->assertSame([['save', 'payment/monei/test_signing_secret', 'mksec_parent', 'websites', 2]], $this->writes);
    }

    /**
     * Bug: "Use Default" on a key leaves the scope's own signing secret, which then pairs with the inherited key of
     * another connect; or a delete skipped as stale still deletes the secret.
     *
     * @dataProvider keyDeletes
     */
    public function testUseDefaultOnAKeyDeletesTheScopesSecret(string $loadedKey, ?int $deletedId, array $expectedWrites): void
    {
        $model = $this->model(self::TEST_KEY, '', [self::TEST_KEY => 'mk_test_new'], ['test' => CredentialValue::fingerprint($loadedKey)]);

        $model->beforeDelete();
        $model->afterDelete();

        $this->assertSame([$deletedId, $expectedWrites], [$model->getId(), $this->writes]);
    }

    public function keyDeletes(): array
    {
        return [
            'page loaded after the connect' => ['mk_test_new', 31, [['delete', 'payment/monei/test_signing_secret', 'websites', 2]]],
            'page loaded before the connect (inherited key)' => ['pk_test_inherited', null, []],
        ];
    }

    /**
     * Bug: a save of the settings page loaded before a Connect or a Disconnect (Connect opens in a new tab) writes
     * a mode's old key, account ID or the mode back, so the store loses the connect, a disconnected store gets its
     * old keys back, or checkout sends one account's ID with another account's key; or a change of one mode blocks
     * the other mode's fields; or the guard blocks a deliberate change. No save runs no afterSave, so the secret
     * stays.
     *
     * @dataProvider pageSaves
     */
    public function testOnlyAPageThatLoadedTheKeysInUseChangesTheirFields(
        string $path,
        array $inUse,
        ?array $loaded,
        bool $saved
    ): void {
        $model = $this->model($path, 'posted', $inUse, $loaded);

        $model->beforeSave();

        $this->assertSame($saved, $model->isSaveAllowed());
        if (!$saved) {
            // AccountId also copies the value to monei/account_id_storage.
            $this->assertSame([], $this->writes);
        }
    }

    public function pageSaves(): array
    {
        $beforeTestConnect = ['test' => CredentialValue::fingerprint('pk_test_old'), 'live' => CredentialValue::fingerprint('pk_live')];
        $afterTestConnect = [self::TEST_KEY => 'mk_test_new', self::LIVE_KEY => 'pk_live'];

        return [
            'test key, page loaded before a Test connect' => [self::TEST_KEY, $afterTestConnect, $beforeTestConnect, false],
            'test account id, page loaded before a Test connect' => ['payment/monei/test_account_id', $afterTestConnect, $beforeTestConnect, false],
            'mode, page loaded before a Test connect' => ['payment/monei/mode', $afterTestConnect, $beforeTestConnect, false],
            'agent sales toggle, page loaded before a Test connect' => [self::TOGGLE, $afterTestConnect, $beforeTestConnect, false],
            'live account id, page loaded before a Test connect' => ['payment/monei/production_account_id', $afterTestConnect, $beforeTestConnect, true],
            'test key, page loaded before a Disconnect' => [self::TEST_KEY, [self::LIVE_KEY => 'pk_live'], $beforeTestConnect, false],
            'test key, page loaded after the connect' => [self::TEST_KEY, $afterTestConnect, ['test' => CredentialValue::fingerprint('mk_test_new')], true],
            'no page (config:set)' => [self::TEST_KEY, $afterTestConnect, null, true],
        ];
    }

    /**
     * Bug: a skipped field is dropped silently, so the merchant thinks the old keys were saved.
     */
    public function testASkippedFieldWarnsToReloadThePage(): void
    {
        $model = $this->model(self::TEST_KEY, 'pk_test_old', [self::TEST_KEY => 'mk_test_new'], ['test' => CredentialValue::fingerprint('pk_test_old')]);

        $model->beforeSave();

        $this->assertSame(
            ['The MONEI keys changed in another tab, so the key fields were not saved. Reload this page.'],
            $this->warnings
        );
    }

    /**
     * Contract test 18. Bug: the toggle save sends its PUT inside the config transaction, so a rolled-back save
     * still registers, or the PUT reads a toggle row that is not committed yet.
     */
    public function testTheToggleRegistersOnlyAfterTheCommit(): void
    {
        $this->connect('websites', 2, 'test', 'mk_test_w2', 'mksec_w2');
        $this->db->rows['websites/2/' . self::TOGGLE] = '1';
        $model = $this->model(self::TOGGLE, '1', [self::TOGGLE => '0'], null);

        $model->beforeSave();
        $model->afterSave();
        $putsBeforeCommit = count($this->puts());
        $this->commit();

        $this->assertSame(0, $putsBeforeCommit);
        $this->assertSame(['{"installPrefix":"","enabled":true}'], array_column($this->puts(), 'body'));
    }

    /**
     * Contract test 18. Bug: toggle off, or "Use Website" on a toggle that was on, leaves the AgentShop advertised.
     *
     * @dataProvider toggleOffs
     */
    public function testToggleOffAndUseDefaultDeregister(bool $delete): void
    {
        $this->connect('websites', 2, 'test', 'mk_test_w2', 'mksec_w2');
        $this->register('websites', 2, 'test', '');
        if (!$delete) {
            $this->db->rows['websites/2/' . self::TOGGLE] = '0';
        }
        $model = $this->model(self::TOGGLE, '0', [self::TOGGLE => '1'], null);

        if ($delete) {
            $model->beforeDelete();
            $model->afterDelete();
        } else {
            $model->beforeSave();
            $model->afterSave();
        }
        $this->commit();

        $this->assertSame(['{"installPrefix":"","enabled":false}'], array_column($this->puts(), 'body'));
    }

    public function toggleOffs(): array
    {
        return ['toggle off' => [false], '"Use Website"' => [true]];
    }

    /**
     * Bug: the toggle saves on while MONEI has agent checkout off, so the field shows on with no registration.
     */
    public function testTurningOnWhileMoneiHasAgentCheckoutOffKeepsTheToggleOff(): void
    {
        $this->server = $this->monei(200, 404);
        $model = $this->model(self::TOGGLE, '1', [self::TOGGLE => '0'], null);

        $model->beforeSave();

        $this->assertSame(
            ['0', ['Agent sales could not be turned on: MONEI has AI agent checkout off. Try again later.']],
            [$model->getValue(), $this->warnings]
        );
    }

    /**
     * Contract test 18 and "Registration" rule 6. Bug: a manual key replacement or "Use Default" on a scoped key leaves MONEI
     * signing with the old key; or the deregister runs before the commit, so a rolled-back save still sends it; or
     * `bin/magento config:set` (the row ID is set after beforeSave) skips it; or a child scope that overrides an
     * inherited scoped key retires the parent's registration and asks for a reconnect.
     *
     * @dataProvider keyReplacements
     */
    public function testReplacingAScopedKeyRetiresItsRegistrationAfterTheCommit(
        bool $delete,
        ?int $rowId,
        string $keyScope,
        array $expectedAuthorizations,
        array $expectedState
    ): void {
        [$scope, $scopeId] = explode('/', $keyScope);
        $this->connect($scope, (int) $scopeId, 'test', 'mk_test_old', 'mksec_old');
        $this->register($scope, (int) $scopeId, 'test', '');
        $this->db->rows['default/0/' . self::TOGGLE] = '1';
        $model = $this->model(
            self::TEST_KEY,
            'pk_test_manual',
            [self::TEST_KEY => 'mk_test_old'],
            ['test' => CredentialValue::fingerprint('mk_test_old')]
        );
        $model->setId($rowId);

        if ($delete) {
            $model->beforeDelete();
            $model->afterDelete();
        } else {
            $model->beforeSave();
            $model->afterSave();
        }
        $authorizationsBeforeCommit = $this->authorizations();
        $this->commit();

        $this->assertSame([], $authorizationsBeforeCommit);
        $this->assertSame($expectedAuthorizations, $this->authorizations());
        $this->assertSame($expectedState, $this->registration()->state('websites', 2, 'test'));
    }

    public function keyReplacements(): array
    {
        $reconnect = ['scope' => 'websites', 'scopeId' => 2, 'mode' => 'test', 'reconnect' => true];

        return [
            'manual key' => [false, 31, 'websites/2', ['mk_test_old'], $reconnect],
            'config:set' => [false, null, 'websites/2', ['mk_test_old'], $reconnect],
            '"Use Default"' => [true, 31, 'websites/2', ['mk_test_old'], $reconnect],
            'an inherited scoped key overridden' => [false, null, 'default/0', [], []],
        ];
    }

    /**
     * Run the commit callbacks, as the resource does after the save transaction commits
     */
    private function commit(): void
    {
        foreach ($this->commitCallbacks as $callback) {
            $callback();
        }
        $this->commitCallbacks = [];
    }
}
