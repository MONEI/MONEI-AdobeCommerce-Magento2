<?php

/**
 * Test for Redirect controller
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
use Magento\Framework\Controller\Result\Redirect as MagentoRedirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monei\Model\Payment as MoneiPayment;
use Monei\Model\PaymentNextAction;
use Monei\MoneiPayment\Api\LockManagerInterface;
use Monei\MoneiPayment\Api\Service\CreatePaymentInterface;
use Monei\MoneiPayment\Api\Service\Customer\CustomerServiceInterface;
use Monei\MoneiPayment\Controller\Payment\Redirect as RedirectController;
use Monei\MoneiPayment\Service\Api\OrderHeld;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Service\Shared\PaymentMethodCodeMapper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for Redirect controller
 *
 * @license  https://opensource.org/licenses/OSL-3.0 Open Software License 3.0
 * @link     https://docs.monei.com/api
 */
class RedirectTest extends TestCase
{
    /**
     * Redirect controller instance
     *
     * @var RedirectController
     */
    private $_controller;

    /**
     * Checkout session mock
     *
     * @var Session|MockObject
     */
    private $_checkoutSessionMock;

    /**
     * Create payment action mock
     *
     * @var CreatePaymentInterface|MockObject
     */
    private $_createPaymentMock;

    /**
     * Result redirect mock
     *
     * @var MagentoRedirect|MockObject
     */
    private $_resultRedirectMock;

    /**
     * Payment method code mapper mock
     *
     * @var PaymentMethodCodeMapper|MockObject
     */
    private $_paymentMethodCodeMapperMock;

    /**
     * Order mock
     *
     * @var Order|MockObject
     */
    private $_orderMock;

    /**
     * Address mock
     *
     * @var Address|MockObject
     */
    private $_addressMock;

    /**
     * Payment mock
     *
     * @var Payment|MockObject
     */
    private $_paymentMock;

    /**
     * Payment method mock
     *
     * @var MethodInterface|MockObject
     */
    private $_paymentMethodMock;

    /**
     * Monei payment mock
     *
     * @var MoneiPayment|MockObject
     */
    private $_moneiPaymentMock;

    /**
     * Payment next action mock
     *
     * @var PaymentNextAction|MockObject
     */
    private $_nextActionMock;

    /**
     * Customer service mock
     *
     * @var CustomerServiceInterface|MockObject
     */
    private $_customerServiceMock;

    /**
     * @var OrderPaymentRepositoryInterface|MockObject
     */
    private $orderPaymentRepository;

    /**
     * The order payment row as the database holds it
     *
     * @var Payment|MockObject
     */
    private $storedPayment;

    /**
     * @var int|null
     */
    private $orderEntityId = 123;

    /**
     * @var string
     */
    private $orderPaymentMethod = 'monei';

    /**
     * @var OrderRepositoryInterface|MockObject
     */
    private $orderRepository;

    /**
     * @var ManagerInterface|MockObject
     */
    private $messageManager;

    /**
     * @var LockManagerInterface|MockObject
     */
    private $lockManager;

    /**
     * Set up test environment
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->_checkoutSessionMock = $this->createMock(Session::class);
        $this->_createPaymentMock = $this->createMock(CreatePaymentInterface::class);
        $this->_resultRedirectMock = $this->createMock(MagentoRedirect::class);
        $this->_paymentMethodCodeMapperMock = $this->createMock(PaymentMethodCodeMapper::class);

        $this->_orderMock = $this->createMock(Order::class);
        $this->_addressMock = $this->createMock(Address::class);
        $this->_paymentMock = $this->createMock(Payment::class);
        $this->_paymentMethodMock = $this->createMock(MethodInterface::class);
        $this->_moneiPaymentMock = $this->createMock(MoneiPayment::class);
        $this->_nextActionMock = $this->createMock(PaymentNextAction::class);
        $this->_customerServiceMock = $this->createMock(CustomerServiceInterface::class);
        $this->orderPaymentRepository = $this->createMock(OrderPaymentRepositoryInterface::class);
        $this->storedPayment = $this->createMock(Payment::class);
        $this->orderPaymentRepository->method('get')->with(456)->willReturn($this->storedPayment);

        $storeMock = $this->createMock(StoreInterface::class);
        $storeMock->method('getId')->willReturn(2);
        $storeManagerMock = $this->createMock(StoreManagerInterface::class);
        $storeManagerMock->method('getStore')->willReturn($storeMock);

        // Configure session mock
        $this->_checkoutSessionMock->method('getLastRealOrder')->willReturn($this->_orderMock);

        // Configure order mock
        $this->_orderMock->method('getPayment')->willReturn($this->_paymentMock);
        $this->_orderMock->method('getId')->willReturn(123);
        $this->_orderMock->method('getEntityId')->willReturnCallback(fn () => $this->orderEntityId);
        $this->_orderMock->method('getIncrementId')->willReturn('100000123');
        // A string, as Magento returns it, at a total that a truncating cast sends one cent short.
        $this->_orderMock->method('getBaseGrandTotal')->willReturn('19.99');
        $this->_orderMock->method('getBaseCurrencyCode')->willReturn('EUR');
        $this->_orderMock->method('getBillingAddress')->willReturn($this->_addressMock);

        // Configure address mock
        $this->_addressMock->method('getFirstname')->willReturn('John');
        $this->_addressMock->method('getLastname')->willReturn('Doe');
        $this->_addressMock->method('getEmail')->willReturn('test@example.com');
        $this->_addressMock->method('getTelephone')->willReturn('123456789');
        $this->_addressMock->method('getStreet')->willReturn(['123 Main St']);
        $this->_addressMock->method('getCity')->willReturn('New York');
        $this->_addressMock->method('getCountryId')->willReturn('US');
        $this->_addressMock->method('getPostcode')->willReturn('10001');
        $this->_addressMock->method('getRegion')->willReturn('NY');

        // Configure payment mock
        $this->_paymentMock->method('getMethodInstance')->willReturn($this->_paymentMethodMock);
        $this->_paymentMock->method('getEntityId')->willReturn(456);
        $this->_paymentMock->method('getMethod')->willReturnCallback(fn () => $this->orderPaymentMethod);

        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);

        $this->_controller = new RedirectController(
            $this->_checkoutSessionMock,
            $this->_createPaymentMock,
            $this->_resultRedirectMock,
            $this->_paymentMethodCodeMapperMock,
            $this->_customerServiceMock,
            $storeManagerMock,
            $this->orderPaymentRepository,
            $this->orderRepository,
            $this->messageManager,
            $this->createMock(Logger::class),
            $this->lockManager
        );
    }

    /**
     * Contract test 1: guest payments must not create orphan MONEI customers.
     *
     * @return void
     */
    public function testGuestOrderIsNotLinkedToAMoneiCustomer(): void
    {
        $this->_customerServiceMock->expects($this->never())->method('getOrCreateCustomerId');
        $this->_moneiPaymentMock->method('getNextAction')->willReturn(null);
        $this->_resultRedirectMock->method('setPath')->willReturnSelf();

        $this->_createPaymentMock
            ->expects($this->once())
            ->method('execute')
            ->with($this->callback(fn (array $data) => !array_key_exists('customerId', $data)))
            ->willReturn($this->_moneiPaymentMock);

        $this->_controller->execute();
    }

    /**
     * Bug: the redirect payment of a 19.99 order was created for 1998, one cent short.
     *
     * @return void
     */
    public function testRedirectPaymentOf1999SendsTheRoundedAmount(): void
    {
        $this->_moneiPaymentMock->method('getNextAction')->willReturn(null);
        $this->_resultRedirectMock->method('setPath')->willReturnSelf();

        $this->_createPaymentMock
            ->expects($this->once())
            ->method('execute')
            ->with($this->callback(fn (array $data) => $data['amount'] === 1999))
            ->willReturn($this->_moneiPaymentMock);

        $this->_controller->execute();
    }

    /**
     * Contract test 3: a customer API outage must not block checkout.
     *
     * @return void
     */
    public function testLoggedInOrderIsPaidWithoutCustomerIdWhenLinkFails(): void
    {
        $this->_orderMock->method('getCustomerId')->willReturn(42);
        $this->_customerServiceMock->method('getOrCreateCustomerId')->willReturn(null);
        $this->_moneiPaymentMock->method('getNextAction')->willReturn(null);
        $this->_resultRedirectMock->method('setPath')->willReturnSelf();

        $this->_createPaymentMock
            ->expects($this->once())
            ->method('execute')
            ->with($this->callback(fn (array $data) => !array_key_exists('customerId', $data)))
            ->willReturn($this->_moneiPaymentMock);

        $this->_controller->execute();
    }

    /**
     * The MONEI customer of the current store's account is linked to the payment.
     *
     * @return void
     */
    public function testLoggedInOrderSendsTheLinkedCustomerId(): void
    {
        $this->_orderMock->method('getCustomerId')->willReturn(42);
        $this->_orderMock->method('getCustomerEmail')->willReturn('buyer@example.com');
        $this->_orderMock->method('getCustomerFirstname')->willReturn('Jane');
        $this->_orderMock->method('getCustomerLastname')->willReturn('Roe');
        $this->_customerServiceMock
            ->expects($this->once())
            ->method('getOrCreateCustomerId')
            ->with(42, 2, 'buyer@example.com', 'Jane Roe', '123456789')
            ->willReturn('cus_123');
        $this->_moneiPaymentMock->method('getNextAction')->willReturn(null);
        $this->_resultRedirectMock->method('setPath')->willReturnSelf();

        $this->_createPaymentMock
            ->expects($this->once())
            ->method('execute')
            ->with($this->callback(fn (array $data) => ($data['customerId'] ?? null) === 'cus_123'
                && ($data['platformCustomerId'] ?? null) === 42))
            ->willReturn($this->_moneiPaymentMock);

        $this->_controller->execute();
    }

    /**
     * Test execute method with redirect URL
     *
     * @return void
     */
    public function testExecuteWithRedirectUrl(): void
    {
        // Payment method configuration
        $this->_paymentMethodMock->method('getCode')->willReturn('monei');

        // Payment method mapper
        $this->_paymentMethodCodeMapperMock->method('execute')->willReturn(['card']);

        // Set up next action with redirect URL
        $this->_nextActionMock->method('getRedirectUrl')->willReturn('https://monei.com/pay/123');

        // Configure Monei payment mock
        $this->_moneiPaymentMock->method('getNextAction')->willReturn($this->_nextActionMock);

        // Create payment action returns Monei payment
        $this->_createPaymentMock->method('execute')->willReturn($this->_moneiPaymentMock);

        // Configure result redirect
        $this->_resultRedirectMock->method('setUrl')->willReturnSelf();

        // Execute the controller
        $result = $this->_controller->execute();

        // Assert redirect is returned
        $this->assertSame($this->_resultRedirectMock, $result);
    }

    /**
     * Test execute method without redirect URL
     *
     * @return void
     */
    public function testExecuteWithoutRedirectUrl(): void
    {
        // Payment method configuration
        $this->_paymentMethodMock->method('getCode')->willReturn('monei');

        // Payment method mapper
        $this->_paymentMethodCodeMapperMock->method('execute')->willReturn(['card']);

        // Configure Monei payment mock with no next action
        $this->_moneiPaymentMock->method('getNextAction')->willReturn(null);

        // Create payment action returns Monei payment
        $this->_createPaymentMock->method('execute')->willReturn($this->_moneiPaymentMock);

        // Configure result redirect
        $this->_resultRedirectMock->method('setPath')->willReturnSelf();

        // Execute the controller
        $result = $this->_controller->execute();

        // Assert redirect is returned
        $this->assertSame($this->_resultRedirectMock, $result);
    }

    /**
     * Bug: the order keeps no mode of its payment, so after the merchant switches test to live, the payment's signed
     * callback is refused and the paid order never settles.
     * Bug: a save of the order's copy, loaded before the create call, drops the PENDING status that an earlier
     * payment of this order stored meanwhile; its SUCCEEDED callback then leaves the processing order uninvoiced.
     */
    public function testTheStoredOrderPaymentSavesTheModeOfTheCreatedPayment(): void
    {
        $this->_createPaymentMock->method('execute')
            ->willReturn(new MoneiPayment(['id' => 'pay_1', 'livemode' => false]));
        $this->_resultRedirectMock->method('setPath')->willReturnSelf();
        $stored = ['monei_payment_status' => 'PENDING'];
        $this->storedPayment->method('setAdditionalInformation')->willReturnCallback(
            function ($key, $value) use (&$stored) {
                $stored[$key] = $value;
                return $this->storedPayment;
            }
        );
        $saved = null;
        $this->orderPaymentRepository->expects($this->once())->method('save')->with($this->storedPayment)
            ->willReturnCallback(function ($payment) use (&$stored, &$saved) {
                $saved = $stored;
                return $payment;
            });

        $this->_controller->execute();

        $this->assertSame(['monei_payment_status' => 'PENDING', 'monei_payment_mode' => 'test'], $saved);
    }

    /**
     * Bug: a refused payment left the buyer on an error 500 with an empty cart and an open order that kept the stock.
     */
    public function testAFailedCreateCancelsTheOrderAndGivesTheCartBack(): void
    {
        $this->_createPaymentMock->method('execute')->willThrowException(
            new LocalizedException(__('Authentication error: Please check your MONEI API credentials'))
        );
        $stored = $this->storedOrder(Order::STATE_NEW, true);
        $this->orderRepository->expects($this->once())->method('save')->with($stored);
        $this->_checkoutSessionMock->expects($this->once())->method('restoreQuote')->willReturn(true);
        $this->expectErrorShown(
            'There was a problem processing your payment. Your cart has been restored so you can try again.'
        );
        $this->expectRedirectTo('checkout/cart');

        $this->_controller->execute();
    }

    /**
     * Bug: the buyer reads that the cart is back, but its quote does not exist any more.
     */
    public function testALostCartIsNotReportedAsRestored(): void
    {
        $this->_createPaymentMock->method('execute')->willThrowException(new LocalizedException(__('unavailable')));
        $this->storedOrder(Order::STATE_NEW, true);
        $this->_checkoutSessionMock->method('restoreQuote')->willReturn(false);
        $this->expectErrorShown('An unexpected error occurred. Please try again or contact customer support.');
        $this->expectRedirectTo('checkout/cart');

        $this->_controller->execute();
    }

    /**
     * Bug: with the cart back, a buyer whose order has a payment pays a second time.
     *
     * @dataProvider heldOrderProvider
     */
    public function testAnOrderWithAPaymentIsNotCanceledAndKeepsTheCartClosed(
        LocalizedException $failure,
        string $storedState,
        bool $isCancelable
    ): void {
        $this->_createPaymentMock->method('execute')->willThrowException($failure);
        $this->storedOrder($storedState, $isCancelable);
        $this->orderRepository->expects($this->never())->method('save');
        $this->_checkoutSessionMock->expects($this->never())->method('restoreQuote');
        $this->messageManager->expects($this->once())->method('addNoticeMessage');
        $this->expectRedirectTo('checkout/onepage/success');

        $this->_controller->execute();
    }

    /**
     * @return array
     */
    public static function heldOrderProvider(): array
    {
        $outage = new LocalizedException(__('unavailable'));

        return [
            'MONEI holds a payment, its callback is not here yet' =>
                [new OrderHeld(__('held')), Order::STATE_NEW, true],
            'outage, authorized order: Magento can cancel it' => [$outage, Order::STATE_PROCESSING, true],
            'outage, paid order on hold: Magento does not cancel it and gives no error' =>
                [$outage, Order::STATE_HOLDED, false],
        ];
    }

    /**
     * Bug: a cancel while a callback settles the order overwrites the paid order, and the buyer pays again.
     */
    public function testWithoutTheOrderLockTheOrderAndTheCartStayUnchanged(): void
    {
        $this->_createPaymentMock->method('execute')->willThrowException(new LocalizedException(__('unavailable')));
        $this->lockManager->method('executeWithOrderLock')->with('100000123')
            ->willThrowException(new LocalizedException(__('locked')));
        $this->orderRepository->expects($this->never())->method('save');
        $this->_checkoutSessionMock->expects($this->never())->method('restoreQuote');
        $this->expectErrorShown('An unexpected error occurred. Please try again or contact customer support.');
        $this->expectRedirectTo('checkout/cart');

        $this->_controller->execute();
    }

    /**
     * Bug: a reload after the cart was given back, or an expired session, has no order and answered error 500.
     */
    public function testWithoutAnOrderTheBuyerGoesToTheCart(): void
    {
        $this->orderEntityId = null;
        $this->_createPaymentMock->expects($this->never())->method('execute');
        $this->expectRedirectTo('checkout/cart');

        $this->_controller->execute();
    }

    /**
     * Bug: a visit to this page after a bank transfer order cancels that order when MONEI does not answer.
     */
    public function testAnOrderOfAnotherPaymentMethodStaysUnchanged(): void
    {
        $this->orderPaymentMethod = 'banktransfer';
        $this->_createPaymentMock->expects($this->never())->method('execute');
        $this->orderRepository->expects($this->never())->method('save');
        $this->expectRedirectTo('checkout/cart');

        $this->_controller->execute();
    }

    /**
     * The order as the database holds it after the create call. Its cancel works as in Magento: it changes a
     * cancelable order, and does nothing, without an error, to any other order.
     *
     * @param string $state
     * @param bool $isCancelable
     * @return Order|MockObject
     */
    private function storedOrder(string $state, bool $isCancelable)
    {
        $order = $this->createMock(Order::class);
        $order->method('getState')->willReturnCallback(function () use (&$state) {
            return $state;
        });
        $order->method('isCanceled')->willReturnCallback(function () use (&$state) {
            return $state === Order::STATE_CANCELED;
        });
        $order->method('cancel')->willReturnCallback(function () use (&$state, $isCancelable, $order) {
            $state = $isCancelable ? Order::STATE_CANCELED : $state;
            return $order;
        });
        $this->orderRepository->method('get')->with(123)->willReturn($order);
        $this->lockManager->method('executeWithOrderLock')->with('100000123')
            ->willReturnCallback(fn (string $incrementId, callable $callback) => $callback());

        return $order;
    }

    /**
     * @param string $text
     * @return void
     */
    private function expectErrorShown(string $text): void
    {
        $this->messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->callback(fn ($message) => (string) $message === $text));
    }

    /**
     * @param string $path
     * @return void
     */
    private function expectRedirectTo(string $path): void
    {
        $this->_resultRedirectMock->expects($this->once())->method('setPath')->with($path)->willReturnSelf();
    }
}
