<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Checkout;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Monei\MoneiPayment\Service\Api\OrderHeld;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Monei\MoneiPayment\Service\Checkout\CartRecovery
 */
class CartRecoveryTest extends TestCase
{
    use CartRecoveryFixture;

    private const GENERAL_ERROR = 'An unexpected error occurred. Please try again or contact customer support.';

    /**
     * Bug: the order stays open and keeps the stock, or the buyer loses the cart.
     *
     * @dataProvider unpaidOrderProvider
     */
    public function testAnUnpaidOrderIsCanceledAndTheCartComesBack(
        string $state,
        ?LocalizedException $failure,
        string $text
    ): void {
        $recovery = $this->cartRecovery($state, $state === Order::STATE_NEW);
        $this->orderLockIsFree();
        $this->session->expects($this->once())->method('restoreQuote')->willReturn(true);

        $this->assertSame('checkout/cart', $recovery->recover($this->sessionOrder(), $failure));
        $this->assertSame([Order::STATE_CANCELED], $this->savedStates);
        $this->assertSame([$text], $this->shown);
    }

    /**
     * @return array
     */
    public static function unpaidOrderProvider(): array
    {
        return [
            'the payment failed: no detail of the failure shows' => [
                Order::STATE_NEW,
                new LocalizedException(__('Authentication error: Please check your MONEI API credentials')),
                'There was a problem processing your payment. Your cart has been restored so you can try again.',
            ],
            'the buyer canceled' => [Order::STATE_NEW, null, 'Payment was canceled. Quote was restored.'],
            'the callback of the canceled payment came first' =>
                [Order::STATE_CANCELED, null, 'Payment was canceled. Quote was restored.'],
        ];
    }

    /**
     * Bug: with the cart back, a buyer whose order has a payment pays a second time.
     *
     * @dataProvider heldOrderProvider
     */
    public function testAnOrderWithAPaymentIsNotCanceledAndTheCartStaysClosed(
        ?LocalizedException $failure,
        string $state,
        bool $isCancelable,
        string $text
    ): void {
        $recovery = $this->cartRecovery($state, $isCancelable);
        $this->orderLockIsFree();
        $this->session->expects($this->never())->method('restoreQuote');

        $this->assertSame('checkout/onepage/success', $recovery->recover($this->sessionOrder(), $failure));
        $this->assertSame([], $this->savedStates);
        $this->assertSame([$text], $this->shown);
    }

    /**
     * @return array
     */
    public static function heldOrderProvider(): array
    {
        $outage = new LocalizedException(__('unavailable'));
        $noNewPayment = 'This order already has a payment, so no new payment was started. '
            . 'Contact us if you do not receive a confirmation.';
        $notCanceled = 'This order already has a payment, so it was not canceled. '
            . 'Contact us if you do not receive a confirmation.';

        return [
            'MONEI holds a payment, its callback is not here yet' =>
                [new OrderHeld(__('held')), Order::STATE_NEW, true, $noNewPayment],
            'outage, authorized order: Magento can cancel it' =>
                [$outage, Order::STATE_PROCESSING, true, $noNewPayment],
            'outage, paid order on hold: Magento does not cancel it and gives no error' =>
                [$outage, Order::STATE_HOLDED, false, $noNewPayment],
            'the buyer opens the cancel page of an authorized order' =>
                [null, Order::STATE_PROCESSING, true, $notCanceled],
        ];
    }

    /**
     * Bug: a cancel while a callback settles the order overwrites the paid order, and the buyer pays again.
     */
    public function testWithoutTheOrderLockTheOrderAndTheCartStayUnchanged(): void
    {
        $recovery = $this->cartRecovery(Order::STATE_NEW);
        $this->lockManager->method('executeWithOrderLock')
            ->willThrowException(new LocalizedException(__('locked')));
        $this->session->expects($this->never())->method('restoreQuote');

        $this->assertSame('checkout/cart', $recovery->recover($this->sessionOrder()));
        $this->assertSame([], $this->savedStates);
        $this->assertSame([self::GENERAL_ERROR], $this->shown);
    }

    /**
     * Bug: the buyer reads that the cart is back, but its quote does not exist any more.
     */
    public function testALostCartIsNotReportedAsRestored(): void
    {
        $recovery = $this->cartRecovery(Order::STATE_NEW);
        $this->orderLockIsFree();
        $this->session->method('restoreQuote')->willReturn(false);

        $this->assertSame('checkout/cart', $recovery->recover($this->sessionOrder()));
        $this->assertSame([self::GENERAL_ERROR], $this->shown);
    }
}
