<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Controller\Payment;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Monei\MoneiPayment\Api\Service\Checkout\CreateLoggedMoneiPaymentVaultInterface;
use Monei\MoneiPayment\Controller\Payment\VaultRedirect;
use Monei\MoneiPayment\Service\Api\OrderHeld;
use Monei\MoneiPayment\Service\Api\OutcomeUnknown;
use Monei\MoneiPayment\Test\Unit\Service\Checkout\CartRecoveryFixture;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit test for VaultRedirect controller
 */
class VaultRedirectTest extends TestCase
{
    use CartRecoveryFixture;

    /**
     * @var CreateLoggedMoneiPaymentVaultInterface|MockObject
     */
    private $createPayment;

    /**
     * @var bool
     */
    private bool $hasValidFormKey = true;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->createPayment = $this->createMock(CreateLoggedMoneiPaymentVaultInterface::class);
    }

    /**
     * Bug: a created payment without a redirect address counts as failed, and the buyer whose card is charged gets
     * the cart back.
     *
     * @dataProvider createdPaymentProvider
     */
    public function testACreatedPaymentSendsTheBuyerOn(?string $redirectUrl, array $expected): void
    {
        $this->createPayment->method('execute')->with('77', 'hash')
            ->willReturn(['success' => true, 'payment_id' => 'pay_1', 'redirect_url' => $redirectUrl]);

        $this->assertSame($expected, $this->payWithSavedCard($this->sessionOrder('monei_cc_vault')));
        $this->assertSame([], $this->savedStates);
        $this->assertSame([], $this->shown);
    }

    /**
     * @return array
     */
    public static function createdPaymentProvider(): array
    {
        return [
            'redirect' => ['https://secure.monei.com/pay_1', ['https://secure.monei.com/pay_1']],
            'no redirect' => [null, ['monei/payment/complete', ['id' => 'pay_1']]],
        ];
    }

    /**
     * Bug: MONEI charges a saved card when it creates the payment. After a timeout or for a paid order, the buyer got
     * the cart back and paid a second time.
     *
     * @dataProvider failureProvider
     */
    public function testTheCartComesBackOnlyAfterAClearRefusal(
        LocalizedException $failure,
        string $path,
        array $savedStates,
        string $text
    ): void {
        $this->createPayment->method('execute')->willThrowException($failure);

        $this->assertSame([$path], $this->payWithSavedCard($this->sessionOrder('monei_cc_vault')));
        $this->assertSame($savedStates, $this->savedStates);
        $this->assertSame([$text], $this->shown);
    }

    /**
     * @return array
     */
    public static function failureProvider(): array
    {
        return [
            'clear refusal' => [
                new LocalizedException(__('Validation error: token')),
                'checkout/cart',
                [Order::STATE_CANCELED],
                'There was a problem processing your payment. Your cart has been restored so you can try again.',
            ],
            'unknown result' => [
                new OutcomeUnknown(__('timeout')),
                'checkout/onepage/success',
                [],
                'We could not confirm your payment. Do not pay again. '
                    . 'Contact us if you do not receive a confirmation.',
            ],
            'a payment holds the order' => [
                new OrderHeld(__('held')),
                'checkout/onepage/success',
                [],
                'This order already has a payment, so no new payment was started. '
                    . 'Contact us if you do not receive a confirmation.',
            ],
        ];
    }

    /**
     * Bug: a request without the form key, which another site can send, or for an order of another payment method
     * charges the saved card or cancels the order.
     *
     * @dataProvider refusedRequestProvider
     */
    public function testARefusedRequestChangesNothing(string $method, bool $hasValidFormKey, string $text): void
    {
        $this->hasValidFormKey = $hasValidFormKey;
        $this->createPayment->expects($this->never())->method('execute');

        $this->assertSame(['checkout/cart'], $this->payWithSavedCard($this->sessionOrder($method)));
        $this->assertSame([], $this->savedStates);
        $this->assertSame([$text], $this->shown);
    }

    /**
     * @return array
     */
    public static function refusedRequestProvider(): array
    {
        return [
            'no form key' => ['monei_cc_vault', false, 'Invalid form key. Please refresh the page and try again.'],
            'another payment method' =>
                ['banktransfer', true, 'No order found. Please return to checkout and try again.'],
        ];
    }

    /**
     * @param Order $order
     * @return array The target of the redirect
     */
    private function payWithSavedCard(Order $order): array
    {
        $recovery = $this->cartRecovery(Order::STATE_NEW);
        $this->orderLockIsFree();
        $this->session->method('getLastRealOrder')->willReturn($order);
        $this->session->method('restoreQuote')->willReturn(true);
        $formKeyValidator = $this->createMock(FormKeyValidator::class);
        $formKeyValidator->method('validate')->willReturn($this->hasValidFormKey);
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('public_hash')->willReturn('hash');
        $target = [];
        $redirect = $this->createMock(Redirect::class);
        foreach (['setPath', 'setUrl'] as $method) {
            $redirect->method($method)->willReturnCallback(function (...$arguments) use (&$target, $redirect) {
                $target = array_values(array_filter($arguments));
                return $redirect;
            });
        }

        $page = new VaultRedirect(
            $this->createMock(CustomerSession::class),
            $this->session,
            $this->createPayment,
            $formKeyValidator,
            $this->createMock(LoggerInterface::class),
            $redirect,
            $this->messages,
            $request,
            $recovery
        );
        $this->assertSame($redirect, $page->execute());

        return $target;
    }
}
