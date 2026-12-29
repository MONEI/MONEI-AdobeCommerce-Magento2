<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Checkout;

use Magento\Checkout\Model\Session;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Monei\MoneiPayment\Api\LockManagerInterface;
use Monei\MoneiPayment\Service\Checkout\CartRecovery;
use Monei\MoneiPayment\Service\Logger;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * A real CartRecovery on a stored order, for the tests of the module and of the pages that use it
 */
trait CartRecoveryFixture
{
    /**
     * @var Session|MockObject
     */
    private $session;

    /**
     * @var ManagerInterface|MockObject
     */
    private $messages;

    /**
     * @var LockManagerInterface|MockObject
     */
    private $lockManager;

    /**
     * The states of the stored order that were saved
     *
     * @var string[]
     */
    private array $savedStates = [];

    /**
     * The texts that the buyer sees
     *
     * @var string[]
     */
    private array $shown = [];

    /**
     * @param string $state The state of the order in the database
     * @param bool $isCancelable Magento's cancel changes a cancelable order, and does nothing, without an error, to
     *     any other order
     * @return CartRecovery
     */
    private function cartRecovery(string $state, bool $isCancelable = true): CartRecovery
    {
        $stored = $this->createMock(Order::class);
        $stored->method('getState')->willReturnCallback(function () use (&$state) {
            return $state;
        });
        $stored->method('isCanceled')->willReturnCallback(function () use (&$state) {
            return $state === Order::STATE_CANCELED;
        });
        $stored->method('cancel')->willReturnCallback(function () use (&$state, $isCancelable, $stored) {
            $state = $isCancelable ? Order::STATE_CANCELED : $state;
            return $stored;
        });
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->method('get')->with(123)->willReturn($stored);
        $orders->method('save')->willReturnCallback(function (Order $order) {
            $this->savedStates[] = $order->getState();
            return $order;
        });
        $this->session = $this->createMock(Session::class);
        $this->messages = $this->createMock(ManagerInterface::class);
        foreach (['addErrorMessage', 'addNoticeMessage'] as $method) {
            $this->messages->method($method)->willReturnCallback(function ($message) {
                $this->shown[] = (string) $message;
                return $this->messages;
            });
        }
        $this->lockManager = $this->createMock(LockManagerInterface::class);

        return new CartRecovery(
            $this->session,
            $orders,
            $this->lockManager,
            $this->messages,
            $this->createMock(Logger::class)
        );
    }

    /**
     * @return void
     */
    private function orderLockIsFree(): void
    {
        $this->lockManager->method('executeWithOrderLock')->with('100000123')
            ->willReturnCallback(fn (string $incrementId, callable $callback) => $callback());
    }

    /**
     * The last order of the checkout session
     *
     * @param string $method
     * @return Order|MockObject
     */
    private function sessionOrder(string $method = 'monei')
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(123);
        $order->method('getIncrementId')->willReturn('100000123');
        $order->method('getQuoteId')->willReturn(77);
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }
}
