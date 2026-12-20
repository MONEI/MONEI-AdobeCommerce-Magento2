<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockManagementInterface;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Transaction;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Url;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Address as OrderAddress;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Service\InvoiceService as MagentoInvoiceService;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monei\Api\PaymentsApi;
use Monei\ApiException;
use Monei\Model\Payment;
use Monei\Model\PaymentNextAction;
use Monei\MoneiClient;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\PaymentProcessingResultInterface;
use Monei\MoneiPayment\Api\PaymentProcessorInterface;
use Monei\MoneiPayment\Api\Service\Customer\CustomerServiceInterface;
use Monei\MoneiPayment\Api\Service\GetPaymentInterface;
use Monei\MoneiPayment\Model\Config\MoneiBizumPaymentModuleConfig;
use Monei\MoneiPayment\Model\Config\MoneiCardPaymentModuleConfig;
use Monei\MoneiPayment\Model\Data\PaymentDTOFactory;
use Monei\MoneiPayment\Model\PaymentProcessor;
use Monei\MoneiPayment\Model\Service\PaymentAmountMatcher;
use Monei\MoneiPayment\Model\Service\StatusCodeHandler;
use Monei\MoneiPayment\Service\Agent\AgentAttempts;
use Monei\MoneiPayment\Service\Agent\AgentCatalog;
use Monei\MoneiPayment\Service\Agent\AgentHandler;
use Monei\MoneiPayment\Service\Agent\AgentOrder;
use Monei\MoneiPayment\Service\Api\ApiExceptionHandler;
use Monei\MoneiPayment\Service\Api\CreatePayment;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\InvoiceService;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Service\Order\CreateVaultPayment;
use Monei\MoneiPayment\Service\Order\RestoredOrderStock;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * A real AgentOrder, with the real AgentAttempts, AgentCatalog and CreatePayment, over fake edges: the attempt table
 * (MemoryAttemptAdapter), the order table (FakeOrder), Magento's quote submit, the locks, the clock, the gateway
 * config and the MONEI SDK's PaymentsApi. Store view 1 is in test mode with EUR.
 *
 * The payment callback runs the real PaymentProcessor, InvoiceService and RestoredOrderStock over the same tables,
 * with Magento's invoice, email and stock services faked.
 */
trait OrderFakes
{
    /**
     * @var MemoryAttemptAdapter
     */
    protected MemoryAttemptAdapter $attemptTable;

    /**
     * @var stdClass The order table: `orders` by entity ID
     */
    protected stdClass $orderTable;

    /**
     * @var FakeLocks
     */
    protected FakeLocks $locks;

    /**
     * @var array<string, string> The `active` flag of each gateway: card, bizum
     */
    protected array $gateways = ['card' => '1', 'bizum' => '1'];

    /**
     * @var array The create requests MONEI got, in wire shape
     */
    protected array $creates = [];

    /**
     * @var array<int, Payment|Throwable> What the next creates answer; by default a PENDING payment af6029f8… of the
     *     requested amount
     */
    protected array $createOutcomes = [];

    /**
     * @var callable|null Runs inside a create, as what happens while MONEI answers
     */
    protected $onCreate = null;

    /**
     * @var array<string, Payment|Throwable> What a fetch of each payment ID answers
     */
    protected array $fetched = [];

    /**
     * @var int Orders placed by submit()
     */
    protected int $submits = 0;

    /**
     * @var string|null 'before': submit() throws before it places the order; 'after': it throws after
     */
    protected ?string $submitFailure = null;

    /**
     * @var float|null The base grand total of the placed order, when it differs from the cart's
     */
    protected ?float $placedTotal = null;

    /**
     * @var callable|null Runs inside submit(), as what happens while Magento places the order
     */
    protected $onSubmit = null;

    /**
     * @var bool The store view has no MONEI key
     */
    protected bool $hasNoKey = false;

    /**
     * @var string The current mode of the store view: a fetch with the other mode's key finds no payment of this one
     */
    protected string $shopMode = 'test';

    /**
     * @var array[] The carts saved before submit: [is_active]
     */
    protected array $savedCarts = [];

    /**
     * @var string[] Increment IDs of the orders whose new-order email was sent
     */
    protected array $orderEmails = [];

    /**
     * Start with empty tables, free locks and both gateways on
     *
     * @return void
     */
    protected function setUpOrderFakes(): void
    {
        $this->attemptTable = new MemoryAttemptAdapter();
        $this->orderTable = (object) ['orders' => []];
        $this->locks = new FakeLocks();
    }

    /**
     * The real AgentCatalog over the faked Magento edges
     *
     * @return AgentCatalog
     */
    abstract private function catalog(): AgentCatalog;

    /**
     * A clock frozen at the test's now
     *
     * @return DateTime
     */
    abstract private function clock(): DateTime;

    /**
     * Get the production order work over the fake edges
     *
     * @return AgentHandler
     */
    protected function handler(): AgentHandler
    {
        return new AgentHandler($this->catalog(), $this->agentOrder());
    }

    /**
     * Get a real AgentOrder over the fake edges
     *
     * @return AgentOrder
     */
    protected function agentOrder(): AgentOrder
    {
        $logger = $this->createMock(Logger::class);
        $apiClient = $this->apiClient();
        $url = $this->createMock(Url::class);
        $url->method('getUrl')->willReturnCallback(fn ($route) => 'https://shop.example/' . $route . '/');
        $currentStore = $this->createMock(StoreInterface::class);
        $currentStore->method('getId')->willReturn(1);
        $currentStoreManager = $this->createMock(StoreManagerInterface::class);
        $currentStoreManager->method('getStore')->willReturn($currentStore);
        $createPayment = new CreatePayment(
            $logger,
            $this->createMock(ApiExceptionHandler::class),
            $apiClient,
            $this->createMock(MoneiPaymentModuleConfigInterface::class),
            $url,
            $this->createMock(CustomerServiceInterface::class),
            $currentStoreManager
        );
        $quoteRepository = $this->createMock(CartRepositoryInterface::class);
        $quoteRepository->method('save')->willReturnCallback(function (Quote $cart) {
            $this->savedCarts[] = ['is_active' => $cart->getIsActive()];
        });
        $cartManagement = $this->createMock(QuoteManagement::class);
        $cartManagement->method('submit')->willReturnCallback(fn (Quote $cart) => $this->submit($cart));
        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->method('create')->willReturnCallback(fn () => new FakeOrder($this->orderTable));
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('save')->willReturnArgument(0);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(fn ($path) => [
            'payment/monei_card/active' => $this->gateways['card'],
            'payment/monei_bizum/active' => $this->gateways['bizum'],
        ][$path] ?? null);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->attemptTable);
        $resource->method('getTableName')->willReturnArgument(0);

        return new AgentOrder(
            new AgentAttempts($resource),
            $this->catalog(),
            $createPayment,
            $apiClient,
            $quoteRepository,
            $cartManagement,
            $orderFactory,
            $orderRepository,
            $this->locks,
            $this->locks,
            $this->clock(),
            $this->storeManager(),
            new MoneiCardPaymentModuleConfig($config),
            new MoneiBizumPaymentModuleConfig($config),
            $logger
        );
    }

    /**
     * Send a verified MONEI payment callback for an order, as Callback.php hands it to the payment processor
     *
     * @param string $orderRef
     * @param array $payment The callback body's fields that differ from a SUCCEEDED of 30.25 EUR in test mode for
     *     attempt 1 of ucs_contract_test
     * @param string $source PaymentProcessorInterface::SOURCE_CALLBACK, or SOURCE_FETCH for the return page
     * @return PaymentProcessingResultInterface
     */
    protected function sendCallback(
        string $orderRef,
        array $payment = [],
        string $source = PaymentProcessorInterface::SOURCE_CALLBACK
    ): PaymentProcessingResultInterface {
        $body = $payment + [
            'id' => 'af6029f80f5fc73a8ad2753eea0b1be0',
            'orderId' => $orderRef,
            'amount' => 3025,
            'currency' => 'EUR',
            'status' => 'SUCCEEDED',
            'livemode' => false,
            'metadata' => ['agentCheckoutId' => 'ucs_contract_test', 'attempt' => 1, 'magento_store_id' => '1'],
        ];

        return $this->paymentProcessor()->process(
            $orderRef,
            $body['id'],
            $body,
            (int) $this->orderByRef($orderRef)->getEntityId(),
            $source
        );
    }

    /**
     * Get the real PaymentProcessor over the order table, the locks and the real AgentOrder
     *
     * @return PaymentProcessor
     */
    protected function paymentProcessor(): PaymentProcessor
    {
        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->method('create')->willReturnCallback(fn () => new FakeOrder($this->orderTable));
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('save')->willReturnArgument(0);
        $moduleConfig = $this->createMock(MoneiPaymentModuleConfigInterface::class);
        $moduleConfig->method('getConfirmedStatus')->willReturn('processing');
        $moduleConfig->method('getPreAuthorizedStatus')->willReturn('pending_payment');
        $moduleConfig->method('shouldSendOrderEmail')->willReturn(true);
        $orderSender = $this->createMock(OrderSender::class);
        $orderSender->method('send')->willReturnCallback(function ($order) {
            $this->orderEmails[] = (string) $order->getIncrementId();
            $order->setEmailSent(true);

            return true;
        });
        // Magento's invoice of the whole order, captured: it pays the order.
        $magentoInvoices = $this->createMock(MagentoInvoiceService::class);
        $magentoInvoices->method('prepareInvoice')->willReturnCallback(function (FakeOrder $order) {
            $invoice = $this->createMock(Invoice::class);
            $invoice->method('getTotalQty')->willReturn(1.0);
            $invoice->method('register')->willReturnCallback(function () use ($order, $invoice) {
                $order->invoice();

                return $invoice;
            });

            return $invoice;
        });
        $transactionFactory = $this->createMock(TransactionFactory::class);
        $transactionFactory->method('create')->willReturn($this->createMock(Transaction::class));
        $logger = $this->createMock(Logger::class);
        $invoiceService = new InvoiceService(
            $magentoInvoices,
            $this->createMock(InvoiceRepositoryInterface::class),
            $transactionFactory,
            $this->createMock(InvoiceSender::class),
            $this->locks,
            $logger,
            $moduleConfig
        );
        // No MSI, and the shop does not put cancelled items back in stock: the restore takes no stock.
        $moduleManager = $this->createMock(ModuleManager::class);
        $moduleManager->method('isEnabled')->willReturn(false);
        $restoredStock = new RestoredOrderStock(
            $moduleManager,
            $this->createMock(ObjectManagerInterface::class),
            $this->storeManager(),
            $this->createMock(StockManagementInterface::class),
            $this->createMock(StockConfigurationInterface::class),
            $this->createMock(StockStateInterface::class)
        );

        return new PaymentProcessor(
            $orderRepository,
            $invoiceService,
            $this->locks,
            $logger,
            $this->apiClient(\Monei\MoneiPayment\Model\Api\MoneiApiClient::class),
            $moduleConfig,
            $orderSender,
            $this->createMock(SearchCriteriaBuilder::class),
            $this->createMock(GetPaymentInterface::class),
            $orderFactory,
            $this->createMock(CreateVaultPayment::class),
            new PaymentDTOFactory(new StatusCodeHandler()),
            new PaymentAmountMatcher(),
            $restoredStock,
            $this->agentOrder()
        );
    }

    /**
     * Get the attempt table over the same fake adapter, as the callback and the cron see it
     *
     * @return AgentAttempts
     */
    protected function attempts(): AgentAttempts
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->attemptTable);
        $resource->method('getTableName')->willReturnArgument(0);

        return new AgentAttempts($resource);
    }

    /**
     * Get a MONEI payment
     *
     * @param string $id
     * @param string $status
     * @param string|null $nextAction The next action type, for example CONFIRM
     * @return Payment
     */
    protected function payment(
        string $id = 'af6029f80f5fc73a8ad2753eea0b1be0',
        string $status = 'PENDING',
        ?string $nextAction = null
    ): Payment {
        $payment = new Payment([
            'id' => $id,
            'amount' => 3025,
            'currency' => 'EUR',
            'status' => $status,
            'livemode' => false,
        ]);
        if ($nextAction !== null) {
            $payment->setNextAction(new PaymentNextAction(['type' => $nextAction]));
        }

        return $payment;
    }

    /**
     * Store an order, shipped to Madrid, in the order table
     *
     * @param array $data
     * @return FakeOrder
     */
    protected function storeOrder(array $data): FakeOrder
    {
        $order = new FakeOrder($this->orderTable);
        $order->setData($data + [
            'entity_id' => count($this->orderTable->orders) + 501,
            'store_id' => 1,
            'state' => 'new',
            'status' => 'pending',
            'base_grand_total' => 30.25,
            'base_currency_code' => 'EUR',
        ]);
        foreach (['billing', 'shipping'] as $type) {
            /** @var OrderAddress $address */
            $address = (new ReflectionClass(OrderAddress::class))->newInstanceWithoutConstructor();
            $address->setData([
                'firstname' => 'Ana',
                'lastname' => 'Guest',
                'street' => 'Calle Mayor 1',
                'city' => 'Madrid',
                'postcode' => '28013',
                'country_id' => 'ES',
            ]);
            $order->{$type} = $address;
        }
        $this->orderTable->orders[(int) $order->getEntityId()] = $order;

        return $order;
    }

    /**
     * Store an earlier attempt row of ucs_contract_test and its order
     *
     * @param int $attempt
     * @param string $state
     * @param array $result
     * @param int $age Seconds since `started_at`
     * @param array|null $order The order's data; null for an attempt with no order
     * @return FakeOrder|null
     */
    protected function storeAttempt(
        int $attempt,
        string $state,
        array $result,
        int $age = 0,
        ?array $order = []
    ): ?FakeOrder {
        $orderRef = (string) (1233 + $attempt);
        $placed = $order === null ? null : $this->storeOrder($order + ['increment_id' => $orderRef]);
        $this->attemptTable->rows['ucs_contract_test' . "\0" . $attempt] = [
            'checkout_id' => 'ucs_contract_test',
            'attempt' => (string) $attempt,
            'order_entity_id' => $placed === null ? null : (string) $placed->getEntityId(),
            'increment_id' => $orderRef,
            'store_id' => '1',
            'mode' => 'test',
            'amount' => '3025',
            'currency' => 'EUR',
            'lines_fingerprint' => str_repeat('a', 64),
            'state' => $state,
            'started_at' => (string) ($this->now - $age),
            'result' => $result === [] ? null : json_encode($result),
        ];
        // The next order the shop places gets the next increment ID.
        $this->cart->sequence->next = max($this->cart->sequence->next, 1234 + $attempt);

        return $placed;
    }

    /**
     * Get a stored attempt row, decoded
     *
     * @param int $attempt
     * @return array|null
     */
    protected function attemptRow(int $attempt): ?array
    {
        return $this->attempts()->find('ucs_contract_test', $attempt);
    }

    /**
     * Get a stored order by increment ID
     *
     * @param string $incrementId
     * @return FakeOrder|null
     */
    protected function orderByRef(string $incrementId): ?FakeOrder
    {
        foreach ($this->orderTable->orders as $order) {
            if ($order->getIncrementId() === $incrementId) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Get a MONEI API client whose SDK is the fake PaymentsApi
     *
     * @param string $class The client class the caller takes
     * @return MoneiApiClient
     */
    private function apiClient(string $class = MoneiApiClient::class): MoneiApiClient
    {
        $client = function (string $mode): MoneiClient {
            $payments = $this->createMock(PaymentsApi::class);
            $payments->method('create')->willReturnCallback(function ($request) {
                $this->creates[] = json_decode(
                    (string) json_encode(\Monei\ObjectSerializer::sanitizeForSerialization($request)),
                    true
                );
                if ($this->onCreate !== null) {
                    ($this->onCreate)();
                }
                // MONEI answers the amount it was asked for.
                $outcome = array_shift($this->createOutcomes) ?? $this->payment()->setAmount($request->getAmount());
                if ($outcome instanceof Throwable) {
                    throw $outcome;
                }

                return $outcome;
            });
            $payments->method('get')->willReturnCallback(function ($id) use ($mode) {
                $outcome = $this->fetched[$id] ?? null;
                if ($outcome instanceof Payment && $outcome->getLivemode() !== ($mode === 'live')) {
                    $outcome = null;
                }
                $outcome ??= new ApiException('[404] Payment not found', 404);
                if ($outcome instanceof Throwable) {
                    throw $outcome;
                }

                return $outcome;
            });
            $client = $this->createMock(MoneiClient::class);
            $client->payments = $payments;

            return $client;
        };
        $apiClient = $this->createMock($class);
        $apiClient->method('getMoneiSdk')->willReturnCallback(function () use ($client) {
            if ($this->hasNoKey) {
                throw new LocalizedException(__('MONEI API key is not configured.'));
            }

            return $client($this->shopMode);
        });
        $apiClient->method('getMoneiSdkForMode')->willReturnCallback(fn ($storeId, string $mode) => $client($mode));
        $apiClient->method('convertResponseToArray')->willReturn([]);

        return $apiClient;
    }

    /**
     * Place the order of a saved cart, as QuoteManagement::submit() does
     *
     * @param Quote $cart
     * @return FakeOrder
     */
    private function submit(Quote $cart): FakeOrder
    {
        $this->submits++;
        if ($this->onSubmit !== null) {
            ($this->onSubmit)();
        }
        if ($this->submitFailure === 'before') {
            throw new LocalizedException(__('Not all of your products are available in the requested quantity.'));
        }
        $order = $this->storeOrder([
            'increment_id' => (string) $cart->getReservedOrderId(),
            'base_grand_total' => $this->placedTotal ?? (float) $cart->getBaseGrandTotal(),
            'base_currency_code' => $this->baseCurrency,
            'is_virtual' => $cart->isVirtual(),
            'customer_email' => $cart->getCustomerEmail(),
            'customer_is_guest' => $cart->getCustomerIsGuest(),
            'customer_group_id' => $cart->getCustomerGroupId(),
            'checkout_method' => $cart->getCheckoutMethod(),
        ]);
        $order->payment->setMethod($cart->getPayment()->getMethod());
        // As ToOrderPayment does.
        $order->payment->setAdditionalInformation($cart->getPayment()->getAdditionalInformation());
        foreach (['billing' => $cart->getBillingAddress(), 'shipping' => $cart->getShippingAddress()] as $type => $from) {
            /** @var OrderAddress $address */
            $address = (new ReflectionClass(OrderAddress::class))->newInstanceWithoutConstructor();
            $address->setData(array_intersect_key($from->getData(), array_flip([
                'firstname', 'lastname', 'street', 'city', 'postcode', 'country_id', 'region', 'telephone',
            ])));
            $order->{$type} = $address;
        }
        foreach ($cart->getAllVisibleItems() as $item) {
            $order->addLine((int) $item->getProductId(), (float) $item->getQty());
        }
        if (!$cart->isVirtual()) {
            $order->setShippingMethod($cart->getShippingAddress()->getShippingMethod());
            $order->setShippingDescription($cart->getShippingAddress()->getShippingDescription());
        }
        if ($this->submitFailure === 'after') {
            throw new RuntimeException('An observer of sales_model_service_quote_submit_success failed.');
        }

        return $order;
    }
}
