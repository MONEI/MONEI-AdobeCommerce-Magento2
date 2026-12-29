<?php

/**
 * Test for Complete controller
 *
 * @category  Monei
 * @package   Monei_MoneiPayment
 * @author    Monei <developers@monei.com>
 * @copyright 2022 Monei (https://monei.com)
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License 3.0
 * @link      https://docs.monei.com/api
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Controller\Payment;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\Phrase;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Monei\Model\Payment as MoneiPayment;
use Monei\MoneiPayment\Api\Service\GetPaymentInterface;
use Monei\MoneiPayment\Api\PaymentProcessingResultInterface;
use Monei\MoneiPayment\Api\PaymentProcessorInterface;
use Monei\MoneiPayment\Controller\Payment\Complete;
use Monei\MoneiPayment\Model\Api\MoneiApiClient;
use Monei\MoneiPayment\Model\Data\PaymentDTO;
use Monei\MoneiPayment\Model\Data\PaymentDTOFactory;
use Monei\MoneiPayment\Model\Service\StatusCodeHandler;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Test\Unit\Service\Checkout\CartRecoveryFixture;
use Monei\ObjectSerializer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for Complete controller
 *
 * @license  https://opensource.org/licenses/OSL-3.0 Open Software License 3.0
 * @link     https://docs.monei.com/api
 */
class CompleteTest extends TestCase
{
    use CartRecoveryFixture;

    /**
     * Complete controller instance
     *
     * @var Complete
     */
    private $_completeController;

    /**
     * Order repository mock
     *
     * @var OrderRepositoryInterface|MockObject
     */
    private $_orderRepositoryMock;

    /**
     * Redirect factory mock
     *
     * @var RedirectFactory|MockObject
     */
    private $_resultRedirectFactoryMock;

    /**
     * Logger mock
     *
     * @var Logger|MockObject
     */
    private $_loggerMock;

    /**
     * Payment processor mock
     *
     * @var PaymentProcessorInterface|MockObject
     */
    private $_paymentProcessorMock;

    /**
     * API client mock
     *
     * @var MoneiApiClient|MockObject
     */
    private $_apiClientMock;

    /**
     * Get payment service mock
     *
     * @var GetPaymentInterface|MockObject
     */
    private $_getPaymentServiceMock;

    /**
     * Request mock
     *
     * @var HttpRequest|MockObject
     */
    private $_requestMock;

    /**
     * Checkout session mock
     *
     * @var Session|MockObject
     */
    private $_checkoutSessionMock;

    /**
     * Message manager mock
     *
     * @var ManagerInterface|MockObject
     */
    private $_messageManagerMock;

    /**
     * Order factory mock
     *
     * @var OrderFactory|MockObject
     */
    private $_orderFactoryMock;

    /**
     * Payment DTO factory mock
     *
     * @var PaymentDTOFactory|MockObject
     */
    private $_paymentDtoFactoryMock;

    /**
     * Redirect mock
     *
     * @var Redirect|MockObject
     */
    private $_redirectMock;

    /**
     * Monei payment mock
     *
     * @var MoneiPayment|MockObject
     */
    private $_moneiPaymentMock;

    /**
     * Payment DTO mock
     *
     * @var PaymentDTO|MockObject
     */
    private $_paymentDtoMock;

    /**
     * Order mock
     *
     * @var Order|MockObject
     */
    private $_orderMock;

    /**
     * Payment processing result mock
     *
     * @var PaymentProcessingResultInterface|MockObject
     */
    private $_processingResultMock;

    /**
     * Set up test environment
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->_orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);
        $this->_resultRedirectFactoryMock = $this->createMock(RedirectFactory::class);
        $this->_loggerMock = $this->createMock(Logger::class);
        $this->_paymentProcessorMock = $this->createMock(PaymentProcessorInterface::class);
        $this->_apiClientMock = $this->createMock(MoneiApiClient::class);
        $this->_getPaymentServiceMock = $this->createMock(GetPaymentInterface::class);
        $this->_requestMock = $this->createMock(HttpRequest::class);
        $this->_orderFactoryMock = $this->createMock(OrderFactory::class);
        $this->_paymentDtoFactoryMock = $this->createMock(PaymentDTOFactory::class);
        $this->_redirectMock = $this->createMock(Redirect::class);
        $this->_moneiPaymentMock = $this->createMock(MoneiPayment::class);
        $this->_paymentDtoMock = $this->createMock(PaymentDTO::class);
        $this->_orderMock = $this->createMock(Order::class);
        $this->_processingResultMock = $this->createMock(PaymentProcessingResultInterface::class);

        // Configure redirect factory
        $this->_resultRedirectFactoryMock->method('create')->willReturn($this->_redirectMock);

        $recovery = $this->cartRecovery(Order::STATE_NEW);
        $this->_checkoutSessionMock = $this->session;
        $this->_messageManagerMock = $this->messages;
        $this->_orderFactoryMock->method('create')->willReturn($this->_orderMock);
        $this->_orderMock->method('load')->willReturnSelf();
        $this->_orderMock->method('getEntityId')->willReturn(123);

        $this->_completeController = new Complete(
            $this->_orderRepositoryMock,
            $this->_resultRedirectFactoryMock,
            $this->_loggerMock,
            $this->_paymentProcessorMock,
            $this->_apiClientMock,
            $this->_getPaymentServiceMock,
            $this->_requestMock,
            $this->_checkoutSessionMock,
            $this->_messageManagerMock,
            $this->_orderFactoryMock,
            $this->_paymentDtoFactoryMock,
            $recovery
        );
        $this->orderLockIsFree();
    }

    /**
     * Test successful payment redirect
     *
     * @return void
     */
    public function testExecuteWithSuccessfulPayment(): void
    {
        // Request parameters
        $params = [
            'id' => 'pay_123456',
            'orderId' => '100000123'
        ];
        $this->_requestMock->method('getParams')->willReturn($params);

        // Mock payment processor is not processing
        $this->_paymentProcessorMock->method('isProcessing')->willReturn(false);

        // GetPayment service returns a payment
        $this->_getPaymentServiceMock->method('execute')->willReturn($this->_moneiPaymentMock);

        // Payment DTO configuration
        $this->_paymentDtoMock->method('getId')->willReturn('pay_123456');
        $this->_paymentDtoMock->method('getOrderId')->willReturn('100000123');
        $this->_paymentDtoMock->method('getStatus')->willReturn('SUCCEEDED');
        $this->_paymentDtoMock->method('getRawData')->willReturn(['id' => 'pay_123456', 'status' => 'SUCCEEDED']);
        $this->_paymentDtoMock->method('isSucceeded')->willReturn(true);
        $this->_paymentDtoMock->method('isAuthorized')->willReturn(false);
        $this->_paymentDtoMock->method('isPending')->willReturn(false);
        $this->_paymentDtoMock->method('isMbway')->willReturn(false);

        // Factory returns the DTO
        $this
            ->_paymentDtoFactoryMock
            ->method('createFromPaymentObject')
            ->willReturn($this->_paymentDtoMock);

        // Process payment returns success
        $this->_processingResultMock->method('isSuccess')->willReturn(true);
        $this
            ->_paymentProcessorMock
            ->method('process')
            ->willReturn($this->_processingResultMock);

        // Redirect to success page
        $this
            ->_redirectMock
            ->method('setPath')
            ->willReturnSelf();

        // Execute the controller
        $result = $this->_completeController->execute();

        // Assert redirect
        $this->assertSame($this->_redirectMock, $result);
    }

    /**
     * Test pending payment (MBWay) redirect
     *
     * @return void
     */
    public function testExecuteWithPendingMbwayPayment(): void
    {
        // Request parameters
        $params = [
            'id' => 'pay_123456',
            'orderId' => '100000123'
        ];
        $this->_requestMock->method('getParams')->willReturn($params);

        // Mock payment processor is not processing
        $this->_paymentProcessorMock->method('isProcessing')->willReturn(false);

        // GetPayment service returns a payment
        $this->_getPaymentServiceMock->method('execute')->willReturn($this->_moneiPaymentMock);

        // Payment DTO configuration
        $this->_paymentDtoMock->method('getId')->willReturn('pay_123456');
        $this->_paymentDtoMock->method('getOrderId')->willReturn('100000123');
        $this->_paymentDtoMock->method('getStatus')->willReturn('PENDING');
        $this->_paymentDtoMock->method('getRawData')->willReturn(['id' => 'pay_123456', 'status' => 'PENDING']);
        $this->_paymentDtoMock->method('isSucceeded')->willReturn(false);
        $this->_paymentDtoMock->method('isAuthorized')->willReturn(false);
        $this->_paymentDtoMock->method('isPending')->willReturn(true);
        $this->_paymentDtoMock->method('isMbway')->willReturn(true);

        // Factory returns the DTO
        $this
            ->_paymentDtoFactoryMock
            ->method('createFromPaymentObject')
            ->willReturn($this->_paymentDtoMock);

        // Process payment returns success
        $this->_processingResultMock->method('isSuccess')->willReturn(true);
        $this
            ->_paymentProcessorMock
            ->method('process')
            ->willReturn($this->_processingResultMock);

        // Redirect to loading page
        $this
            ->_redirectMock
            ->method('setPath')
            ->willReturnSelf();

        // Execute the controller
        $result = $this->_completeController->execute();

        // Assert redirect
        $this->assertSame($this->_redirectMock, $result);
    }

    /**
     * Bug: the page of a failed payment gives the cart back for an order that is paid or can be paid: a newer order,
     * or an order that another payment holds. The buyer pays twice.
     *
     * @dataProvider failedPaymentProvider
     */
    public function testAFailedPaymentGivesBackOnlyTheCartOfItsCanceledOrder(
        array $payment,
        string $lastOrder,
        bool $isCanceled,
        ?bool $restoreResult,
        string $path,
        string $text
    ): void {
        // The session's copy is older than the cancel: only the stored order says that it is canceled.
        $this->_checkoutSessionMock->method('getLastRealOrder')->willReturn($this->sessionOrder());
        $this->_orderMock->method('getIncrementId')->willReturn($lastOrder);
        $this->_orderMock->method('isCanceled')->willReturn($isCanceled);
        $this->_checkoutSessionMock->expects($restoreResult === null ? $this->never() : $this->once())
            ->method('restoreQuote')->willReturn((bool) $restoreResult);

        $this->assertSame($path, $this->openPage($payment));
        $this->assertSame([$text], $this->shown);
    }

    /**
     * @return array
     */
    public static function failedPaymentProvider(): array
    {
        $tryAgain = 'There was a problem processing your payment. Please try again.';

        return [
            'failed' => [['status' => 'FAILED'], '100000123', true, true, 'checkout/cart',
                'There was a problem processing your payment. Your cart has been restored so you can try again.'],
            'failed, with a reason' => [['status' => 'FAILED', 'statusCode' => 'E201'], '100000123', true, true,
                'checkout/cart', 'Payment error: Transaction declined by the card-issuing bank'],
            'expired' => [['status' => 'EXPIRED'], '100000123', true, true, 'checkout/cart',
                'Your payment expired. Your cart has been restored so you can try again.'],
            'canceled' => [['status' => 'CANCELED'], '100000123', true, true, 'checkout/cart',
                'Your payment was canceled. Your cart has been restored so you can try again.'],
            'the cart does not exist any more' =>
                [['status' => 'FAILED'], '100000123', true, false, 'checkout/cart', $tryAgain],
            'the last order is a newer one' =>
                [['status' => 'FAILED'], '100000124', false, null, 'checkout/cart', $tryAgain],
            'another payment holds the order' => [['status' => 'FAILED'], '100000123', false, null,
                'checkout/onepage/success',
                'We could not confirm your payment. Do not pay again. '
                    . 'Contact us if you do not receive a confirmation.'],
        ];
    }

    /**
     * Bug: a failure of the restore answers the buyer with an error 500, or says that the cart is back.
     */
    public function testAFailedRestoreIsNotReportedAsRestored(): void
    {
        $this->_checkoutSessionMock->method('getLastRealOrder')->willReturn($this->sessionOrder());
        $this->_orderMock->method('getIncrementId')->willReturn('100000123');
        $this->_orderMock->method('isCanceled')->willReturn(true);
        $this->_checkoutSessionMock->method('restoreQuote')->willThrowException(new \RuntimeException('Deadlock'));

        $this->assertSame('checkout/cart', $this->openPage(['status' => 'FAILED']));
        $this->assertSame(['There was a problem processing your payment. Please try again.'], $this->shown);
    }

    /**
     * Bug: the page does not recognize Multibanco. The buyer, who pays later with the reference, waits on the loading
     * page without an end. Or the unpaid order gets the authorized status.
     */
    public function testAPendingMultibancoPaymentShowsTheOrderPageAndLeavesTheOrder(): void
    {
        $this->_checkoutSessionMock->expects($this->never())->method('restoreQuote');
        $this->_paymentProcessorMock->expects($this->never())->method('process');

        $path = $this->openPage(['status' => 'PENDING', 'paymentMethod' => ['method' => 'multibanco']]);

        $this->assertSame('checkout/onepage/success', $path);
        $this->assertSame([], $this->shown);
    }

    /**
     * Bug: the address without a payment ID gives the cart of a paid order back.
     *
     * @dataProvider missingPaymentIdProvider
     */
    public function testWithoutAPaymentIdTheCartFollowsTheSharedRule(string $method, array $saved, string $text): void
    {
        $this->_requestMock->method('getParams')->willReturn([]);
        $this->_checkoutSessionMock->method('getLastRealOrder')->willReturn($this->sessionOrder($method));
        $this->_checkoutSessionMock->expects($saved ? $this->once() : $this->never())
            ->method('restoreQuote')->willReturn(true);
        $path = '';
        $this->_redirectMock->method('setPath')->willReturnCallback(function (string $to) use (&$path) {
            $path = $to;
            return $this->_redirectMock;
        });

        $this->_completeController->execute();

        $this->assertSame('checkout/cart', $path);
        $this->assertSame($saved, $this->savedStates);
        $this->assertSame([$text], $this->shown);
    }

    /**
     * @return array
     */
    public static function missingPaymentIdProvider(): array
    {
        return [
            'unpaid MONEI order' => ['monei', [Order::STATE_CANCELED],
                'There was a problem processing your payment. Your cart has been restored so you can try again.'],
            'another payment method' =>
                ['banktransfer', [], 'There was a problem processing your payment. Please try again.'],
        ];
    }

    /**
     * Open the page of payment pay_1 of order 100000123
     *
     * @param array $payment The fields of MONEI's answer that differ
     * @return string The path of the page that the buyer sees
     */
    private function openPage(array $payment): string
    {
        $answer = $payment + ['id' => 'pay_1', 'amount' => 100, 'currency' => 'EUR', 'orderId' => '100000123'];
        $this->_requestMock->method('getParams')->willReturn(['id' => 'pay_1']);
        $this->_getPaymentServiceMock->method('execute')->with('pay_1')
            ->willReturn(ObjectSerializer::deserialize(json_decode(json_encode($answer)), MoneiPayment::class));
        $this->_paymentDtoFactoryMock->method('createFromPaymentObject')->willReturnCallback(
            fn (MoneiPayment $sdkPayment) => PaymentDTO::fromPaymentObject(new StatusCodeHandler(), $sdkPayment)
        );
        $this->_paymentProcessorMock->method('process')->willReturn($this->_processingResultMock);
        $path = '';
        $this->_redirectMock->method('setPath')->willReturnCallback(function (string $to) use (&$path) {
            $path = $to;
            return $this->_redirectMock;
        });

        $this->assertSame($this->_redirectMock, $this->_completeController->execute());

        return $path;
    }

    /**
     * Test with missing order ID that gets recovered from payment
     */
    public function testExecuteWithOrderIdFromPayment(): void
    {
        // Request parameters without order ID
        $params = [
            'id' => 'pay_123456'
        ];
        $this->_requestMock->method('getParams')->willReturn($params);

        // No order in session
        $this->_checkoutSessionMock->method('getLastRealOrder')->willReturn(null);

        // GetPayment service returns a payment
        $this->_getPaymentServiceMock->method('execute')->with('pay_123456')->willReturn($this->_moneiPaymentMock);

        // Payment DTO configuration
        $this->_paymentDtoMock->method('getId')->willReturn('pay_123456');
        $this->_paymentDtoMock->method('getOrderId')->willReturn('100000123');
        $this->_paymentDtoMock->method('getStatus')->willReturn('SUCCEEDED');
        $this->_paymentDtoMock->method('getRawData')->willReturn(['id' => 'pay_123456', 'status' => 'SUCCEEDED']);
        $this->_paymentDtoMock->method('isSucceeded')->willReturn(true);
        $this->_paymentDtoMock->method('isAuthorized')->willReturn(false);
        $this->_paymentDtoMock->method('isPending')->willReturn(false);
        $this->_paymentDtoMock->method('isMbway')->willReturn(false);

        // Factory returns the DTO
        $this
            ->_paymentDtoFactoryMock
            ->method('createFromPaymentObject')
            ->with($this->_moneiPaymentMock)
            ->willReturn($this->_paymentDtoMock);

        // Mock payment processor is not processing
        $this->_paymentProcessorMock->method('isProcessing')->with('100000123', 'pay_123456')->willReturn(false);

        // Process payment returns success
        $this->_processingResultMock->method('isSuccess')->willReturn(true);
        $this
            ->_paymentProcessorMock
            ->method('process')
            ->with('100000123', 'pay_123456', $this->anything())
            ->willReturn($this->_processingResultMock);

        // Redirect to success page
        $this
            ->_redirectMock
            ->method('setPath')
            ->with('checkout/onepage/success')
            ->willReturnSelf();

        // Execute the controller
        $result = $this->_completeController->execute();

        // Assert redirect
        $this->assertSame($this->_redirectMock, $result);
    }

    /**
     * Bug: the shop cannot read the payment or fails while it handles it, and a buyer who is charged already gets the
     * cart back and pays a second time.
     *
     * @dataProvider unknownResultProvider
     */
    public function testAnUnknownResultKeepsTheCartClosed(string $failing): void
    {
        $failure = new LocalizedException(__('unavailable'));
        $failing === 'request'
            ? $this->_requestMock->method('getParams')->willThrowException($failure)
            : $this->_requestMock->method('getParams')->willReturn(['id' => 'pay_123456']);
        $failing === 'read'
            ? $this->_getPaymentServiceMock->method('execute')->willThrowException($failure)
            : $this->_getPaymentServiceMock->method('execute')->willReturn($this->_moneiPaymentMock);
        $this->_paymentDtoMock->method('getId')->willReturn('pay_123456');
        $this->_paymentDtoMock->method('getOrderId')->willReturn('100000123');
        $this->_paymentDtoMock->method('getRawData')->willReturn([]);
        $this->_paymentDtoFactoryMock->method('createFromPaymentObject')->willReturn($this->_paymentDtoMock);
        $this->_paymentProcessorMock->method('process')->willThrowException($failure);

        $this->_checkoutSessionMock->expects($this->never())->method('restoreQuote');
        $this->_messageManagerMock->expects($this->never())->method('addErrorMessage');
        $this->_messageManagerMock->expects($this->once())->method('addNoticeMessage')->with(
            'We could not confirm your payment. Do not pay again. Contact us if you do not receive a confirmation.'
        );
        $this->_redirectMock->expects($this->once())->method('setPath')->with('checkout/onepage/success')
            ->willReturnSelf();

        $this->assertSame($this->_redirectMock, $this->_completeController->execute());
    }

    /**
     * @return array
     */
    public static function unknownResultProvider(): array
    {
        return [
            'MONEI does not give the payment' => ['read'],
            'the payment is read, its processing fails' => ['processing'],
            'the request fails before the read' => ['request'],
        ];
    }

    /**
     * Test with waiting for ongoing payment processing
     */
    public function testExecuteWithWaitingForProcessing(): void
    {
        // Request parameters
        $params = [
            'id' => 'pay_123456',
            'orderId' => '100000123'
        ];
        $this->_requestMock->method('getParams')->willReturn($params);

        // Mock payment processor is processing
        $this
            ->_paymentProcessorMock
            ->method('isProcessing')
            ->with('100000123', 'pay_123456')
            ->willReturn(true);

        // Wait for processing returns true
        $this
            ->_paymentProcessorMock
            ->method('waitForProcessing')
            ->with('100000123', 'pay_123456', 5)
            ->willReturn(true);

        // GetPayment service returns a payment
        $this->_getPaymentServiceMock->method('execute')->with('pay_123456')->willReturn($this->_moneiPaymentMock);

        // Payment DTO configuration
        $this->_paymentDtoMock->method('getId')->willReturn('pay_123456');
        $this->_paymentDtoMock->method('getOrderId')->willReturn('100000123');
        $this->_paymentDtoMock->method('getStatus')->willReturn('SUCCEEDED');
        $this->_paymentDtoMock->method('getRawData')->willReturn(['id' => 'pay_123456', 'status' => 'SUCCEEDED']);
        $this->_paymentDtoMock->method('isSucceeded')->willReturn(true);
        $this->_paymentDtoMock->method('isAuthorized')->willReturn(false);
        $this->_paymentDtoMock->method('isPending')->willReturn(false);
        $this->_paymentDtoMock->method('isMbway')->willReturn(false);

        // Factory returns the DTO
        $this
            ->_paymentDtoFactoryMock
            ->method('createFromPaymentObject')
            ->with($this->_moneiPaymentMock)
            ->willReturn($this->_paymentDtoMock);

        // Process payment returns success
        $this->_processingResultMock->method('isSuccess')->willReturn(true);
        $this
            ->_paymentProcessorMock
            ->method('process')
            ->with('100000123', 'pay_123456', $this->anything())
            ->willReturn($this->_processingResultMock);

        // Redirect to success page
        $this
            ->_redirectMock
            ->method('setPath')
            ->willReturnSelf();

        // Execute the controller
        $result = $this->_completeController->execute();

        // Assert redirect
        $this->assertSame($this->_redirectMock, $result);
    }

    /**
     * Test execute with timeout waiting for processing
     */
    public function testExecuteWithProcessingTimeout(): void
    {
        // Request parameters
        $params = [
            'id' => 'pay_123456',
            'orderId' => '100000123'
        ];
        $this->_requestMock->method('getParams')->willReturn($params);

        // Setup redirect
        $this
            ->_redirectMock
            ->method('setHeader')
            ->willReturnSelf();

        // GetPayment service returns a payment
        $this->_getPaymentServiceMock->method('execute')->willReturn($this->_moneiPaymentMock);

        // Payment DTO configuration
        $this->_paymentDtoMock->method('getId')->willReturn('pay_123456');
        $this->_paymentDtoMock->method('getOrderId')->willReturn('100000123');
        $this->_paymentDtoMock->method('getStatus')->willReturn('SUCCEEDED');
        $this->_paymentDtoMock->method('getRawData')->willReturn(['id' => 'pay_123456', 'status' => 'SUCCEEDED']);
        $this->_paymentDtoMock->method('isSucceeded')->willReturn(true);
        $this->_paymentDtoMock->method('isAuthorized')->willReturn(false);
        $this->_paymentDtoMock->method('isPending')->willReturn(false);

        // Factory returns the DTO
        $this->_paymentDtoFactoryMock->method('createFromPaymentObject')->willReturn($this->_paymentDtoMock);

        // Mock payment processor is processing and times out
        $this->_paymentProcessorMock->method('isProcessing')->willReturn(true);
        $this
            ->_paymentProcessorMock
            ->expects($this->once())
            ->method('waitForProcessing')
            ->with('100000123', 'pay_123456', 5)
            ->willReturn(false);  // Timeout - processing not completed

        // Logger should log timeout warning
        $this
            ->_loggerMock
            ->expects($this->once())
            ->method('warning')
            ->with('[Complete] Timeout waiting for payment processing', $this->anything());

        // Process payment returns success
        $this->_processingResultMock->method('isSuccess')->willReturn(true);
        $this->_paymentProcessorMock->method('process')->willReturn($this->_processingResultMock);

        // Should redirect to success page since payment status is SUCCEEDED
        $this
            ->_redirectMock
            ->expects($this->once())
            ->method('setPath')
            ->with('checkout/onepage/success')
            ->willReturnSelf();

        // Execute controller
        $result = $this->_completeController->execute();

        $this->assertSame($this->_redirectMock, $result);
    }

    /**
     * Test execute with processing completing during wait
     */
    public function testExecuteWithProcessingCompletingDuringWait(): void
    {
        // Request parameters
        $params = [
            'id' => 'pay_123456',
            'orderId' => '100000123'
        ];
        $this->_requestMock->method('getParams')->willReturn($params);

        // Setup redirect
        $this
            ->_redirectMock
            ->method('setHeader')
            ->willReturnSelf();

        // GetPayment service returns a payment
        $this->_getPaymentServiceMock->method('execute')->willReturn($this->_moneiPaymentMock);

        // Payment DTO configuration - this payment is FAILED despite processing success
        $this->_paymentDtoMock->method('getId')->willReturn('pay_123456');
        $this->_paymentDtoMock->method('getOrderId')->willReturn('100000123');
        $this->_paymentDtoMock->method('getStatus')->willReturn('FAILED');
        $this->_paymentDtoMock->method('getRawData')->willReturn(['id' => 'pay_123456', 'status' => 'FAILED']);
        $this->_paymentDtoMock->method('isSucceeded')->willReturn(false);  // Critical to use false here for failed payment
        $this->_paymentDtoMock->method('isAuthorized')->willReturn(false);
        $this->_paymentDtoMock->method('isPending')->willReturn(false);
        $this->_paymentDtoMock->method('isCanceled')->willReturn(false);
        $this->_paymentDtoMock->method('isExpired')->willReturn(false);

        // Factory returns the DTO
        $this->_paymentDtoFactoryMock->method('createFromPaymentObject')->willReturn($this->_paymentDtoMock);

        // Mock payment processor is processing but completes during wait
        $this->_paymentProcessorMock->method('isProcessing')->willReturn(true);
        $this
            ->_paymentProcessorMock
            ->expects($this->once())
            ->method('waitForProcessing')
            ->with('100000123', 'pay_123456', 5)
            ->willReturn(true);  // Successfully completed during wait

        // Test that the specific log messages are called
        $this
            ->_loggerMock
            ->expects($this->atLeastOnce())
            ->method('info')
            ->withConsecutive(
                [$this->stringContains('Payment is already being processed')],
                [$this->stringContains('Payment processing completed')]
            );

        // Process payment returns success (but payment status is failed)
        $this->_processingResultMock->method('isSuccess')->willReturn(true);
        $this->_paymentProcessorMock->method('process')->willReturn($this->_processingResultMock);

        $this->_checkoutSessionMock->method('getLastRealOrder')->willReturn($this->_orderMock);
        $this->_orderMock->method('getIncrementId')->willReturn('100000123');
        $this->_orderMock->method('isCanceled')->willReturn(true);

        // Quote should be restored for a failed payment
        $this
            ->_checkoutSessionMock
            ->expects($this->once())
            ->method('restoreQuote')
            ->willReturn(true);

        // Error message should be shown for failed payment
        $this
            ->_messageManagerMock
            ->expects($this->once())
            ->method('addErrorMessage');

        // Should redirect to cart for failed payment
        $this
            ->_redirectMock
            ->expects($this->once())
            ->method('setPath')
            ->with('checkout/cart')
            ->willReturnSelf();

        // Execute controller
        $result = $this->_completeController->execute();

        $this->assertSame($this->_redirectMock, $result);
    }

    /**
     * Test pending payment for non-MBWAY method (should go to loading page)
     */
    public function testExecuteWithPendingNonMBWayPayment(): void
    {
        // Request parameters
        $params = [
            'id' => 'pay_123456',
            'orderId' => '100000123'
        ];
        $this->_requestMock->method('getParams')->willReturn($params);

        // Setup redirect
        $this
            ->_redirectMock
            ->method('setHeader')
            ->willReturnSelf();

        // Mock payment processor is not processing
        $this->_paymentProcessorMock->method('isProcessing')->willReturn(false);

        // GetPayment service returns a payment
        $this->_getPaymentServiceMock->method('execute')->willReturn($this->_moneiPaymentMock);

        // Payment DTO configuration - pending payment, non-MBWAY
        $this->_paymentDtoMock->method('getId')->willReturn('pay_123456');
        $this->_paymentDtoMock->method('getOrderId')->willReturn('100000123');
        $this->_paymentDtoMock->method('getStatus')->willReturn('PENDING');
        $this->_paymentDtoMock->method('getRawData')->willReturn([
            'id' => 'pay_123456',
            'status' => 'PENDING'
        ]);
        $this->_paymentDtoMock->method('isSucceeded')->willReturn(false);
        $this->_paymentDtoMock->method('isAuthorized')->willReturn(false);
        $this->_paymentDtoMock->method('isPending')->willReturn(true);
        $this->_paymentDtoMock->method('isMultibanco')->willReturn(false);
        $this->_paymentDtoMock->method('isMbway')->willReturn(false);

        // Factory returns the DTO
        $this->_paymentDtoFactoryMock->method('createFromPaymentObject')->willReturn($this->_paymentDtoMock);

        // Logger should note redirection to loading page
        $this
            ->_loggerMock
            ->expects($this->once())
            ->method('info')
            ->with('[Complete] Payment still in pending state, redirecting to loading page', $this->anything());

        // Should redirect to loading page
        $this
            ->_redirectMock
            ->expects($this->once())
            ->method('setPath')
            ->with(
                'monei/payment/loading',
                [
                    'payment_id' => 'pay_123456',
                    'order_id' => '100000123'
                ]
            )
            ->willReturnSelf();

        // Execute controller
        $result = $this->_completeController->execute();
        $this->assertSame($this->_redirectMock, $result);
    }
}
