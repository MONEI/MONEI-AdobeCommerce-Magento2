<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface as ModuleConfig;
use Monei\MoneiPayment\Model\Config\Source\Mode;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Connect\ConnectService;
use Monei\MoneiPayment\Service\Connect\FlagStore;
use Monei\MoneiPayment\Service\Logger;
use Throwable;

/**
 * The AgentShop registration of each Connect scope and mode at MONEI (`PUT /agent-shops/self`).
 *
 * A Connect scope is a scope with an `mk_` API key for the mode at that exact scope. Its AgentShop belongs to the
 * scope's default store view. The state of each (scope, scope id, mode) is one flag: `agentShopId`, `profileUrl`,
 * `enabled`, `installPrefix`, `host`, `storeId`, `signingSecret` (the copy taken at the last successful register),
 * and after a failure `httpStatus`, `pending` (the `enabled` value a retry sends), `mayBeRegistered`, `reconnect`
 * or `duplicateOf`.
 *
 * Under the lock of a (scope, scope id, mode), it reads the toggle, the mode and the keys from core_config_data, not
 * from the config cache: a commit callback runs before the config cache is cleaned.
 */
class AgentRegistration
{
    public const TOGGLE_PATH = 'payment/monei/agent_enabled';
    /** The tag of the cached feed files: a toggle off drops them */
    public const FEED_CACHE_TAG = 'MONEI_AGENT_FEED';

    private const FLAG_PREFIX = 'monei_agent_registration_';
    private const AVAILABILITY_CACHE = 'monei_agent_availability';
    private const AVAILABILITY_LIFETIME = 3600;
    private const TIMEOUT = 4;
    /** Seconds: longer than one PUT. */
    private const LOCK_WAIT = 10;
    public const MODES = ['test', 'live'];

    /**
     * @var CurlFactory
     */
    private CurlFactory $curlFactory;

    /**
     * @var CacheInterface
     */
    private CacheInterface $cache;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @var FlagStore
     */
    private FlagStore $flags;

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var MoneiApiClient
     */
    private MoneiApiClient $apiClient;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @var bool|null
     */
    private ?bool $available = null;

    /**
     * @param CurlFactory $curlFactory
     * @param CacheInterface $cache
     * @param LockManagerInterface $lockManager
     * @param FlagStore $flags
     * @param ResourceConnection $resource
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param MoneiApiClient $apiClient
     * @param Logger $logger
     */
    public function __construct(
        CurlFactory $curlFactory,
        CacheInterface $cache,
        LockManagerInterface $lockManager,
        FlagStore $flags,
        ResourceConnection $resource,
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager,
        MoneiApiClient $apiClient,
        Logger $logger
    ) {
        $this->curlFactory = $curlFactory;
        $this->cache = $cache;
        $this->lockManager = $lockManager;
        $this->flags = $flags;
        $this->resource = $resource;
        $this->scopeConfig = $scopeConfig;
        $this->storeManager = $storeManager;
        $this->apiClient = $apiClient;
        $this->logger = $logger;
    }

    /**
     * Check whether MONEI has agent checkout on: the toggle shows only then
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        if ($this->available === null) {
            $cached = $this->cache->load(self::AVAILABILITY_CACHE);
            // The cache gives false on a miss, so both answers are stored as words.
            if ($cached !== 'yes' && $cached !== 'no') {
                $cached = $this->request('GET', '/agent-shops/availability')['status'] === 200 ? 'yes' : 'no';
                $this->cache->save($cached, self::AVAILABILITY_CACHE, [], self::AVAILABILITY_LIFETIME);
            }
            $this->available = $cached === 'yes';
        }

        return $this->available;
    }

    /**
     * Mark the registrations that a toggle save changes as pending, so a retry sends them when the commit callback
     * never runs. Call it inside the config save transaction: a rollback removes the marks too.
     *
     * @param string $scope
     * @param int $scopeId
     * @return void
     */
    public function markPending(string $scope, int $scopeId): void
    {
        $enabled = $this->isToggleOn($scope, $scopeId);
        foreach ($this->toggleTargets($scope, $scopeId) as [$targetScope, $targetId, $mode]) {
            $state = $this->state($targetScope, $targetId, $mode);
            if ($enabled || $this->mayBeRegistered($state)) {
                $this->save($targetScope, $targetId, $mode, ['pending' => $enabled, 'httpStatus' => 0] + $state);
            }
        }
    }

    /**
     * Apply the committed toggle of a scope and of each Connect scope below it that inherits it: on registers the
     * current mode, off deregisters every mode
     *
     * @param string $scope
     * @param int $scopeId
     * @return void
     */
    public function saveToggle(string $scope, int $scopeId): void
    {
        $enabled = $this->isToggleOn($scope, $scopeId);
        if (!$enabled) {
            $this->cache->clean([self::FEED_CACHE_TAG]);
        }
        $targets = $this->toggleTargets($scope, $scopeId);
        if ($enabled && !$this->isAvailable()) {
            // The mark of markPending() would let a retry register anyway.
            foreach ($targets as [$targetScope, $targetId, $mode]) {
                $this->clearPending($targetScope, $targetId, $mode, $this->state($targetScope, $targetId, $mode));
            }
            return;
        }
        foreach ($targets as [$targetScope, $targetId, $mode]) {
            $this->sync($targetScope, $targetId, $mode, true, null);
        }
    }

    /**
     * Get the registrations that a toggle save at a scope changes, as [scope, scope id, mode]
     *
     * Toggle on: the current mode of the scope, and of each Connect scope below it with the same toggle value.
     * Toggle off: every mode of those scopes.
     *
     * @param string $scope
     * @param int $scopeId
     * @return array<int, array{0: string, 1: int, 2: string}>
     */
    private function toggleTargets(string $scope, int $scopeId): array
    {
        $enabled = $this->isToggleOn($scope, $scopeId);
        $targets = [];
        foreach ($this->scopesWithin($scope, $scopeId) as [$childScope, $childId]) {
            $isSaved = $childScope === $scope && $childId === $scopeId;
            if (!$isSaved && $this->isToggleOn($childScope, $childId) !== $enabled) {
                continue;
            }
            $current = $this->mode($childScope, $childId);
            foreach (self::MODES as $mode) {
                if (!$enabled) {
                    if ($isSaved || $this->mayBeRegistered($this->state($childScope, $childId, $mode))) {
                        $targets[] = [$childScope, $childId, $mode];
                    }
                } elseif ($mode === $current && ($isSaved || $this->isConnectScope($childScope, $childId, $mode))) {
                    // A scope below with no key of its own would only get a "Reconnect with MONEI" prompt.
                    $targets[] = [$childScope, $childId, $mode];
                }
            }
        }

        return $targets;
    }

    /**
     * Re-register a mode after Connect switched its keys at a scope
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param array $keys The new keys of the mode: apiKey and signingSecret
     * @return void
     */
    public function afterSwitch(string $scope, int $scopeId, string $mode, array $keys): void
    {
        $this->sync($scope, $scopeId, $mode, true, $keys);
    }

    /**
     * Register the current mode of each Connect scope with the toggle on at or below a scope whose mode changed
     *
     * @param string $scope
     * @param int $scopeId
     * @return void
     */
    public function afterModeChange(string $scope, int $scopeId): void
    {
        foreach ($this->scopesWithin($scope, $scopeId) as [$childScope, $childId]) {
            $mode = $this->mode($childScope, $childId);
            if ($this->isToggleOn($childScope, $childId) && $this->isConnectScope($childScope, $childId, $mode)) {
                $this->sync($childScope, $childId, $mode, true, null);
            }
        }
    }

    /**
     * Deregister a mode once with the key that a manual key replacement removed, and drop the local registration
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param string $oldKey
     * @return string|null The AgentShop that MONEI may still advertise, or null
     */
    public function retire(string $scope, int $scopeId, string $mode, string $oldKey): ?string
    {
        return $this->drop($scope, $scopeId, $mode, $oldKey, $this->isToggleOn($scope, $scopeId));
    }

    /**
     * Deregister each mode once before Disconnect clears the keys, and drop the local registrations
     *
     * @param string $scope
     * @param int $scopeId
     * @param array $keys The API key of each mode: the output of ConnectService::apiKeys()
     * @return string[] The AgentShops that MONEI may still advertise
     */
    public function disconnect(string $scope, int $scopeId, array $keys): array
    {
        $advertised = [];
        foreach (self::MODES as $mode) {
            $name = $this->drop($scope, $scopeId, $mode, (string) ($keys[$mode] ?? ''), false);
            if ($name !== null) {
                $advertised[] = $name;
            }
        }

        return $advertised;
    }

    /**
     * Send again each registration that failed with no answer, 429 or 5xx, with the toggle's value at this time
     *
     * @return void
     */
    public function retry(): void
    {
        foreach ($this->flags->codesWithPrefix(self::FLAG_PREFIX) as $code) {
            $state = $this->flags->get($code);
            if (is_array($state) && isset($state['pending'], $state['scope'], $state['scopeId'], $state['mode'])
                && self::isRetryable((int) ($state['httpStatus'] ?? 0))) {
                $this->sync(
                    (string) $state['scope'],
                    (int) $state['scopeId'],
                    (string) $state['mode'],
                    (bool) $state['pending'],
                    null
                );
            }
        }
    }

    /**
     * Retry, then align each Connect scope with its committed toggle and storefront URL. For the admin config page
     * load only: a cron run can build other storefront URLs than a web request.
     *
     * @return void
     */
    public function reconcile(): void
    {
        $this->retry();
        foreach ($this->scopesWithin(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0) as [$scope, $scopeId]) {
            $enabled = $this->isToggleOn($scope, $scopeId);
            $current = $this->mode($scope, $scopeId);
            foreach (self::MODES as $mode) {
                $state = $this->state($scope, $scopeId, $mode);
                if ($enabled && $mode === $current && $this->isConnectScope($scope, $scopeId, $mode)
                    && $this->isOutdated($scope, $scopeId, $mode, $state)) {
                    $this->sync($scope, $scopeId, $mode, true, null);
                } elseif (!$enabled && !empty($state['enabled']) && !isset($state['httpStatus'])) {
                    $this->sync($scope, $scopeId, $mode, false, null);
                }
            }
        }
    }

    /**
     * Get the registration state of a scope and mode. It holds the signing secret: never show or log it.
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @return array
     */
    public function state(string $scope, int $scopeId, string $mode): array
    {
        $state = $this->flags->get($this->flagCode($scope, $scopeId, $mode));

        return is_array($state) ? $state : [];
    }

    /**
     * Get the registration that a store view answers for in a mode: one with an AgentShop ID and a signing secret,
     * an enabled one first
     *
     * @param int $storeId
     * @param string $mode
     * @return array|null
     */
    public function registrationFor(int $storeId, string $mode): ?array
    {
        $found = null;
        foreach ($this->flags->codesWithPrefix(self::FLAG_PREFIX) as $code) {
            $state = $this->flags->get($code);
            if (!is_array($state) || ($state['mode'] ?? null) !== $mode || ($state['storeId'] ?? null) !== $storeId
                || empty($state['agentShopId']) || empty($state['signingSecret'])) {
                continue;
            }
            if (!empty($state['enabled'])) {
                return $state;
            }
            $found ??= $state;
        }

        return $found;
    }

    /**
     * Get the mode of a store view, the registration it answers for in that mode, and whether it sells through
     * agents now
     *
     * @param int $storeId
     * @return array{mode: string, registration: array|null, enabled: bool}
     */
    public function selling(int $storeId): array
    {
        $mode = $this->mode(ScopeInterface::SCOPE_STORES, $storeId);
        $registration = $this->registrationFor($storeId, $mode);
        // A failed deregister can leave a registration enabled: the committed toggle decides too. The payment takes
        // its key from the config cache, so a mode locked in env.php or config.php that differs from the committed
        // row would charge in the other mode.
        $paymentMode = $this->scopeConfig->getValue(ModuleConfig::MODE, ScopeInterface::SCOPE_STORE, $storeId);
        // A store view below the registered scope can have its own key, which can charge another MONEI account.
        $keyPath = ConnectService::path($mode, 'api_key');
        $paymentKey = (string) $this->scopeConfig->getValue($keyPath, ScopeInterface::SCOPE_STORE, $storeId);
        $scope = (string) ($registration['scope'] ?? '');
        $scopeId = (int) ($registration['scopeId'] ?? 0);
        // A switch whose register failed (a 409 for another account) leaves the old key registered: its secret
        // copy then differs from the committed secret of the new key.
        $enabled = !empty($registration['enabled'])
            && $this->isToggleOn(ScopeInterface::SCOPE_STORES, $storeId)
            && self::modeName($paymentMode) === $mode
            && $paymentKey === (string) $this->committed($keyPath, $scope, $scopeId)
            && $registration['signingSecret']
                === $this->committed(ConnectService::path($mode, 'signing_secret'), $scope, $scopeId);

        return ['mode' => $mode, 'registration' => $registration, 'enabled' => $enabled];
    }

    /**
     * Check whether a scope has an `mk_` key for a mode at that exact scope
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @return bool
     */
    public function isConnectScope(string $scope, int $scopeId, string $mode): bool
    {
        return strpos((string) $this->committed(ConnectService::path($mode, 'api_key'), $scope, $scopeId), 'mk_') === 0;
    }

    /**
     * Get the committed mode in effect at a scope
     *
     * @param string $scope
     * @param int $scopeId
     * @return string live or test
     */
    public function mode(string $scope, int $scopeId): string
    {
        return self::modeName($this->inherited(ModuleConfig::MODE, $scope, $scopeId));
    }

    /**
     * Get the storefront address of a registration, with no trailing slash
     *
     * @param array $state
     * @return string
     */
    public static function storefrontUrl(array $state): string
    {
        return 'https://' . ($state['host'] ?? '') . ($state['installPrefix'] ?? '');
    }

    /**
     * Send the wanted state of one registration under its lock
     *
     * $enabled true asks for the committed toggle. $enabled false is a retry of a failed deregister: it does
     * nothing when the toggle is on again, because that toggle save registers.
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param bool $enabled
     * @param array|null $keys The keys that a Connect switch passed
     * @return void
     */
    private function sync(string $scope, int $scopeId, string $mode, bool $enabled, ?array $keys): void
    {
        $locked = $this->withLock(
            $this->flagCode($scope, $scopeId, $mode),
            function () use ($scope, $scopeId, $mode, $enabled, $keys) {
                $this->syncLocked($scope, $scopeId, $mode, $enabled, $keys);
            }
        );
        if (!$locked) {
            $this->logger->warning(
                '[Agent] Registration lock wait ran out (' . $scope . '/' . $scopeId . '/' . $mode . ')'
            );
            $this->save(
                $scope,
                $scopeId,
                $mode,
                ['pending' => $enabled && $this->isToggleOn($scope, $scopeId), 'httpStatus' => 0]
                    + $this->state($scope, $scopeId, $mode)
            );
        }
    }

    /**
     * The body of sync(), run under the lock
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param bool $enabled
     * @param array|null $keys
     * @return void
     */
    private function syncLocked(string $scope, int $scopeId, string $mode, bool $enabled, ?array $keys): void
    {
        $state = $this->state($scope, $scopeId, $mode);
        $toggleOn = $this->isToggleOn($scope, $scopeId);
        if (!$enabled && $toggleOn) {
            $this->clearPending($scope, $scopeId, $mode, $state);
            return;
        }
        $enabled = $toggleOn;
        if (!$enabled && !$this->mayBeRegistered($state)) {
            $this->clearPending($scope, $scopeId, $mode, $state);
            return;
        }
        $key = (string) $this->committed(ConnectService::path($mode, 'api_key'), $scope, $scopeId);
        $secret = (string) $this->committed(ConnectService::path($mode, 'signing_secret'), $scope, $scopeId);
        if ($keys !== null) {
            // A newer switch already registered its own key.
            if (($keys['apiKey'] ?? null) !== $key) {
                return;
            }
            $secret = (string) ($keys['signingSecret'] ?? '');
        }
        $target = $this->target($scope, $scopeId);
        if ($target === null && ($enabled || !isset($state['installPrefix']))) {
            $this->logger->warning(
                '[Agent] Registration skipped: the scope has no store view (' . $scope . '/' . $scopeId . ')'
            );
            // Else the cron retry logs this again every 5 minutes.
            $this->clearPending($scope, $scopeId, $mode, $state);
            return;
        }
        if (!$enabled) {
            $this->send($scope, $scopeId, $mode, $state, $key, $secret, $target, false);
            return;
        }
        // Two scopes can share one storefront: one's duplicate check must not run while the other registers.
        $shopLock = self::shopLock($mode, $target);
        $locked = $this->withLock($shopLock, function () use ($scope, $scopeId, $mode, $state, $key, $secret, $target) {
            $duplicateOf = $this->duplicateOf($scope, $scopeId, $mode, $target);
            if ($duplicateOf !== null) {
                unset($state['pending'], $state['httpStatus'], $state['reconnect']);
                $this->save($scope, $scopeId, $mode, ['duplicateOf' => $duplicateOf] + $state);
                return;
            }
            $this->send($scope, $scopeId, $mode, $state, $key, $secret, $target, true);
        });
        if (!$locked) {
            $this->logger->warning(
                '[Agent] Storefront registration lock wait ran out (' . $scope . '/' . $scopeId . '/' . $mode . ')'
            );
            $this->save($scope, $scopeId, $mode, ['pending' => true, 'httpStatus' => 0] + $state);
        }
    }

    /**
     * Send one registration call and save its outcome
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param array $state
     * @param string $key
     * @param string $secret
     * @param array|null $target
     * @param bool $enabled
     * @return void
     */
    private function send(
        string $scope,
        int $scopeId,
        string $mode,
        array $state,
        string $key,
        string $secret,
        ?array $target,
        bool $enabled
    ): void {
        $prefix = $enabled ? $target['installPrefix'] : ($state['installPrefix'] ?? $target['installPrefix']);
        // Without a scoped key or its secret MONEI could not sign: an enable would only advertise a dead shop.
        $result = $key === '' || ($enabled && (strpos($key, 'mk_') !== 0 || $secret === ''))
            ? ['status' => 401, 'body' => []]
            : $this->put($key, $prefix, $enabled);
        $this->save($scope, $scopeId, $mode, $this->outcome($state, $result, $enabled, $prefix, $target, $secret));
    }

    /**
     * Get the state after a registration call
     *
     * @param array $state The state before the call
     * @param array $result The status and body of the call
     * @param bool $enabled
     * @param string $prefix
     * @param array|null $target
     * @param string $secret
     * @return array
     */
    private function outcome(
        array $state,
        array $result,
        bool $enabled,
        string $prefix,
        ?array $target,
        string $secret
    ): array {
        $status = $result['status'];
        if ($this->isApplied($result, $enabled)) {
            $new = [
                'agentShopId' => $result['body']['agentShopId'],
                'profileUrl' => $result['body']['profileUrl'],
                'enabled' => $enabled,
                'installPrefix' => $prefix,
                'host' => $enabled ? $target['host'] : ($state['host'] ?? $target['host'] ?? ''),
                'storeId' => $enabled ? $target['storeId'] : ($state['storeId'] ?? $target['storeId'] ?? 0),
            ];
            // A deregister keeps the copy: a replay of a paid attempt still verifies after toggle off.
            $copy = $enabled ? $secret : (string) ($state['signingSecret'] ?? '');
            if ($copy !== '') {
                $new['signingSecret'] = $copy;
            }

            return $new;
        }
        unset($state['pending'], $state['reconnect'], $state['duplicateOf']);
        $state['httpStatus'] = $status;
        if (self::isRetryable($status)) {
            $state['pending'] = $enabled;
        }
        if (($status >= 200 && $status < 300) || self::isRetryable($status)) {
            $state['mayBeRegistered'] = true;
            $state['installPrefix'] = $prefix;
            // The duplicate check of another scope compares it.
            $state['host'] = $enabled ? $target['host'] : ($state['host'] ?? $target['host'] ?? '');
        }
        if ($enabled && in_array($status, [401, 403], true)) {
            $state['reconnect'] = true;
        }
        if ($status === 404) {
            // MONEI turned agent checkout off: hide the toggle until availability says 200 again.
            $this->available = null;
            $this->cache->remove(self::AVAILABILITY_CACHE);
        }
        $this->logger->warning(
            '[Agent] Registration call failed with HTTP ' . $status . ' (enabled: ' . ($enabled ? 'yes' : 'no') . ')'
        );

        return $state;
    }

    /**
     * Deregister a mode once and drop its local registration
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param string $key
     * @param bool $reconnect Leave the "Reconnect with MONEI" prompt
     * @return string|null The AgentShop that MONEI may still advertise, or null
     */
    private function drop(string $scope, int $scopeId, string $mode, string $key, bool $reconnect): ?string
    {
        $advertised = null;
        $work = function () use ($scope, $scopeId, $mode, $key, $reconnect, &$advertised) {
            $state = $this->state($scope, $scopeId, $mode);
            if (!$this->mayBeRegistered($state)) {
                $this->forget($scope, $scopeId, $mode, $reconnect);
                return;
            }
            $target = $this->target($scope, $scopeId);
            $shop = [
                'host' => $state['host'] ?? $target['host'] ?? '',
                'installPrefix' => $state['installPrefix'] ?? $target['installPrefix'] ?? null,
            ];
            $deregister = function () use ($scope, $scopeId, $mode, $key, $reconnect, $state, $shop, &$advertised) {
                $this->forget($scope, $scopeId, $mode, $reconnect);
                $result = $key === '' || $shop['installPrefix'] === null
                    ? ['status' => 401, 'body' => []]
                    : $this->put($key, $shop['installPrefix'], false);
                if (!$this->isApplied($result, false)) {
                    $this->logger->error(
                        '[Agent] Deregistration failed with HTTP ' . $result['status']
                            . ': MONEI may still advertise the AgentShop'
                    );
                    $advertised = self::name($state);
                }
            };
            // Else another scope can register this storefront between the delete and the PUT, which then disables it.
            if (!$this->withLock(self::shopLock($mode, $shop), $deregister)) {
                $this->forget($scope, $scopeId, $mode, $reconnect);
                $advertised = self::name($state);
            }
        };
        if (!$this->withLock($this->flagCode($scope, $scopeId, $mode), $work)) {
            $state = $this->forget($scope, $scopeId, $mode, $reconnect);
            $advertised = $this->mayBeRegistered($state) ? self::name($state) : null;
        }

        return $advertised;
    }

    /**
     * Delete the local registration of a scope and mode
     *
     * The key is gone: a local copy of its signing secret must not stay.
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param bool $reconnect Leave the "Reconnect with MONEI" prompt
     * @return array The deleted state
     */
    private function forget(string $scope, int $scopeId, string $mode, bool $reconnect): array
    {
        $state = $this->state($scope, $scopeId, $mode);
        $this->flags->delete($this->flagCode($scope, $scopeId, $mode));
        if ($reconnect) {
            $this->save($scope, $scopeId, $mode, ['reconnect' => true]);
        }

        return $state;
    }

    /**
     * Get the name of the lock of a storefront in a mode
     *
     * @param string $mode
     * @param array $shop Its host and install prefix
     * @return string
     */
    private static function shopLock(string $mode, array $shop): string
    {
        return 'monei_agent_shop_' . hash('sha256', $mode . ' ' . self::storefrontUrl($shop));
    }

    /**
     * Run work under a lock: that of a scope and mode (its flag code), or the storefront lock inside it
     *
     * @param string $name
     * @param callable $work
     * @return bool False when the lock wait ran out and the work did not run
     */
    private function withLock(string $name, callable $work): bool
    {
        if (!$this->lockManager->lock($name, self::LOCK_WAIT)) {
            return false;
        }
        try {
            $work();
        } finally {
            $this->lockManager->unlock($name);
        }

        return true;
    }

    /**
     * Send `PUT /agent-shops/self`
     *
     * @param string $key
     * @param string $prefix
     * @param bool $enabled
     * @return array{status: int, body: array}
     */
    private function put(string $key, string $prefix, bool $enabled): array
    {
        return $this->request(
            'PUT',
            '/agent-shops/self',
            ['Authorization' => $key, 'Content-Type' => 'application/json'],
            (string) json_encode(['installPrefix' => $prefix, 'enabled' => $enabled])
        );
    }

    /**
     * Send a request to the MONEI API: 4 s, no redirects
     *
     * @param string $method GET or PUT
     * @param string $path
     * @param array $headers Header values by name
     * @param string $body
     * @return array{status: int, body: array} Status 0 when no answer came
     */
    private function request(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT);
        $curl->setOption(CURLOPT_FOLLOWLOCATION, false);
        $curl->setHeaders($headers + ['User-Agent' => $this->apiClient->getUserAgent()]);
        $url = $this->apiClient->apiBaseUrl() . $path;
        try {
            if ($method === 'GET') {
                $curl->get($url);
            } else {
                // The client has no PUT: a custom method over the POST setup sends the body as a PUT.
                $curl->setOption(CURLOPT_CUSTOMREQUEST, $method);
                $curl->post($url, $body);
            }
        } catch (Throwable $e) {
            return ['status' => 0, 'body' => []];
        }
        $decoded = json_decode((string) $curl->getBody(), true);

        return ['status' => (int) $curl->getStatus(), 'body' => is_array($decoded) ? $decoded : []];
    }

    /**
     * Check whether MONEI applied a registration call
     *
     * @param array $result The status and body of the call
     * @param bool $enabled
     * @return bool
     */
    private function isApplied(array $result, bool $enabled): bool
    {
        $body = $result['body'];

        return $result['status'] === 200 && ($body['enabled'] ?? null) === $enabled
            && is_string($body['agentShopId'] ?? null) && $body['agentShopId'] !== ''
            && is_string($body['profileUrl'] ?? null);
    }

    /**
     * Get the scope of another registration that MONEI may have enabled, with the same host, install prefix and mode
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param array $target
     * @return string|null "<scope>/<scope id>", or null
     */
    private function duplicateOf(string $scope, int $scopeId, string $mode, array $target): ?string
    {
        $own = $this->flagCode($scope, $scopeId, $mode);
        foreach ($this->flags->codesWithPrefix(self::FLAG_PREFIX) as $code) {
            $state = $this->flags->get($code);
            // A sent call with no clear answer counts; a `pending` mark that was never sent does not.
            if ($code !== $own && is_array($state) && (!empty($state['enabled']) || !empty($state['mayBeRegistered']))
                && ($state['mode'] ?? null) === $mode && ($state['host'] ?? null) === $target['host']
                && ($state['installPrefix'] ?? null) === $target['installPrefix']) {
                return $state['scope'] . '/' . $state['scopeId'];
            }
        }

        return null;
    }

    /**
     * Check whether a registration needs a register on admin load: never sent, deregistered while the toggle is
     * on, refused as a duplicate of a registration that is gone, or registered for another storefront URL. A failed
     * one waits for retry() or the next toggle save.
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param array $state
     * @return bool
     */
    private function isOutdated(string $scope, int $scopeId, string $mode, array $state): bool
    {
        if (isset($state['httpStatus'])) {
            return false;
        }
        $target = $this->target($scope, $scopeId);
        if (isset($state['duplicateOf'])) {
            return $target !== null && $this->duplicateOf($scope, $scopeId, $mode, $target) === null;
        }
        if (empty($state['enabled'])) {
            return true;
        }

        return $target !== null
            && (($state['installPrefix'] ?? null) !== $target['installPrefix']
                || ($state['host'] ?? null) !== $target['host']);
    }

    /**
     * Get the store view, host and install prefix of a scope's AgentShop: those of its default store view's
     * secure link URL, with `index.php` and the store code when the generated URLs hold them
     *
     * @param string $scope
     * @param int $scopeId
     * @return array{storeId: int, host: string, installPrefix: string}|null
     */
    private function target(string $scope, int $scopeId): ?array
    {
        try {
            if ($scope === ScopeInterface::SCOPE_STORES) {
                $store = $this->storeManager->getStore($scopeId);
            } elseif ($scope === ScopeInterface::SCOPE_WEBSITES) {
                $store = $this->storeManager->getWebsite($scopeId)->getDefaultStore();
            } else {
                $store = $this->storeManager->getDefaultStoreView();
            }
        } catch (Throwable $e) {
            return null;
        }
        if (!$store) {
            return null;
        }
        $url = (string) $store->getConfig(Store::XML_PATH_SECURE_BASE_LINK_URL);
        $port = parse_url($url, PHP_URL_PORT);
        $prefix = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        // Not getBaseUrl(): with rewrites off it adds the running script's name, `magento` in a cron or CLI run.
        if (!$store->getConfig(Store::XML_PATH_USE_REWRITES)) {
            $prefix .= '/index.php';
        }
        if ($store->isUseStoreInUrl()) {
            $prefix .= '/' . $store->getCode();
        }

        return [
            'storeId' => (int) $store->getId(),
            'host' => parse_url($url, PHP_URL_HOST) . ($port ? ':' . $port : ''),
            'installPrefix' => $prefix,
        ];
    }

    /**
     * Get the scope and each scope below it, as [scope, scope id] pairs
     *
     * @param string $scope
     * @param int $scopeId
     * @return array<int, array{0: string, 1: int}>
     */
    private function scopesWithin(string $scope, int $scopeId): array
    {
        $scopes = [[$scope, $scopeId]];
        if ($scope === ScopeConfigInterface::SCOPE_TYPE_DEFAULT) {
            foreach ($this->storeManager->getWebsites() as $website) {
                $scopes[] = [ScopeInterface::SCOPE_WEBSITES, (int) $website->getId()];
            }
        }
        if ($scope !== ScopeInterface::SCOPE_STORES) {
            foreach ($this->storeManager->getStores() as $store) {
                if ($scope === ScopeConfigInterface::SCOPE_TYPE_DEFAULT || (int) $store->getWebsiteId() === $scopeId) {
                    $scopes[] = [ScopeInterface::SCOPE_STORES, (int) $store->getId()];
                }
            }
        }

        return $scopes;
    }

    /**
     * Check whether the committed toggle in effect at a scope is on
     *
     * @param string $scope
     * @param int $scopeId
     * @return bool
     */
    private function isToggleOn(string $scope, int $scopeId): bool
    {
        return (bool) (int) $this->inherited(self::TOGGLE_PATH, $scope, $scopeId);
    }

    /**
     * Get the name of a `payment/monei/mode` value
     *
     * @param mixed $value
     * @return string live or test
     */
    private static function modeName($value): string
    {
        return (int) $value === Mode::MODE_TEST ? 'test' : 'live';
    }

    /**
     * Get the committed value in effect at a scope: its own row, else its website's, else the default row, else
     * the config.xml default
     *
     * @param string $path
     * @param string $scope
     * @param int $scopeId
     * @return string|null
     */
    private function inherited(string $path, string $scope, int $scopeId): ?string
    {
        $chain = [[$scope, $scopeId]];
        if ($scope === ScopeInterface::SCOPE_STORES) {
            try {
                $websiteId = (int) $this->storeManager->getStore($scopeId)->getWebsiteId();
                $chain[] = [ScopeInterface::SCOPE_WEBSITES, $websiteId];
            } catch (Throwable $e) {
                $chain = [[$scope, $scopeId]];
            }
        }
        if ($scope !== ScopeConfigInterface::SCOPE_TYPE_DEFAULT) {
            $chain[] = [ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0];
        }
        foreach ($chain as [$chainScope, $chainId]) {
            $value = $this->committed($path, $chainScope, $chainId);
            if ($value !== null) {
                return $value;
            }
        }
        $default = $this->scopeConfig->getValue($path, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);

        return $default === null ? null : (string) $default;
    }

    /**
     * Get the committed core_config_data value of a path at one exact scope
     *
     * @param string $path
     * @param string $scope
     * @param int $scopeId
     * @return string|null Null when the scope has no row
     */
    private function committed(string $path, string $scope, int $scopeId): ?string
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('core_config_data'), ['value'])
            ->where('path = ?', $path)
            ->where('scope = ?', $scope)
            ->where('scope_id = ?', $scopeId);
        $value = $connection->fetchOne($select);

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Check whether MONEI may have an enabled AgentShop for a state
     *
     * @param array $state
     * @return bool
     */
    private function mayBeRegistered(array $state): bool
    {
        return !empty($state['enabled']) || isset($state['pending']) || !empty($state['mayBeRegistered']);
    }

    /**
     * Remove a retry mark that no longer applies
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param array $state
     * @return void
     */
    private function clearPending(string $scope, int $scopeId, string $mode, array $state): void
    {
        if (isset($state['pending'])) {
            unset($state['pending'], $state['httpStatus']);
            $this->save($scope, $scopeId, $mode, $state);
        }
    }

    /**
     * Save a state with its scope and mode
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @param array $state
     * @return void
     */
    private function save(string $scope, int $scopeId, string $mode, array $state): void
    {
        $this->flags->set(
            $this->flagCode($scope, $scopeId, $mode),
            ['scope' => $scope, 'scopeId' => $scopeId, 'mode' => $mode] + $state
        );
    }

    /**
     * Get the flag code of a scope and mode
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $mode
     * @return string
     */
    private function flagCode(string $scope, int $scopeId, string $mode): string
    {
        return self::FLAG_PREFIX . $scope . '_' . $scopeId . '_' . $mode;
    }

    /**
     * Get the name of an AgentShop for the admin: its profile URL, else its storefront address
     *
     * @param array $state
     * @return string
     */
    private static function name(array $state): string
    {
        if (!empty($state['profileUrl'])) {
            return (string) $state['profileUrl'];
        }

        return self::storefrontUrl($state);
    }

    /**
     * Check whether a registration status is worth a retry: no answer, 429 or 5xx
     *
     * @param int $status
     * @return bool
     */
    private static function isRetryable(int $status): bool
    {
        return $status === 0 || $status === 429 || ($status >= 500 && $status <= 599);
    }
}
