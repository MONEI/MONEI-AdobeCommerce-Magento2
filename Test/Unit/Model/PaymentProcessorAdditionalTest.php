<?php declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Model;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockManagementInterface;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Status\History as OrderStatusHistory;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\ResourceModel\Order\Status\History\Collection as HistoryCollection;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Monei\Model\Payment as MoneiPayment;
use Monei\Api\PaymentsApi;
use Monei\MoneiClient;
use Monei\ObjectSerializer;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Data\OrderInterface as MoneiOrderInterface;
use Monei\MoneiPayment\Api\Data\PaymentErrorCodeInterface;
use Monei\MoneiPayment\Api\Data\PaymentInfoInterface;
use Monei\MoneiPayment\Api\Service\GetPaymentInterface;
use Monei\MoneiPayment\Api\LockManagerInterface;
use Monei\MoneiPayment\Api\PaymentProcessingResultInterface;
use Monei\MoneiPayment\Model\Api\MoneiApiClient;
use Monei\MoneiPayment\Model\Data\PaymentDTO;
use Monei\MoneiPayment\Model\Data\PaymentDTOFactory;
use Monei\MoneiPayment\Model\Data\PaymentProcessingResult;
use Monei\MoneiPayment\Model\Payment\Status;
use Monei\MoneiPayment\Model\PaymentProcessor;
use Monei\MoneiPayment\Model\Service\PaymentAmountMatcher;
use Monei\MoneiPayment\Model\Service\StatusCodeHandler;
use Monei\MoneiPayment\Service\Order\CreateVaultPayment;
use Monei\MoneiPayment\Service\Order\RestoredOrderStock;
use Monei\MoneiPayment\Service\InvoiceService;
use Monei\MoneiPayment\Service\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\NoAgentOrders;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Monei\MoneiPayment\Model\PaymentProcessor
 */
class PaymentProcessorAdditionalTest extends TestCase
{
    /**
     * The order of processPaymentForCancelledOrder()
     *
     * @var Order|MockObject
     */
    private $canceledOrder;

    use NoAgentOrders;

    /**
     * @var PaymentProcessor
     */
    private PaymentProcessor $paymentProcessor;

    /**
     * @var OrderRepositoryInterface|MockObject
     */
    private $orderRepository;

    /**
     * @var InvoiceService|MockObject
     */
    private $invoiceService;

    /**
     * @var LockManagerInterface|MockObject
     */
    private $lockManager;

    /**
     * @var Logger|MockObject
     */
    private $logger;

    /**
     * @var MoneiApiClient|MockObject
     */
    private $moneiApiClient;

    /**
     * @var MoneiPaymentModuleConfigInterface|MockObject
     */
    private $moduleConfig;

    /**
     * @var OrderSender|MockObject
     */
    private $orderSender;

    /**
     * @var SearchCriteriaBuilder|MockObject
     */
    private $searchCriteriaBuilder;

    /**
     * @var GetPaymentInterface|MockObject
     */
    private $getPaymentInterface;

    /**
     * @var OrderFactory|MockObject
     */
    private $orderFactory;

    /**
     * @var CreateVaultPayment|MockObject
     */
    private $createVaultPayment;

    /**
     * @var PaymentDTOFactory|MockObject
     */
    private $paymentDtoFactory;

    /**
     * @var ObjectManager
     */
    private $objectManager;

    /**
     * @var Order|MockObject
     */
    private $orderMock;

    /**
     * @var OrderPaymentInterface|MockObject
     */
    private $orderPaymentMock;

    /**
     * @var PaymentDTO|MockObject
     */
    private $paymentDtoMock;

    /** @var ModuleManager|MockObject */
    private $moduleManager;

    /** @var ObjectManagerInterface|MockObject */
    private $inventoryObjectManager;

    /** @var StoreManagerInterface|MockObject */
    private $storeManager;

    /** @var StockManagementInterface|MockObject */
    private $stockManagement;

    /** @var StockConfigurationInterface|MockObject */
    private $stockConfiguration;

    /** @var StockStateInterface|MockObject */
    private $stockState;

    protected function setUp(): void
    {
        $this->moduleManager = $this->createMock(ModuleManager::class);
        $this->inventoryObjectManager = $this->createMock(ObjectManagerInterface::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->stockManagement = $this->createMock(StockManagementInterface::class);
        $this->stockConfiguration = $this->createMock(StockConfigurationInterface::class);
        $this->stockState = $this->createMock(StockStateInterface::class);
        $this->objectManager = new ObjectManager($this);

        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->invoiceService = $this->createMock(InvoiceService::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->logger = $this->createMock(Logger::class);
        $this->moneiApiClient = $this->createMock(MoneiApiClient::class);
        $this->moduleConfig = $this->createMock(MoneiPaymentModuleConfigInterface::class);
        $this->orderSender = $this->createMock(OrderSender::class);
        $this->searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $this->getPaymentInterface = $this->createMock(GetPaymentInterface::class);
        $this->orderFactory = $this->createMock(OrderFactory::class);
        $this->createVaultPayment = $this->createMock(CreateVaultPayment::class);
        $this->paymentDtoFactory = $this->createMock(PaymentDTOFactory::class);
        $this->orderMock = $this->createMock(Order::class);
        $this->orderPaymentMock = $this->createMock(OrderPaymentInterface::class);
        $this->paymentDtoMock = $this->createMock(PaymentDTO::class);

        $this->paymentProcessor = new PaymentProcessor(
            $this->orderRepository,
            $this->invoiceService,
            $this->lockManager,
            $this->logger,
            $this->moneiApiClient,
            $this->moduleConfig,
            $this->orderSender,
            $this->searchCriteriaBuilder,
            $this->getPaymentInterface,
            $this->orderFactory,
            $this->createVaultPayment,
            $this->paymentDtoFactory,
            new PaymentAmountMatcher(),
            $this->restoredOrderStock(),
            $this->agentOrderWithNoRows()
        );
    }

    /**
     * Test waiting for processing with successful completion
     */
    public function testWaitForProcessingSuccess(): void
    {
        $orderId = '000000001';
        $paymentId = 'pay_123';

        // First check should return true (locked)
        $this
            ->lockManager
            ->expects($this->exactly(2))
            ->method('isOrderLocked')
            ->with($orderId)
            ->willReturnOnConsecutiveCalls(true, false);

        // First call should check isPaymentLocked, but second time shouldn't reach here
        $this
            ->lockManager
            ->expects($this->once())
            ->method('isPaymentLocked')
            ->with($orderId, $paymentId)
            ->willReturn(false);

        // Should resolve after checking both locks once
        $result = $this->paymentProcessor->waitForProcessing($orderId, $paymentId, 5);

        $this->assertTrue($result);
    }

    /**
     * Test markExistingCaptureHistoryAsNotified method with history entries
     */
    public function testMarkExistingCaptureHistoryAsNotified(): void
    {
        // For this test, we'll focus just on the private method markExistingCaptureHistoryAsNotified
        // instead of going through the whole process flow
        $incrementId = '000000001';

        // Create mock history entries
        $historyEntry1 = $this->createMock(OrderStatusHistory::class);
        $historyEntry2 = $this->createMock(OrderStatusHistory::class);
        $historyEntries = [$historyEntry1, $historyEntry2];

        // Configure order
        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getStatusHistories')->willReturn($historyEntries);
        $orderMock->method('getIncrementId')->willReturn($incrementId);

        // Configure historyEntry1 to match capture criteria
        $historyEntry1->method('getIsCustomerNotified')->willReturn(false);
        $historyEntry1->method('getComment')->willReturn('Captured amount of $100.00');
        $historyEntry1
            ->expects($this->once())
            ->method('setIsCustomerNotified')
            ->with(true)
            ->willReturnSelf();

        // Configure historyEntry2 to not match criteria
        $historyEntry2->method('getIsCustomerNotified')->willReturn(false);
        $historyEntry2->method('getComment')->willReturn('Order status changed');
        $historyEntry2->expects($this->never())->method('setIsCustomerNotified');

        // Mock repository
        $orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);
        $orderRepositoryMock
            ->expects($this->once())
            ->method('save')
            ->with($orderMock);

        // Mock logger for debugging
        $loggerMock = $this->createMock(Logger::class);
        $loggerMock->method('debug');

        // Create a processor with our specific mocks
        $processor = new PaymentProcessor(
            $orderRepositoryMock,
            $this->invoiceService,
            $this->lockManager,
            $loggerMock,
            $this->moneiApiClient,
            $this->moduleConfig,
            $this->orderSender,
            $this->searchCriteriaBuilder,
            $this->getPaymentInterface,
            $this->orderFactory,
            $this->createVaultPayment,
            $this->paymentDtoFactory,
            new PaymentAmountMatcher(),
            $this->restoredOrderStock(),
            $this->agentOrderWithNoRows()
        );

        // Access the private method
        $reflectionClass = new \ReflectionClass(PaymentProcessor::class);
        $method = $reflectionClass->getMethod('markExistingCaptureHistoryAsNotified');
        $method->setAccessible(true);

        // Execute the private method directly
        $method->invoke($processor, $orderMock);
    }

    /**
     * Test updatePaymentInformation with token saved
     */
    public function testUpdatePaymentInformationWithTokenSaved(): void
    {
        $paymentId = 'pay_123456';

        // Setup payment data
        $this
            ->paymentDtoMock
            ->expects($this->atLeastOnce())
            ->method('getId')
            ->willReturn($paymentId);
        $this
            ->paymentDtoMock
            ->expects($this->atLeastOnce())
            ->method('getStatus')
            ->willReturn('paid');
        $this
            ->paymentDtoMock
            ->expects($this->atLeastOnce())
            ->method('getAmount')
            ->willReturn(99.99);
        $this
            ->paymentDtoMock
            ->expects($this->atLeastOnce())
            ->method('getCurrency')
            ->willReturn('EUR');
        $this
            ->paymentDtoMock
            ->expects($this->atLeastOnce())
            ->method('getUpdatedAt')
            ->willReturn('2023-03-20T12:00:00Z');
        $this
            ->paymentDtoMock
            ->expects($this->once())
            ->method('isSucceeded')
            ->willReturn(true);
        $this
            ->paymentDtoMock
            ->expects($this->once())
            ->method('isAuthorized')
            ->willReturn(false);

        // Setup order with data for tokenization
        $this
            ->orderMock
            ->expects($this->once())
            ->method('getData')
            ->with(MoneiOrderInterface::ATTR_FIELD_MONEI_SAVE_TOKENIZATION)
            ->willReturn(true);

        $this
            ->orderMock
            ->expects($this->exactly(2))
            ->method('setData')
            ->withConsecutive(
                [MoneiOrderInterface::ATTR_FIELD_MONEI_SAVE_TOKENIZATION, true],
                [MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID, $paymentId]
            )
            ->willReturnSelf();

        // Setup order payment to receive additional info
        $this
            ->orderPaymentMock
            ->expects($this->exactly(6))
            ->method('setAdditionalInformation')
            ->withConsecutive(
                [PaymentInfoInterface::PAYMENT_ID, $paymentId],
                [PaymentInfoInterface::PAYMENT_STATUS, 'paid'],
                [PaymentInfoInterface::PAYMENT_AMOUNT, 99.99],
                [PaymentInfoInterface::PAYMENT_CURRENCY, 'EUR'],
                [PaymentInfoInterface::PAYMENT_UPDATED_AT, '2023-03-20T12:00:00Z'],
                [PaymentInfoInterface::PAYMENT_IS_CAPTURED, true]
            )
            ->willReturnSelf();

        // Setup vault payment creation
        $this
            ->createVaultPayment
            ->expects($this->once())
            ->method('execute')
            ->with($paymentId, $this->orderPaymentMock)
            ->willReturn(true);

        // Setup logger for debug message
        $this
            ->logger
            ->expects($this->once())
            ->method('debug')
            ->with('[Payment] Payment token creation successful');

        // Setup order to return payment
        $this
            ->orderMock
            ->expects($this->atLeastOnce())
            ->method('getPayment')
            ->willReturn($this->orderPaymentMock);

        // Use reflection to access private method
        $reflectionClass = new \ReflectionClass(PaymentProcessor::class);
        $method = $reflectionClass->getMethod('updatePaymentInformation');
        $method->setAccessible(true);

        // Execute the private method
        $method->invoke($this->paymentProcessor, $this->orderMock, $this->paymentDtoMock);
    }

    /**
     * Test getPaymentData with successful API response
     */
    public function testGetPaymentData(): void
    {
        $paymentId = 'pay_123456';

        // Create a mock MoneiPayment object
        $moneiPayment = $this->createMock(MoneiPayment::class);

        // Setup getPayment interface to return a MoneiPayment object
        $this
            ->getPaymentInterface
            ->expects($this->once())
            ->method('execute')
            ->with($paymentId)
            ->willReturn($moneiPayment);

        // Setup payment DTO factory
        $this
            ->paymentDtoFactory
            ->expects($this->once())
            ->method('createFromArray')
            ->willReturn($this->paymentDtoMock);

        $result = $this->paymentProcessor->getPaymentData($paymentId);

        $this->assertSame($this->paymentDtoMock, $result);
    }

    /**
     * Test getPaymentData with error response
     */
    public function testGetPaymentDataWithError(): void
    {
        $paymentId = 'pay_123456';
        $errorMessage = 'Payment not found';

        // Create a custom PaymentDTO that will throw an exception
        $customDtoFactory = $this->createMock(PaymentDTOFactory::class);
        $customDtoFactory
            ->expects($this->once())
            ->method('createFromArray')
            ->willThrowException(new LocalizedException(__('Failed to fetch payment data: ' . $errorMessage)));

        // Create a mock MoneiPayment object
        $moneiPayment = $this->createMock(MoneiPayment::class);

        // Setup getPayment interface to return a MoneiPayment object
        $this
            ->getPaymentInterface
            ->expects($this->once())
            ->method('execute')
            ->with($paymentId)
            ->willReturn($moneiPayment);

        // Create a new processor with our modified DTO factory
        $processor = new PaymentProcessor(
            $this->orderRepository,
            $this->invoiceService,
            $this->lockManager,
            $this->logger,
            $this->moneiApiClient,
            $this->moduleConfig,
            $this->orderSender,
            $this->searchCriteriaBuilder,
            $this->getPaymentInterface,
            $this->orderFactory,
            $this->createVaultPayment,
            $customDtoFactory,
            new PaymentAmountMatcher(),
            $this->restoredOrderStock(),
            $this->agentOrderWithNoRows()
        );

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Failed to fetch payment data: Payment not found');

        $processor->getPaymentData($paymentId);
    }

    /**
     * Test validatePaymentData with valid data
     */
    public function testValidatePaymentDataWithValidData(): void
    {
        $paymentData = [
            'id' => 'pay_123456',
            'status' => 'paid',
            'amount' => 99.99
        ];

        $result = $this->paymentProcessor->validatePaymentData($paymentData);

        $this->assertTrue($result);
    }

    /**
     * Test validatePaymentData with missing required fields
     */
    public function testValidatePaymentDataWithMissingFields(): void
    {
        $paymentData = [
            // Missing id
            'status' => 'paid',
            'amount' => 99.99
        ];

        // Should log debug message
        $this
            ->logger
            ->expects($this->once())
            ->method('debug')
            ->with('[Payment data validation failed] Missing required fields', $this->anything());

        $result = $this->paymentProcessor->validatePaymentData($paymentData);

        $this->assertFalse($result);
    }

    /**
     * Bug: processPaymentById builds the payment from id, status and amount only, so every cron sync fails with
     * "Missing required field: currency"; or it fetches with the current store's API key, not the order's store
     * (keys are per scope since Connect, and a cron has no store), so the fetch fails for other websites.
     */
    public function testProcessPaymentByIdAppliesTheFetchedPaymentWithTheOrderStoresKey(): void
    {
        $paymentId = 'af6029f80f5fc73a8ad2753eea0b1be0';
        $fetched = ObjectSerializer::deserialize(
            json_decode((string) json_encode([
                'id' => $paymentId,
                'orderId' => '000000123',
                'amount' => 1000,
                'currency' => 'EUR',
                'status' => 'EXPIRED',
            ])),
            '\Monei\Model\Payment'
        );
        $client = $this->getMockBuilder(MoneiClient::class)->disableOriginalConstructor()->getMock();
        $client->payments = $this->createMock(PaymentsApi::class);
        $client->payments->expects($this->once())->method('get')->with($paymentId)->willReturn($fetched);
        $this->moneiApiClient->expects($this->once())->method('getMoneiSdk')->with(3)->willReturn($client);
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(3);
        $order->method('getIncrementId')->willReturn('000000123');
        $order->method('getId')->willReturn(1);
        $order->method('getState')->willReturn(Order::STATE_PROCESSING);
        $order->method('getData')->willReturnCallback(function ($key) use ($paymentId) {
            return $key === MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID ? $paymentId : null;
        });
        $order->expects($this->once())->method('cancel');
        $this->orderFactory->method('create')->willReturn($order);
        $this->lockManager->method('lockOrder')->willReturn(true);
        $this->orderRepository->expects($this->once())->method('save')->with($order);
        $processor = new PaymentProcessor(
            $this->orderRepository,
            $this->invoiceService,
            $this->lockManager,
            $this->logger,
            $this->moneiApiClient,
            $this->moduleConfig,
            $this->orderSender,
            $this->searchCriteriaBuilder,
            $this->getPaymentInterface,
            $this->orderFactory,
            $this->createVaultPayment,
            new PaymentDTOFactory(new StatusCodeHandler()),
            new PaymentAmountMatcher(),
            $this->restoredOrderStock(),
            $this->agentOrderWithNoRows()
        );

        $this->assertTrue($processor->processPaymentById($order, $paymentId));
    }

    /**
     * Bug: the cron applies an AUTHORIZED answer that it fetched outside the order lock: a cancel callback that ran
     * in between canceled the order, and handleAuthorizedPayment() reopens it as authorized.
     */
    public function testProcessPaymentByIdLeavesTheOrderAloneWhenMoneiStillSaysAuthorized(): void
    {
        $fetched = ObjectSerializer::deserialize(
            json_decode((string) json_encode([
                'id' => 'af6029f80f5fc73a8ad2753eea0b1be0',
                'orderId' => '000000123',
                'amount' => 1000,
                'currency' => 'EUR',
                'status' => 'AUTHORIZED',
            ])),
            '\Monei\Model\Payment'
        );
        $client = $this->getMockBuilder(MoneiClient::class)->disableOriginalConstructor()->getMock();
        $client->payments = $this->createMock(PaymentsApi::class);
        $client->payments->method('get')->willReturn($fetched);
        $this->moneiApiClient->method('getMoneiSdk')->willReturn($client);
        $this->lockManager->expects($this->never())->method('lockOrder');
        $this->orderRepository->expects($this->never())->method('save');
        $processor = new PaymentProcessor(
            $this->orderRepository,
            $this->invoiceService,
            $this->lockManager,
            $this->logger,
            $this->moneiApiClient,
            $this->moduleConfig,
            $this->orderSender,
            $this->searchCriteriaBuilder,
            $this->getPaymentInterface,
            $this->orderFactory,
            $this->createVaultPayment,
            new PaymentDTOFactory(new StatusCodeHandler()),
            new PaymentAmountMatcher(),
            $this->restoredOrderStock(),
            $this->agentOrderWithNoRows()
        );

        $this->assertTrue($processor->processPaymentById($this->createMock(Order::class), 'af6029f80f5fc73a8ad2753eea0b1be0'));
    }

    /**
     * Test isProcessing method for concurrent processing detection
     */
    public function testProcessPaymentWithConcurrentProcessing(): void
    {
        $orderId = '000000001';
        $paymentId = 'pay_123456';

        // Set up isOrderLocked to return true
        $this
            ->lockManager
            ->expects($this->once())
            ->method('isOrderLocked')
            ->with($orderId)
            ->willReturn(true);

        // isPaymentLocked should not be called since isOrderLocked returns true
        $this
            ->lockManager
            ->expects($this->never())
            ->method('isPaymentLocked');

        // Call isProcessing directly
        $result = $this->paymentProcessor->isProcessing($orderId, $paymentId);

        // Should return true indicating the payment is being processed
        $this->assertTrue($result);
    }

    /**
     * Test process successful payment for a canceled order
     */
    public function testProcessSuccessfulPaymentForCanceledOrder(): void
    {
        $orderId = '000000001';
        $paymentId = 'pay_123456';
        $amount = 100.0;

        // Create order mock in canceled state
        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getId')->willReturn(1);
        $orderMock->method('getEntityId')->willReturn(1);
        $orderMock->method('getIncrementId')->willReturn($orderId);
        // First call returns CANCELED (triggers restore), subsequent calls return NEW then PROCESSING
        $orderMock->method('getState')->willReturnOnConsecutiveCalls(
            Order::STATE_CANCELED,  // Check in handleSuccessfulPayment (not PROCESSING)
            Order::STATE_CANCELED   // Check for CANCELED state (triggers restore)
        );
        $orderMock->method('canUnhold')->willReturn(false);
        $orderMock->method('getStoreId')->willReturn(1);
        $orderMock->method('getAllItems')->willReturn([]);  // No items for simplicity
        $orderMock->method('getStatusHistories')->willReturn([]);

        // Order state transitions: first to NEW (restore), then to PROCESSING (success)
        $orderMock
            ->expects($this->exactly(2))
            ->method('setState')
            ->withConsecutive([Order::STATE_NEW], [Order::STATE_PROCESSING]);
        // Status transitions: first to 'pending' (restore), then to config status (success)
        $orderMock
            ->expects($this->exactly(2))
            ->method('setStatus')
            ->withConsecutive(['pending'], [$this->anything()]);

        // Load order mock
        $this
            ->orderFactory
            ->method('create')
            ->willReturn($orderMock);

        $orderMock
            ->method('loadByIncrementId')
            ->with($orderId)
            ->willReturnSelf();

        // Lock management
        $this
            ->lockManager
            ->method('isOrderLocked')
            ->with($orderId)
            ->willReturn(false);

        $this
            ->lockManager
            ->method('lockOrder')
            ->willReturn(true);

        // Create payment DTO with successful status
        $paymentDtoMock = $this->createMock(PaymentDTO::class);
        $paymentDtoMock->method('getId')->willReturn($paymentId);
        $paymentDtoMock->method('getStatus')->willReturn(Status::SUCCEEDED);
        $paymentDtoMock->method('getAmount')->willReturn($amount);
        $paymentDtoMock->method('isSucceeded')->willReturn(true);

        // Setup payment DTO factory
        $this
            ->paymentDtoFactory
            ->method('createFromArray')
            ->willReturn($paymentDtoMock);

        // Mock order payment
        $paymentMock = $this->createMock(\Magento\Sales\Model\Order\Payment::class);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        // Create invoice mock
        $invoiceMock = $this->createMock(\Magento\Sales\Model\Order\Invoice::class);

        // Invoice service will be called to process the invoice
        $this
            ->invoiceService
            ->expects($this->once())
            ->method('processInvoice')
            ->with($orderMock, $paymentId)
            ->willReturn($invoiceMock);

        // Module config for status/email settings
        $this
            ->moduleConfig
            ->method('getConfirmedStatus')
            ->willReturn(Order::STATE_PROCESSING);

        $this
            ->moduleConfig
            ->method('shouldSendOrderEmail')
            ->willReturn(false);

        // Process the payment
        $result = $this->paymentProcessor->process($orderId, $paymentId, [
            'id' => $paymentId,
            'status' => Status::SUCCEEDED,
            'amount' => $amount * 100
        ]);

        // Verify result
        $this->assertTrue($result->isSuccessful());
        $this->assertEquals(Status::SUCCEEDED, $result->getStatus());
    }

    /**
     * Bug: a restored cancelled order kept the stock its cancel released, so the shop sells the paid items again.
     * With MSI, the cancel placed an order_canceled reservation; the restore places the same quantities negated as
     * order_placed, and names a SKU whose salable quantity is now below zero.
     */
    public function testARestoredOrderPlacesAnOrderPlacedReservationWithMsi(): void
    {
        $this->moduleManager->method('isEnabled')->willReturnMap([['Magento_InventorySales', true]]);
        $placed = [];
        $objects = [
            'Magento\InventorySales\Model\GetItemsToCancelFromOrderItem' => new class {
                public function execute($item): array
                {
                    $qty = $item->getQtyOrdered() - max($item->getQtyShipped(), $item->getQtyInvoiced())
                        - $item->getQtyCanceled();
                    return [new class ($item->getSku(), (float) $qty) {
                        private string $sku;
                        private float $qty;
                        public function __construct(string $sku, float $qty)
                        {
                            $this->sku = $sku;
                            $this->qty = $qty;
                        }
                        public function getSku(): string
                        {
                            return $this->sku;
                        }
                        public function getQuantity(): float
                        {
                            return $this->qty;
                        }
                    }];
                }
            },
            'Magento\InventorySalesApi\Api\PlaceReservationsForSalesEventInterface' => new class ($placed) {
                private array $placed;
                public function __construct(array &$placed)
                {
                    $this->placed = &$placed;
                }
                public function execute(array $items, $salesChannel, $salesEvent): void
                {
                    $this->placed[] = [$items, $salesChannel, $salesEvent->arguments, $salesEvent->extension];
                }
            },
            'Magento\InventorySalesApi\Api\Data\SalesEventExtensionFactory' => new class {
                public function create(array $arguments): array
                {
                    return $arguments;
                }
            },
            'Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface' => new class {
                public function execute(int $websiteId)
                {
                    return new class {
                        public function getStockId(): int
                        {
                            return 2;
                        }
                    };
                }
            },
            // As on a real stack: SKU-1 sold its last unit, so its index row is not salable and MSI's salable qty is 0.
            'Magento\InventorySalesApi\Model\GetStockItemDataInterface' => new class {
                public function execute(string $sku, int $stockId): ?array
                {
                    return $stockId !== 2 ? null : [
                        'SKU-1' => ['quantity' => 1.0, 'is_salable' => false],
                        'SKU-2' => ['quantity' => 6.0, 'is_salable' => true],
                    ][$sku];
                }
            },
            'Magento\InventoryReservations\Model\ResourceModel\GetReservationsQuantity' => new class {
                public function execute(string $sku, int $stockId): float
                {
                    return $sku === 'SKU-1' ? -2.0 : -1.0;
                }
            },
            'Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface' => new class {
                public function execute(string $sku, int $stockId)
                {
                    return new class {
                        public function isManageStock(): bool
                        {
                            return true;
                        }
                        public function getMinQty(): float
                        {
                            return 0.0;
                        }
                    };
                }
            },
            'Magento\InventorySalesApi\Api\GetProductSalableQtyInterface' => new class {
                public function execute(string $sku, int $stockId): float
                {
                    return $sku === 'SKU-1' ? 0.0 : 5.0;
                }
            },
        ];
        $this->inventoryObjectManager->method('get')->willReturnCallback(function (string $type) use ($objects) {
            return $objects[$type];
        });
        $this->inventoryObjectManager->method('create')->willReturnCallback(function (string $type, array $arguments) {
            if ($type !== 'Magento\InventorySalesApi\Api\Data\SalesEventInterface') {
                return $arguments;
            }
            return new class ($arguments) {
                public array $arguments;
                public $extension;
                public function __construct(array $arguments)
                {
                    $this->arguments = $arguments;
                }
                public function setExtensionAttributes($extension): void
                {
                    $this->extension = $extension;
                }
            };
        });
        $website = $this->createMock(\Magento\Store\Model\Website::class);
        $website->method('getCode')->willReturn('base');
        $this->storeManager->method('getWebsite')->with(1)->willReturn($website);

        $comments = $this->processPaymentForCancelledOrder();

        $this->assertSame([[
            [['sku' => 'SKU-1', 'qty' => -2.0], ['sku' => 'SKU-2', 'qty' => -1.0]],
            ['data' => ['type' => 'website', 'code' => 'base']],
            ['type' => 'order_placed', 'objectType' => 'order', 'objectId' => '42'],
            ['data' => ['objectIncrementId' => '000000001']],
        ]], $placed);
        $this->assertContains(
            'The restored order oversells these products: SKU-1. Their available quantity is now below zero.',
            $comments
        );
    }

    /**
     * Bug: without MSI, a restored cancelled order kept the stock that the cancel's backItemQty() returned. The
     * restore deducts it again, under the same conditions, even below zero, and names the oversold SKU.
     */
    public function testARestoredOrderDeductsTheLegacyStockAgain(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $deducted = [];
        $this->stockManagement->method('backItemQty')->willReturnCallback(
            function ($productId, $qty, $scopeId) use (&$deducted) {
                $deducted[] = [$productId, $qty, $scopeId];
                return true;
            }
        );
        $this->stockState->method('getStockQty')->willReturnMap([[10, 1, -1.0], [11, 1, 3.0]]);

        $comments = $this->processPaymentForCancelledOrder();

        $this->assertSame([[10, -2.0, 1], [11, -1.0, 1]], $deducted);
        $this->assertContains(
            'The restored order oversells these products: SKU-1. Their available quantity is now below zero.',
            $comments
        );
    }

    /**
     * Bug: an authorization that arrives after the cancel sets the order to processing, but its items stay canceled:
     * the merchant cannot capture the money, and the stock is sold twice.
     */
    public function testAnAuthorizationThatArrivesAfterTheCancelRestoresTheItemsAndTheStock(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $deducted = [];
        $this->stockManagement->method('backItemQty')->willReturnCallback(
            function ($productId, $qty, $scopeId) use (&$deducted) {
                $deducted[] = [$productId, $qty, $scopeId];
                return true;
            }
        );
        $this->stockState->method('getStockQty')->willReturn(3.0);
        $this->invoiceService->expects($this->never())->method('processInvoice');

        $comments = $this->processPaymentForCancelledOrder(true, false, true, null, Status::AUTHORIZED);

        $this->assertSame(Order::STATE_PROCESSING, $this->canceledOrder->getState());
        $this->assertSame([[10, -2.0, 1], [11, -1.0, 1]], $deducted);
        $this->assertSame([0.0, 0.0], $this->canceledQuantities());
        $this->assertContains(
            'Order restored: MONEI has a payment for it (AUTHORIZED) after the order was cancelled.',
            $comments
        );
    }

    /**
     * Bug: a reload of the complete page reopens an order that the merchant canceled, or a payment that the buyer
     * never finishes takes the stock of a canceled order.
     *
     * @dataProvider paymentsThatRestoreNothing
     */
    public function testACanceledOrderStaysCanceled(string $status, ?string $storedStatus): void
    {
        $this->stockManagement->expects($this->never())->method('backItemQty');
        $this->orderRepository->expects($this->never())->method('save');

        $comments = $this->processPaymentForCancelledOrder(true, false, true, null, $status, $storedStatus);

        $this->assertSame(Order::STATE_CANCELED, $this->canceledOrder->getState());
        $this->assertSame([2.0, 1.0], $this->canceledQuantities());
        $this->assertSame([], $comments);
    }

    /**
     * @return array
     */
    public static function paymentsThatRestoreNothing(): array
    {
        return [
            'authorized before the cancel' => [Status::AUTHORIZED, Status::AUTHORIZED],
            'authorized, then voided: MONEI repeats the first callback' => [Status::AUTHORIZED, Status::CANCELED],
            'pending: no money is held' => [Status::PENDING, null],
        ];
    }

    /**
     * @return float[]
     */
    private function canceledQuantities(): array
    {
        return array_map(fn ($item) => (float) $item->getQtyCanceled(), $this->canceledOrder->getAllItems());
    }

    /**
     * Bug: an order that earlier module versions cancelled with the state only never released its stock; taking it
     * back on restore deducts it twice.
     */
    public function testARestoredOrderWithoutCancelledItemsTakesNoStock(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $this->stockManagement->expects($this->never())->method('backItemQty');
        $this->invoiceService->expects($this->once())->method('processInvoice');

        $this->processPaymentForCancelledOrder(false);
    }

    /**
     * Bug: without MSI, with "Set Items' Status to be In Stock When Order is Cancelled" off, the cancel returned no
     * stock; a restore that deducts anyway counts the stock twice.
     */
    public function testARestoredOrderTakesNoLegacyStockThatTheCancelDidNotReturn(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(false);
        $this->stockManagement->expects($this->never())->method('backItemQty');
        $this->invoiceService->expects($this->once())->method('processInvoice');

        $this->processPaymentForCancelledOrder();
    }

    /**
     * Bug: without MSI, the restore deducts the configurable parent item too. The cancel returned stock for the child
     * product only, so the parent product loses stock it never got back.
     */
    public function testARestoredOrderDeductsOnlyTheChildOfAConfigurableItem(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $deducted = [];
        $this->stockManagement->method('backItemQty')->willReturnCallback(
            function ($productId, $qty, $scopeId) use (&$deducted) {
                $deducted[] = [$productId, $qty, $scopeId];
                return true;
            }
        );
        $this->stockState->method('getStockQty')->willReturnMap([[12, 1, 3.0], [11, 1, 3.0]]);

        $this->processPaymentForCancelledOrder(true, true);

        $this->assertSame([[12, -2.0, 1], [11, -1.0, 1]], $deducted);
    }

    /**
     * Bug: an inventory error (an MSI class that changed, a stock row lock) ends the callback with an error: the paid
     * order stays cancelled on every retry. The order is restored and invoiced, and the merchant is told to correct
     * the stock.
     *
     * @dataProvider inventoryFailures
     */
    public function testAnInventoryErrorStillRestoresThePaidOrder(bool $isMsiEnabled): void
    {
        $this->moduleManager->method('isEnabled')->willReturn($isMsiEnabled);
        $this->inventoryObjectManager->method('get')->willThrowException(new \Error('Class not found'));
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $this->stockManagement->method('backItemQty')->willThrowException(new \RuntimeException('Lock wait timeout'));
        $this->invoiceService->expects($this->once())->method('processInvoice');

        $comments = $this->processPaymentForCancelledOrder();

        $this->assertContains(
            'The stock of the restored items could not be taken back. Correct the stock by hand.',
            $comments
        );
    }

    public static function inventoryFailures(): array
    {
        return ['MSI, before the invoice' => [true], 'legacy, after the save' => [false]];
    }

    /**
     * Bug: the invoice save commits the restored order, then the order save fails. A retry sees a paid order and
     * does not restore it, so the stock that the cancel released is never taken back and the shop sells it again.
     */
    public function testAFailedOrderSaveAfterTheInvoiceStillTakesTheStock(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $deducted = [];
        $this->stockManagement->method('backItemQty')->willReturnCallback(
            function ($productId, $qty, $scopeId) use (&$deducted) {
                $deducted[] = [$productId, $qty, $scopeId];
                return true;
            }
        );
        $this->stockState->method('getStockQty')->willReturn(3.0);
        $this->invoiceService->method('processInvoice')->willReturn($this->createMock(Invoice::class));
        $this->orderRepository->method('save')->willThrowException(new \RuntimeException('Deadlock found'));

        $this->processPaymentForCancelledOrder(true, false, false);

        $this->assertSame([[10, -2.0, 1], [11, -1.0, 1]], $deducted);
    }

    /**
     * Bug: with no invoice, the order save is what commits the restore. When it fails, the order stays cancelled
     * and the retry restores it again; stock taken before the save is taken a second time.
     */
    public function testAFailedOrderSaveWithNoInvoiceTakesNoStock(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $this->stockManagement->expects($this->never())->method('backItemQty');
        $this->orderRepository->method('save')->willThrowException(new \RuntimeException('Deadlock found'));

        $this->processPaymentForCancelledOrder(true, false, false);
    }

    /**
     * Bug: invoice registration runs SetOrderStatusAfterInvoice, which saves the restored order; then the invoice
     * save fails. A retry sees a processing order and does not restore it, so the stock is never taken back.
     */
    public function testAFailedInvoiceSaveAfterTheRestoreIsSavedStillTakesTheStock(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $deducted = [];
        $this->stockManagement->method('backItemQty')->willReturnCallback(
            function ($productId, $qty, $scopeId) use (&$deducted) {
                $deducted[] = [$productId, $qty, $scopeId];
                return true;
            }
        );
        $this->stockState->method('getStockQty')->willReturn(3.0);

        $this->processPaymentForCancelledOrder(true, false, false, Order::STATE_PROCESSING);

        $this->assertSame([[10, -2.0, 1], [11, -1.0, 1]], $deducted);
    }

    /**
     * Bug: an invoice that fails before any save leaves the order cancelled, and the retry restores it again; stock
     * taken on the failure is taken a second time.
     */
    public function testAFailedInvoiceBeforeTheRestoreIsSavedTakesNoStock(): void
    {
        $this->moduleManager->method('isEnabled')->willReturn(false);
        $this->stockConfiguration->method('getCanBackInStock')->willReturn(true);
        $this->stockManagement->expects($this->never())->method('backItemQty');

        $this->processPaymentForCancelledOrder(true, false, false, Order::STATE_CANCELED);
    }

    /**
     * Process a SUCCEEDED payment of 30.00 EUR for order 000000001 (entity 42, website 1), cancelled with its two
     * items: 2 x SKU-1 (product 10) and 1 x SKU-2 (product 11). Unless cancelled by Magento, the order has only the
     * canceled state: no item has a cancelled quantity. With a configurable item, SKU-1 is a configurable parent
     * item whose child item is product 12.
     *
     * @param bool $isCancelledByMagento
     * @param bool $hasConfigurable
     * @param bool $succeeds
     * @param string|null $savedStateOnInvoiceFailure When set, the invoice fails and a reload reads this order state
     * @param string $status The MONEI status of the payment
     * @param string|null $storedStatus The stored status, when the order had the authorization of this payment before
     * @return string[] The comments added to the order
     */
    private function processPaymentForCancelledOrder(
        bool $isCancelledByMagento = true,
        bool $hasConfigurable = false,
        bool $succeeds = true,
        ?string $savedStateOnInvoiceFailure = null,
        string $status = Status::SUCCEEDED,
        ?string $storedStatus = null
    ): array {
        $state = Order::STATE_CANCELED;
        $comments = [];
        $items = [];
        $lines = $hasConfigurable
            ? [[5, 10, 'SKU-1', 2.0, 7], [7, 12, 'SKU-1', 2.0, null], [6, 11, 'SKU-2', 1.0, null]]
            : [[5, 10, 'SKU-1', 2.0, null], [6, 11, 'SKU-2', 1.0, null]];
        $byId = [];
        foreach ($lines as [$itemId, $productId, $sku, $qty, $childId]) {
            // The closures below hold a reference: without this, all items share one quantity.
            unset($canceled);
            $canceled = $isCancelledByMagento ? $qty : 0.0;
            $item = $this->createMock(\Magento\Sales\Model\Order\Item::class);
            $item->method('getId')->willReturn($itemId);
            $item->method('getProductId')->willReturn($productId);
            $item->method('getSku')->willReturn($sku);
            $item->method('getQtyOrdered')->willReturn($qty);
            $item->method('getQtyShipped')->willReturn(0.0);
            $item->method('getQtyInvoiced')->willReturn(0.0);
            $item->method('getChildrenItems')->willReturnCallback(
                function () use (&$byId, $childId) {
                    return $childId === null ? [] : [$byId[$childId]];
                }
            );
            $item->method('getQtyCanceled')->willReturnCallback(function () use (&$canceled) {
                return $canceled;
            });
            $item->method('setQtyCanceled')->willReturnCallback(function ($value) use (&$canceled, $item) {
                $canceled = $value;
                return $item;
            });
            $items[] = $item;
            $byId[$itemId] = $item;
        }
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getWebsiteId')->willReturn(1);
        $order = $this->createMock(Order::class);
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('getId')->willReturn(42);
        $order->method('getEntityId')->willReturn(42);
        $order->method('getIncrementId')->willReturn('000000001');
        $order->method('getStoreId')->willReturn(1);
        $order->method('getStore')->willReturn($store);
        $order->method('getBaseGrandTotal')->willReturn(30.00);
        $order->method('getBaseCurrencyCode')->willReturn('EUR');
        $order->method('getAllItems')->willReturn($items);
        $orderPayment = $this->createMock(OrderPaymentInterface::class);
        $orderPayment->method('getAdditionalInformation')->willReturn(
            $storedStatus === null ? [] : [
                PaymentInfoInterface::PAYMENT_ID => 'pay_1',
                PaymentInfoInterface::PAYMENT_STATUS => $storedStatus,
                PaymentInfoInterface::PAYMENT_IS_AUTHORIZED => true,
            ]
        );
        $order->method('getPayment')->willReturn($orderPayment);
        $this->canceledOrder = $order;
        $order->method('getState')->willReturnCallback(function () use (&$state) {
            return $state;
        });
        $order->method('setState')->willReturnCallback(function ($newState) use (&$state, $order) {
            $state = $newState;
            return $order;
        });
        $order->method('addCommentToStatusHistory')->willReturnCallback(function ($comment) use (&$comments) {
            $comments[] = (string) $comment;
            return null;
        });
        $this->orderFactory->method('create')->willReturn($order);
        if ($savedStateOnInvoiceFailure !== null) {
            // Only a load from the database after the failure reads the saved state.
            $hasFailed = false;
            $this->invoiceService->method('processInvoice')->willReturnCallback(function () use (&$hasFailed) {
                $hasFailed = true;
                throw new LocalizedException(__('MONEI Payment Error: Deadlock found'));
            });
            $order->method('load')->willReturnCallback(
                function () use (&$hasFailed, &$state, $savedStateOnInvoiceFailure, $order) {
                    if ($hasFailed) {
                        $state = $savedStateOnInvoiceFailure;
                    }
                    return $order;
                }
            );
        }
        $this->lockManager->method('lockOrder')->willReturn(true);
        $this->paymentDtoFactory->method('createFromArray')->willReturn(PaymentDTO::fromArray(new StatusCodeHandler(), [
            'id' => 'pay_1',
            'status' => $status,
            'amount' => 3000,
            'currency' => 'EUR',
            'orderId' => '000000001',
        ]));

        $result = $this->paymentProcessor->process('000000001', 'pay_1', ['id' => 'pay_1']);

        $this->assertSame($succeeds, $result->isSuccessful());

        return $comments;
    }

    /**
     * Test handle authorized payment with email configuration enabled
     */
    public function testHandleAuthorizedPaymentWithEmailConfig(): void
    {
        $orderId = '000000001';
        $paymentId = 'pay_123456';
        $amount = 100.0;

        // Create order mock
        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getId')->willReturn(1);
        $orderMock->method('getEntityId')->willReturn(1);
        $orderMock->method('getIncrementId')->willReturn($orderId);
        $orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $orderMock->method('getStoreId')->willReturn(1);
        $orderMock->method('getEmailSent')->willReturn(false);

        // Order should be set to processing state
        $orderMock
            ->expects($this->once())
            ->method('setState')
            ->with(Order::STATE_PROCESSING);
        $orderMock
            ->expects($this->once())
            ->method('setStatus')
            ->with('pre_authorized');  // Or whatever status is used

        // Email flags
        $orderMock
            ->expects($this->once())
            ->method('setCanSendNewEmailFlag')
            ->with(true);

        // Load order
        $this
            ->orderFactory
            ->method('create')
            ->willReturn($orderMock);

        $orderMock
            ->method('loadByIncrementId')
            ->with($orderId)
            ->willReturnSelf();

        // Create payment DTO
        $paymentDtoMock = $this->createMock(PaymentDTO::class);
        $paymentDtoMock->method('getId')->willReturn($paymentId);
        $paymentDtoMock->method('getStatus')->willReturn(Status::AUTHORIZED);
        $paymentDtoMock->method('getAmount')->willReturn($amount);
        $paymentDtoMock->method('isAuthorized')->willReturn(true);
        $paymentDtoMock->method('isSucceeded')->willReturn(false);

        // Setup payment DTO factory
        $this
            ->paymentDtoFactory
            ->method('createFromArray')
            ->willReturn($paymentDtoMock);

        // Mock order payment
        $paymentMock = $this->createMock(\Magento\Sales\Model\Order\Payment::class);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        // Setup locking
        $this
            ->lockManager
            ->method('isOrderLocked')
            ->with($orderId)
            ->willReturn(false);

        $this
            ->lockManager
            ->method('lockOrder')
            ->with($orderId)
            ->willReturn(true);

        $this
            ->lockManager
            ->method('unlockOrder')
            ->with($orderId)
            ->willReturn(true);

        // Email should be sent
        $this
            ->moduleConfig
            ->method('shouldSendOrderEmail')
            ->willReturn(true);

        $this
            ->moduleConfig
            ->method('getPreAuthorizedStatus')
            ->willReturn('pre_authorized');

        // Order email sender should be called
        $this
            ->orderSender
            ->expects($this->once())
            ->method('send')
            ->with($orderMock);

        // Process the payment
        $result = $this->paymentProcessor->process($orderId, $paymentId, [
            'id' => $paymentId,
            'status' => Status::AUTHORIZED,
            'amount' => $amount * 100
        ]);

        // Verify result
        $this->assertTrue($result->isSuccessful());
        $this->assertEquals(Status::AUTHORIZED, $result->getStatus());
    }

    /**
     * Test handle authorized payment with email configuration disabled
     */
    public function testHandleAuthorizedPaymentWithEmailDisabled(): void
    {
        $orderId = '000000001';
        $paymentId = 'pay_123456';
        $amount = 100.0;

        // Create order mock
        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getId')->willReturn(1);
        $orderMock->method('getEntityId')->willReturn(1);
        $orderMock->method('getIncrementId')->willReturn($orderId);
        $orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $orderMock->method('getStoreId')->willReturn(1);
        $orderMock->method('getEmailSent')->willReturn(false);

        // Order should be set to processing state
        $orderMock
            ->expects($this->once())
            ->method('setState')
            ->with(Order::STATE_PROCESSING);
        $orderMock
            ->expects($this->once())
            ->method('setStatus')
            ->with('pre_authorized');  // Or whatever status is used

        // Email flags
        $orderMock
            ->expects($this->once())
            ->method('setCanSendNewEmailFlag')
            ->with(true);

        // Load order
        $this
            ->orderFactory
            ->method('create')
            ->willReturn($orderMock);

        $orderMock
            ->method('loadByIncrementId')
            ->with($orderId)
            ->willReturnSelf();

        // Create payment DTO
        $paymentDtoMock = $this->createMock(PaymentDTO::class);
        $paymentDtoMock->method('getId')->willReturn($paymentId);
        $paymentDtoMock->method('getStatus')->willReturn(Status::AUTHORIZED);
        $paymentDtoMock->method('getAmount')->willReturn($amount);
        $paymentDtoMock->method('isAuthorized')->willReturn(true);
        $paymentDtoMock->method('isSucceeded')->willReturn(false);

        // Setup payment DTO factory
        $this
            ->paymentDtoFactory
            ->method('createFromArray')
            ->willReturn($paymentDtoMock);

        // Mock order payment
        $paymentMock = $this->createMock(\Magento\Sales\Model\Order\Payment::class);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        // Setup locking
        $this
            ->lockManager
            ->method('isOrderLocked')
            ->with($orderId)
            ->willReturn(false);

        $this
            ->lockManager
            ->method('lockOrder')
            ->with($orderId)
            ->willReturn(true);

        $this
            ->lockManager
            ->method('unlockOrder')
            ->with($orderId)
            ->willReturn(true);

        // Email should not be sent
        $this
            ->moduleConfig
            ->method('shouldSendOrderEmail')
            ->willReturn(false);

        $this
            ->moduleConfig
            ->method('getPreAuthorizedStatus')
            ->willReturn('pre_authorized');

        // Order email sender should not be called
        $this
            ->orderSender
            ->expects($this->never())
            ->method('send');

        // Process the payment
        $result = $this->paymentProcessor->process($orderId, $paymentId, [
            'id' => $paymentId,
            'status' => Status::AUTHORIZED,
            'amount' => $amount * 100
        ]);

        // Verify result
        $this->assertTrue($result->isSuccessful());
        $this->assertEquals(Status::AUTHORIZED, $result->getStatus());
    }

    /**
     * Test process failed payment
     */
    public function testProcessFailedPayment(): void
    {
        $orderId = '000000001';
        $paymentId = 'pay_123456';
        $amount = 100.0;

        // Create order mock in new state
        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getId')->willReturn(1);
        $orderMock->method('getEntityId')->willReturn(1);
        $orderMock->method('getIncrementId')->willReturn($orderId);
        $orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $orderMock->method('getStoreId')->willReturn(1);

        $orderMock->expects($this->once())->method('cancel');

        // Handle the __() method used in the code
        $expectedComment = new \Magento\Framework\Phrase('Payment was canceled by the customer or the payment processor');

        // Comment should be added for cancellation reason
        $orderMock
            ->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with($expectedComment);

        // Load order
        $this
            ->orderFactory
            ->method('create')
            ->willReturn($orderMock);

        $orderMock
            ->method('loadByIncrementId')
            ->with($orderId)
            ->willReturnSelf();

        // Setup locking
        $this
            ->lockManager
            ->method('isOrderLocked')
            ->with($orderId)
            ->willReturn(false);

        $this
            ->lockManager
            ->method('lockOrder')
            ->with($orderId)
            ->willReturn(true);

        $this
            ->lockManager
            ->method('unlockOrder')
            ->with($orderId)
            ->willReturn(true);

        // Create payment DTO with canceled status
        $paymentDtoMock = $this->createMock(PaymentDTO::class);
        $paymentDtoMock->method('getId')->willReturn($paymentId);
        $paymentDtoMock->method('getStatus')->willReturn(Status::CANCELED);
        $paymentDtoMock->method('getAmount')->willReturn($amount);
        $paymentDtoMock->method('isSucceeded')->willReturn(false);
        $paymentDtoMock->method('isFailed')->willReturn(false);
        $paymentDtoMock->method('isCanceled')->willReturn(true);
        $paymentDtoMock->method('isExpired')->willReturn(false);

        // Expect payment information to be updated
        $paymentMock = $this->createMock(\Magento\Sales\Model\Order\Payment::class);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        // Setup payment DTO factory
        $this
            ->paymentDtoFactory
            ->method('createFromArray')
            ->willReturn($paymentDtoMock);

        // Process the payment
        $result = $this->paymentProcessor->process($orderId, $paymentId, [
            'id' => $paymentId,
            'status' => Status::CANCELED,
            'amount' => $amount * 100
        ]);

        // Verify result
        $this->assertTrue($result->isSuccessful());
        $this->assertEquals(Status::CANCELED, $result->getStatus());
    }

    /**
     * Test process payment with order not found
     */
    public function testProcessPaymentWithOrderNotFound(): void
    {
        $orderId = '000000999';  // Non-existent order
        $paymentId = 'pay_123456';
        $paymentData = [
            'id' => $paymentId,
            'status' => Status::SUCCEEDED,
            'amount' => 10000
        ];

        // Setup order factory to return an order that "doesn't exist"
        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getId')->willReturn(null);  // null ID indicates order not found
        $orderMock->method('loadByIncrementId')->with($orderId)->willReturnSelf();

        $this
            ->orderFactory
            ->method('create')
            ->willReturn($orderMock);

        // Process the payment
        $result = $this->paymentProcessor->process($orderId, $paymentId, $paymentData);

        // Verify result
        $this->assertFalse($result->isSuccessful());
        $this->assertEquals('UNKNOWN', $result->getStatus());
        $this->assertEquals('Order not found', $result->getMessage());
    }

    /**
     * Test process payment with invalid payment data
     */
    public function testProcessPaymentWithInvalidPaymentData(): void
    {
        $orderId = '000000001';
        $paymentId = 'pay_123456';
        $paymentData = [];  // Empty data will cause exception

        // Create a valid order mock
        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getId')->willReturn(1);
        $orderMock->method('getEntityId')->willReturn(1);
        $orderMock->method('getIncrementId')->willReturn($orderId);
        $orderMock->method('loadByIncrementId')->willReturnSelf();

        $this
            ->orderFactory
            ->method('create')
            ->willReturn($orderMock);

        // Setup DTO factory to throw an exception for invalid data
        $this
            ->paymentDtoFactory
            ->method('createFromArray')
            ->with($paymentData)
            ->willThrowException(new \InvalidArgumentException('Invalid payment data'));

        // Process the payment
        $result = $this->paymentProcessor->process($orderId, $paymentId, $paymentData);

        // Verify result
        $this->assertFalse($result->isSuccessful());
        $this->assertEquals('UNKNOWN', $result->getStatus());
        $this->assertStringContainsString('Invalid payment data', $result->getMessage());
    }

    /**
     * Test process payment with pending status
     */
    public function testProcessPaymentWithCustomStatus(): void
    {
        $orderId = '000000001';
        $paymentId = 'pay_123456';
        $amount = 100.0;

        // Create order mock
        $orderMock = $this->createMock(Order::class);
        $orderMock->method('getId')->willReturn(1);
        $orderMock->method('getEntityId')->willReturn(1);
        $orderMock->method('getIncrementId')->willReturn($orderId);
        $orderMock->method('getState')->willReturn(Order::STATE_NEW);
        $orderMock->method('getStoreId')->willReturn(1);
        $orderMock->method('getEmailSent')->willReturn(false);

        // Order should be set to processing state with pre-authorized status
        $orderMock
            ->expects($this->once())
            ->method('setState')
            ->with(Order::STATE_PROCESSING);
        $orderMock
            ->expects($this->once())
            ->method('setStatus')
            ->with('pre_authorized');  // Or whatever status is used

        // Email flags
        $orderMock
            ->expects($this->once())
            ->method('setCanSendNewEmailFlag')
            ->with(true);

        // Load order
        $this
            ->orderFactory
            ->method('create')
            ->willReturn($orderMock);

        $orderMock
            ->method('loadByIncrementId')
            ->with($orderId)
            ->willReturnSelf();

        // Setup locking
        $this
            ->lockManager
            ->method('isOrderLocked')
            ->with($orderId)
            ->willReturn(false);

        $this
            ->lockManager
            ->method('lockOrder')
            ->with($orderId)
            ->willReturn(true);

        $this
            ->lockManager
            ->method('unlockOrder')
            ->with($orderId)
            ->willReturn(true);

        // Create payment DTO with pending status
        $paymentDtoMock = $this->createMock(PaymentDTO::class);
        $paymentDtoMock->method('getId')->willReturn($paymentId);
        $paymentDtoMock->method('getStatus')->willReturn(Status::PENDING);
        $paymentDtoMock->method('getAmount')->willReturn($amount);
        $paymentDtoMock->method('isSucceeded')->willReturn(false);
        $paymentDtoMock->method('isAuthorized')->willReturn(false);
        $paymentDtoMock->method('isFailed')->willReturn(false);
        $paymentDtoMock->method('isPending')->willReturn(true);

        // Setup payment information
        $paymentMock = $this->createMock(\Magento\Sales\Model\Order\Payment::class);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        // Email should not be sent
        $this
            ->moduleConfig
            ->method('shouldSendOrderEmail')
            ->willReturn(false);

        $this
            ->moduleConfig
            ->method('getPreAuthorizedStatus')
            ->willReturn('pre_authorized');

        // Setup payment DTO factory
        $this
            ->paymentDtoFactory
            ->method('createFromArray')
            ->willReturn($paymentDtoMock);

        // Process the payment
        $result = $this->paymentProcessor->process($orderId, $paymentId, [
            'id' => $paymentId,
            'status' => Status::PENDING,
            'amount' => $amount * 100
        ]);

        // Verify result - the processor returns success for pending payments
        $this->assertTrue($result->isSuccessful());
        $this->assertEquals(Status::PENDING, $result->getStatus());
    }

    /**
     * Stock of a restored order, over the inventory edges the test configures
     */
    private function restoredOrderStock(): RestoredOrderStock
    {
        return new RestoredOrderStock(
            $this->moduleManager,
            $this->inventoryObjectManager,
            $this->storeManager,
            $this->stockManagement,
            $this->stockConfiguration,
            $this->stockState
        );
    }
}
