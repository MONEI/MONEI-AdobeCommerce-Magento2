<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Framework\Lock\LockManagerInterface;
use Monei\MoneiPayment\Api\LockManagerInterface as OrderLockManagerInterface;

/**
 * The framework lock and the module's order lock, in memory. A name in $busy is held by another request: its wait
 * runs out at once. $onLock runs on each framework lock call, as another request that acts while this one waits.
 */
class FakeLocks implements LockManagerInterface, OrderLockManagerInterface
{
    /**
     * @var array<string, true> Framework lock names held by another request
     */
    public array $busy = [];

    /**
     * @var array<string, true> Order increment IDs whose lock another request holds
     */
    public array $busyOrders = [];

    /**
     * @var callable|null Runs when a framework lock is asked for; its result, when a bool, is the answer
     */
    public $onLock = null;

    /**
     * @var array<string, true>
     */
    public array $held = [];

    /**
     * @inheritDoc
     */
    public function lock(string $name, int $timeout = -1): bool
    {
        if ($this->onLock !== null) {
            $answer = ($this->onLock)($name);
            if (is_bool($answer)) {
                return $answer;
            }
        }
        if (isset($this->busy[$name]) || isset($this->held[$name])) {
            return false;
        }
        $this->held[$name] = true;

        return true;
    }

    /**
     * @inheritDoc
     */
    public function unlock(string $name): bool
    {
        unset($this->held[$name]);

        return true;
    }

    /**
     * @inheritDoc
     */
    public function isLocked(string $name): bool
    {
        return isset($this->held[$name]) || isset($this->busy[$name]);
    }

    /**
     * @inheritDoc
     */
    public function lockOrder(string $incrementId, int $timeout = self::DEFAULT_LOCK_TIMEOUT): bool
    {
        if (isset($this->busyOrders[$incrementId])) {
            return false;
        }

        return $this->lock('order_' . $incrementId);
    }

    /**
     * @inheritDoc
     */
    public function unlockOrder(string $incrementId): bool
    {
        return $this->unlock('order_' . $incrementId);
    }

    /**
     * @inheritDoc
     */
    public function isOrderLocked(string $incrementId): bool
    {
        return $this->isLocked('order_' . $incrementId);
    }

    /**
     * @inheritDoc
     */
    public function lockPayment(string $orderId, string $paymentId, int $timeout = self::DEFAULT_LOCK_TIMEOUT): bool
    {
        throw new \LogicException('The agent order takes no payment lock.');
    }

    /**
     * @inheritDoc
     */
    public function unlockPayment(string $orderId, string $paymentId): bool
    {
        throw new \LogicException('The agent order takes no payment lock.');
    }

    /**
     * @inheritDoc
     */
    public function isPaymentLocked(string $orderId, string $paymentId): bool
    {
        throw new \LogicException('The agent order takes no payment lock.');
    }

    /**
     * @inheritDoc
     */
    public function waitForPaymentUnlock(
        string $orderId,
        string $paymentId,
        int $timeout = self::DEFAULT_MAX_WAIT_TIME,
        int $interval = self::DEFAULT_WAIT_INTERVAL
    ): bool {
        throw new \LogicException('The agent order takes no payment lock.');
    }

    /**
     * Run the callback: only the invoice takes a payment lock, and nothing else holds one
     *
     * @inheritDoc
     */
    public function executeWithPaymentLock(
        string $orderId,
        string $paymentId,
        callable $callback,
        int $timeout = self::DEFAULT_LOCK_TIMEOUT
    ) {
        return $callback();
    }

    /**
     * @inheritDoc
     */
    public function executeWithOrderLock(string $incrementId, callable $callback, int $timeout = self::DEFAULT_LOCK_TIMEOUT)
    {
        throw new \LogicException('The agent order locks orders with lockOrder.');
    }
}
