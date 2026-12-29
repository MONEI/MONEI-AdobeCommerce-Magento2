<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Controller\Payment;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Redirect as MagentoRedirect;
use Magento\Sales\Model\Order;
use Monei\MoneiPayment\Controller\Payment\Cancel;
use Monei\MoneiPayment\Test\Unit\Service\Checkout\CartRecoveryFixture;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for Cancel controller
 */
class CancelTest extends TestCase
{
    use CartRecoveryFixture;

    /**
     * Bug: the buyer who cancels on the MONEI page comes back to an open order and an empty cart.
     */
    public function testTheBuyerCancelsAnUnpaidOrder(): void
    {
        $this->assertSame('checkout/cart', $this->openCancelPage($this->sessionOrder()));
        $this->assertSame([Order::STATE_CANCELED], $this->savedStates);
        $this->assertSame(['Payment was canceled. Quote was restored.'], $this->shown);
    }

    /**
     * Bug: an empty order of a lost checkout session was saved and answered the buyer with a 500, and a visit to this
     * page canceled an order of another payment method.
     *
     * @dataProvider foreignOrderProvider
     */
    public function testAnOrderThatIsNotAMoneiOrderStaysUnchanged(bool $hasOrder): void
    {
        $order = $hasOrder ? $this->sessionOrder('banktransfer') : $this->createMock(Order::class);

        $this->assertSame('checkout/cart', $this->openCancelPage($order));
        $this->assertSame([], $this->savedStates);
        $this->assertSame([], $this->shown);
    }

    /**
     * @return array
     */
    public static function foreignOrderProvider(): array
    {
        return ['no order in the session' => [false], 'another payment method' => [true]];
    }

    /**
     * @param Order $order
     * @return string The path of the page that the buyer sees
     */
    private function openCancelPage(Order $order): string
    {
        $recovery = $this->cartRecovery(Order::STATE_NEW);
        $this->orderLockIsFree();
        $this->session->method('getLastRealOrder')->willReturn($order);
        $this->session->method('restoreQuote')->willReturn(true);
        $path = '';
        $redirect = $this->createMock(MagentoRedirect::class);
        $redirect->method('setPath')->willReturnCallback(function (string $to) use (&$path, $redirect) {
            $path = $to;
            return $redirect;
        });

        $page = new Cancel($this->session, $recovery, $redirect, $this->createMock(HttpRequest::class));
        $this->assertSame($redirect, $page->execute());

        return $path;
    }
}
