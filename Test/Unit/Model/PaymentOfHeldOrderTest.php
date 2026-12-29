<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Model;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockManagementInterface;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DB\Transaction;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Event\Observer;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Order\Config;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment as OrderPayment;
use Magento\Sales\Model\ResourceModel\Order\Handler\State;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection as InvoiceCollection;
use Magento\Sales\Model\Service\InvoiceService as MagentoInvoiceService;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\LockManagerInterface;
use Monei\MoneiPayment\Api\Service\GetPaymentInterface;
use Monei\MoneiPayment\Model\Api\MoneiApiClient;
use Monei\MoneiPayment\Model\Data\PaymentDTOFactory;
use Monei\MoneiPayment\Model\PaymentProcessor;
use Monei\MoneiPayment\Model\Payment\Status;
use Monei\MoneiPayment\Model\Service\PaymentAmountMatcher;
use Monei\MoneiPayment\Model\Service\StatusCodeHandler;
use Monei\MoneiPayment\Observer\SetOrderStatusAfterInvoice;
use Monei\MoneiPayment\Service\InvoiceService;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Service\Order\CreateVaultPayment;
use Monei\MoneiPayment\Service\Order\RestoredOrderStock;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\NoAgentOrders;
use PHPUnit\Framework\TestCase;

/**
 * Payments of an order that the merchant put on hold, with Magento's own hold, invoice and save rules.
 */
class PaymentOfHeldOrderTest extends TestCase
{
    use NoAgentOrders;

    private Order $order;

    private PaymentProcessor $processor;

    private SetOrderStatusAfterInvoice $observer;

    /** @var array<string, mixed> The payment's additional information */
    private array $information = [];

    /** @var string[] The state of the order at each save */
    private array $savedStates = [];

    private int $invoices = 0;

    private bool $isShipped = false;

    private bool $hasOpenInvoice = false;

    private bool $doesInvoiceSaveFail = false;

    private bool $isCaptureRefused = false;

    protected function setUp(): void
    {
        $this->order = $this->createOrder();
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('save')->willReturnCallback(function (Order $order): Order {
            $this->save($order);
            return $order;
        });
        $config = $this->createMock(MoneiPaymentModuleConfigInterface::class);
        $config->method('getConfirmedStatus')->willReturn('monei_succeded');
        $config->method('getPreAuthorizedStatus')->willReturn('monei_authorized');
        $this->observer = new SetOrderStatusAfterInvoice($orderRepository, $config);
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lockOrder')->willReturn(true);
        $lockManager->method('executeWithPaymentLock')
            ->willReturnCallback(static fn ($order, $payment, callable $callback) => $callback());
        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->method('create')->willReturn($this->order);

        $this->processor = new PaymentProcessor(
            $orderRepository,
            $this->createInvoiceService($lockManager, $config),
            $lockManager,
            $this->createMock(Logger::class),
            $this->createMock(MoneiApiClient::class),
            $config,
            $this->createMock(OrderSender::class),
            $this->createMock(SearchCriteriaBuilder::class),
            $this->createMock(GetPaymentInterface::class),
            $orderFactory,
            $this->createMock(CreateVaultPayment::class),
            new PaymentDTOFactory(new StatusCodeHandler()),
            new PaymentAmountMatcher(),
            new RestoredOrderStock(
                $this->createMock(ModuleManager::class),
                $this->createMock(ObjectManagerInterface::class),
                $this->createMock(StoreManagerInterface::class),
                $this->createMock(StockManagementInterface::class),
                $this->createMock(StockConfigurationInterface::class),
                $this->createMock(StockStateInterface::class)
            ),
            $this->agentOrderWithNoRows()
        );
    }

    /**
     * Bug: the buyer opened the return page again, or MONEI repeated a callback, and the order that the merchant had
     * stopped went back to processing.
     *
     * @dataProvider repeatedStatuses
     */
    public function testARepeatedPaymentStatusDoesNotReleaseTheHold(string $status): void
    {
        $this->pay($status);
        $this->order->setStatus('packing');
        $this->order->hold();
        $this->savedStates = [];

        $this->pay($status);

        $this->assertNotContains(Order::STATE_PROCESSING, $this->savedStates);
        $this->assertSame(Order::STATE_HOLDED, $this->order->getState());
        $this->order->unhold();
        $this->assertSame([Order::STATE_PROCESSING, 'packing'], $this->getStateAndStatus());
    }

    public static function repeatedStatuses(): array
    {
        return [
            'paid' => [Status::SUCCEEDED],
            'authorized' => [Status::AUTHORIZED],
            'pending' => [Status::PENDING],
        ];
    }

    /**
     * Bug: a payment of an order on hold released the order, and a paid order got no invoice. The hold must be in each
     * save: a save in between releases the order when a later step fails.
     *
     * @dataProvider paymentsOfAHeldOrder
     * @param string[] $before
     * @param string[] $after
     */
    public function testAPaymentOfAnOrderOnHoldKeepsTheHold(
        array $before,
        array $after,
        int $invoices,
        string $releasedStatus
    ): void {
        array_map([$this, 'pay'], $before);
        $this->order->hold();
        $this->savedStates = [];

        array_map([$this, 'pay'], $after);

        $this->assertSame([Order::STATE_HOLDED], array_values(array_unique($this->savedStates)));
        $this->assertSame([Order::STATE_HOLDED, 'holded'], $this->getStateAndStatus());
        $this->assertSame($invoices, $this->invoices);
        $this->order->unhold();
        $this->assertSame([Order::STATE_PROCESSING, $releasedStatus], $this->getStateAndStatus());
    }

    public static function paymentsOfAHeldOrder(): array
    {
        return [
            'paid, and a repeat' => [[], [Status::SUCCEEDED, Status::SUCCEEDED], 1, 'monei_succeded'],
            'authorized' => [[], [Status::AUTHORIZED], 0, 'monei_authorized'],
            'pending, then paid' => [[], [Status::PENDING, Status::SUCCEEDED], 1, 'monei_succeded'],
            'pending before the hold, then paid' => [[Status::PENDING], [Status::SUCCEEDED], 1, 'monei_succeded'],
            'authorized before the hold, then paid' => [[Status::AUTHORIZED], [Status::SUCCEEDED], 1, 'monei_succeded'],
        ];
    }

    /**
     * Bug risk: the merchant captures the open invoice of an order on hold, and MONEI reports this capture before
     * Magento saves it. A second save of the order at that moment can undo the capture's totals.
     */
    public function testTheCaptureOfAnOpenInvoiceOnHoldIsLeftToMagento(): void
    {
        $this->pay(Status::AUTHORIZED);
        $this->hasOpenInvoice = true;
        $this->order->hold();
        $this->savedStates = [];

        $this->pay(Status::SUCCEEDED);

        $this->assertSame([[], 0], [$this->savedStates, $this->invoices]);
    }

    /**
     * Bug risk: a second payment that the buyer made for a shipped order is dropped as a repeat of the first one.
     */
    public function testASecondPaymentOfAShippedOrderIsRecorded(): void
    {
        $this->pay(Status::SUCCEEDED);
        $this->isShipped = true;
        $this->order->setState(Order::STATE_COMPLETE);

        $this->pay(Status::SUCCEEDED, true, 'pay_2');

        $this->assertSame('pay_2', $this->order->getData('monei_payment_id'));
    }

    /**
     * Bug risk: Magento sets the order to processing during the invoice, before the invoice save can fail.
     */
    public function testAFailedInvoiceSaveKeepsTheHoldAndARetryInvoices(): void
    {
        $this->order->hold();
        $this->doesInvoiceSaveFail = true;
        $this->pay(Status::SUCCEEDED, false);

        $this->assertNotContains(Order::STATE_PROCESSING, $this->savedStates);
        $this->assertSame(Order::STATE_HOLDED, $this->order->getState());

        $this->doesInvoiceSaveFail = false;
        $this->pay(Status::SUCCEEDED);
        $this->assertSame([Order::STATE_HOLDED, 1], [$this->order->getState(), $this->invoices]);
    }

    /**
     * Bug risk: InvoiceService makes no invoice for a payment that is captured already. The processor then saves the
     * order that Magento's capture set to processing.
     */
    public function testARefusedCaptureKeepsTheHold(): void
    {
        $this->order->hold();
        $this->isCaptureRefused = true;

        $this->pay(Status::SUCCEEDED);

        $this->assertSame([Order::STATE_HOLDED], array_values(array_unique($this->savedStates)));
        $this->assertTrue($this->order->canUnhold());
    }

    /**
     * Bug risk: an order that was released without unhold() keeps its old hold data. It is not on hold.
     */
    public function testAnOrderWithOldHoldDataIsNotOnHold(): void
    {
        $this->order->setHoldBeforeState(Order::STATE_PROCESSING);

        $this->pay(Status::SUCCEEDED);

        $this->assertSame([Order::STATE_PROCESSING, 'monei_succeded'], $this->getStateAndStatus());
        $this->assertSame(1, $this->invoices);
    }

    /**
     * Bug: a repeated payment status replaced the merchant's own status of a shipped order with Magento's default.
     *
     * @dataProvider repeatedStatuses
     */
    public function testARepeatedPaymentStatusKeepsTheStatusOfAShippedOrder(string $status): void
    {
        $this->pay($status);
        $this->isShipped = true;
        $this->order->setState(Order::STATE_COMPLETE)->setStatus('delivered');

        $this->pay($status);

        $this->assertSame([Order::STATE_COMPLETE, 'delivered'], $this->getStateAndStatus());
    }

    private function pay(string $status, bool $isSuccessful = true, string $paymentId = 'pay_1'): void
    {
        $result = $this->processor->process('000000001', $paymentId, [
            'id' => $paymentId,
            'status' => $status,
            'amount' => 1000,
            'currency' => 'EUR',
            'orderId' => '000000001',
        ]);
        $this->assertSame($isSuccessful, $result->isSuccessful(), $status);
    }

    /**
     * @return array{string, string}
     */
    private function getStateAndStatus(): array
    {
        return [$this->order->getState(), $this->order->getStatus()];
    }

    private function save(Order $order): void
    {
        (new State())->check($order);
        $this->savedStates[] = $order->getState();
    }

    private function createInvoiceService(
        LockManagerInterface $lockManager,
        MoneiPaymentModuleConfigInterface $config
    ): InvoiceService {
        $magentoService = $this->createMock(MagentoInvoiceService::class);
        $magentoService->method('prepareInvoice')->willReturnCallback(function (Order $order): Invoice {
            $invoice = $this->getMockBuilder(Invoice::class)->disableOriginalConstructor()
                ->onlyMethods(['register', 'getTotalQty', 'getIncrementId'])->addMethods(['getIsPaid'])->getMock();
            $invoice->method('getTotalQty')->willReturn(1.0);
            $invoice->method('getIsPaid')->willReturn(true);
            // As Magento: CaptureCommand sets processing, then the register event runs the module's observer.
            $invoice->method('register')->willReturnCallback(function () use ($order, $invoice): Invoice {
                $order->setState(Order::STATE_PROCESSING)->setStatus('processing');
                if ($this->isCaptureRefused) {
                    throw new \RuntimeException('The payment has already been captured');
                }
                $this->observer->execute(new Observer(['order' => $order, 'invoice' => $invoice]));
                return $invoice;
            });
            return $invoice;
        });
        $transaction = $this->createMock(Transaction::class);
        $transaction->method('save')->willReturnCallback(function () use ($transaction): Transaction {
            if ($this->doesInvoiceSaveFail) {
                throw new \RuntimeException('Deadlock');
            }
            $this->invoices++;
            $this->save($this->order);
            return $transaction;
        });
        $transactionFactory = $this->createMock(TransactionFactory::class);
        $transactionFactory->method('create')->willReturn($transaction);

        return new InvoiceService(
            $magentoService,
            $this->createMock(InvoiceRepositoryInterface::class),
            $transactionFactory,
            $this->createMock(InvoiceSender::class),
            $lockManager,
            $this->createMock(Logger::class),
            $config
        );
    }

    /**
     * An order of 10.00 EUR with Magento's own state rules; only what reads the database is replaced
     */
    private function createOrder(): Order
    {
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods([
            'load', 'loadByIncrementId', 'getPayment', 'getAllItems', 'getConfig', 'getStatusHistories',
            'getInvoiceCollection', 'canCreditmemo',
        ])->getMock();
        $order->method('load')->willReturnSelf();
        $order->method('loadByIncrementId')->willReturnSelf();
        $order->method('canCreditmemo')->willReturn(true);
        $payment = $this->createMock(OrderPayment::class);
        $payment->method('setAdditionalInformation')->willReturnCallback(
            function (string $key, $value) use ($payment): OrderPayment {
                $this->information[$key] = $value;
                return $payment;
            }
        );
        $payment->method('getAdditionalInformation')->willReturnCallback(fn (): array => $this->information);
        $order->method('getPayment')->willReturn($payment);
        $item = $this->createMock(Item::class);
        $item->method('getQtyOrdered')->willReturn(1.0);
        $item->method('getQtyRefunded')->willReturn(0.0);
        $item->method('getQtyToInvoice')->willReturnCallback(fn (): float => $this->invoices === 0 ? 1.0 : 0.0);
        $item->method('getQtyToShip')->willReturnCallback(fn (): float => $this->isShipped ? 0.0 : 1.0);
        $order->method('getAllItems')->willReturn([$item]);
        $config = $this->createMock(Config::class);
        $config->method('getStateDefaultStatus')->willReturnArgument(0);
        $order->method('getConfig')->willReturn($config);
        $invoices = $this->createMock(InvoiceCollection::class);
        $invoices->method('getItems')->willReturn([]);
        $invoices->method('count')->willReturnCallback(fn (): int => $this->hasOpenInvoice ? 1 : 0);
        $order->method('getInvoiceCollection')->willReturn($invoices);
        $order->setIdFieldName('entity_id');
        $order->addData([
            'entity_id' => 1,
            'increment_id' => '000000001',
            'monei_payment_id' => 'pay_1',
            'store_id' => 1,
            'state' => Order::STATE_NEW,
            'status' => 'pending',
            'base_grand_total' => 10.0,
            'base_currency_code' => 'EUR',
            'email_sent' => 1,
        ]);

        return $order;
    }
}
