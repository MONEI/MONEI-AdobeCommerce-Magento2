<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service;

use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Service\InvoiceService as MagentoInvoiceService;
use Magento\Sales\Model\Order;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\LockManagerInterface;

/**
 * Service for invoice operations
 */
class InvoiceService
{
    /**
     * @var MagentoInvoiceService
     */
    private MagentoInvoiceService $magentoInvoiceService;

    /**
     * @var InvoiceRepositoryInterface
     */
    private InvoiceRepositoryInterface $invoiceRepository;

    /**
     * @var TransactionFactory
     */
    private TransactionFactory $transactionFactory;

    /**
     * @var InvoiceSender
     */
    private InvoiceSender $invoiceSender;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @var ModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moduleConfig;

    /**
     * @param MagentoInvoiceService $magentoInvoiceService
     * @param InvoiceRepositoryInterface $invoiceRepository
     * @param TransactionFactory $transactionFactory
     * @param InvoiceSender $invoiceSender
     * @param LockManagerInterface $lockManager
     * @param Logger $logger
     * @param ModuleConfigInterface $moduleConfig
     */
    public function __construct(
        MagentoInvoiceService $magentoInvoiceService,
        InvoiceRepositoryInterface $invoiceRepository,
        TransactionFactory $transactionFactory,
        InvoiceSender $invoiceSender,
        LockManagerInterface $lockManager,
        Logger $logger,
        MoneiPaymentModuleConfigInterface $moduleConfig
    ) {
        $this->magentoInvoiceService = $magentoInvoiceService;
        $this->invoiceRepository = $invoiceRepository;
        $this->transactionFactory = $transactionFactory;
        $this->invoiceSender = $invoiceSender;
        $this->lockManager = $lockManager;
        $this->logger = $logger;
        $this->moduleConfig = $moduleConfig;
    }

    /**
     * Process invoice creation with protection against duplicate operations
     *
     * @param Order $order
     * @param string|null $transactionId
     * @param bool $save
     * @return Invoice|null
     * @throws LocalizedException
     */
    public function processInvoice(
        Order $order,
        ?string $transactionId = null,
        bool $save = true
    ): ?Invoice {
        // Use a lock to prevent concurrent invoice operations
        return $this->lockManager->executeWithPaymentLock(
            $order->getIncrementId(),
            $order->getPayment()->getLastTransId() ?? $transactionId ?? 'order-payment',
            function () use ($order, $transactionId, $save) {
                $holdStatus = $order->canUnhold() ? $order->getStatus() : null;
                if ($holdStatus !== null) {
                    // Magento refuses to invoice an order on hold, but the buyer has paid it. The flag is in memory
                    // only: canInvoice() passes, and SetOrderStatusAfterInvoice does not save the order as processing.
                    $order->setActionFlag(Order::ACTION_FLAG_UNHOLD, false);
                }
                try {
                    // If order already has an invoice, don't create a new one
                    if (!$order->canInvoice()) {
                        $reason = $this->getCannotInvoiceReason($order);
                        $this->logger->info(
                            sprintf('[Invoice] Cannot create invoice: %s', $reason),
                            ['order_id' => $order->getIncrementId(), 'state' => $order->getState()]
                        );

                        return null;
                    }

                    // Create a new invoice
                    $invoice = $this->magentoInvoiceService->prepareInvoice($order);

                    if (!$invoice->getTotalQty()) {
                        $this->logger->warning(
                            sprintf('[Invoice] Cannot create invoice with zero items'),
                            ['order_id' => $order->getIncrementId()]
                        );

                        return null;
                    }

                    // Set transaction ID
                    if ($transactionId) {
                        $invoice->setTransactionId($transactionId);
                        $order->getPayment()->setLastTransId($transactionId);
                    }

                    // Register and capture the invoice
                    $invoice->setRequestedCaptureCase(Invoice::CAPTURE_ONLINE);
                    $invoice->register();
                    // Before the save: Magento's capture set the order to processing.
                    $this->restoreHold($order, $holdStatus);

                    if ($save) {
                        $this->saveInvoice($invoice, $order);
                    }

                    $this->logger->info(
                        sprintf('[Invoice] Created invoice #%s for order #%s', $invoice->getIncrementId(), $order->getIncrementId())
                    );

                    return $invoice;
                } catch (\Exception $e) {
                    // Handle already captured payments gracefully
                    if ($this->isAlreadyCapturedError($e)) {
                        $this->logger->info(
                            'Payment was already captured, no need to create an invoice',
                            ['order_id' => $order->getIncrementId()]
                        );

                        return null;
                    }

                    // Log the error with full details
                    $this->logger->error(
                        sprintf('[Invoice] Error during invoice processing: %s', $e->getMessage()),
                        ['order_id' => $order->getIncrementId(), 'exception' => $e]
                    );

                    // Pass the error message through
                    throw new LocalizedException(
                        __('MONEI Payment Error: %1', $e->getMessage())
                    );
                } finally {
                    $this->restoreHold($order, $holdStatus);
                }
            }
        );
    }

    /**
     * Put the order back on hold after Magento's invoice registration
     *
     * @param Order $order
     * @param string|null $holdStatus The status of the order on hold, null when it was not on hold
     * @return void
     */
    private function restoreHold(Order $order, ?string $holdStatus): void
    {
        if ($holdStatus === null) {
            return;
        }
        $order->setState(Order::STATE_HOLDED);
        $order->setStatus($holdStatus);
        $order->setActionFlag(Order::ACTION_FLAG_UNHOLD, true);
    }

    /**
     * Save the invoice and related entities
     *
     * @param Invoice $invoice
     * @param Order $order
     * @return void
     */
    private function saveInvoice(Invoice $invoice, Order $order): void
    {
        $transaction = $this->transactionFactory->create();
        $transaction->addObject($invoice);
        $transaction->addObject($order);
        $transaction->save();

        // Send invoice email if needed
        try {
            // Check if invoice emails should be sent based on configuration
            if ($this->moduleConfig->shouldSendInvoiceEmail((int) $order->getStoreId())) {
                $this->logger->debug('[Invoice] Sending invoice email');
                $this->invoiceSender->send($invoice);
            }
        } catch (\Exception $e) {
            $this->logger->warning(
                'Error sending invoice email: ' . $e->getMessage(),
                ['order_id' => $order->getIncrementId()]
            );
        }
    }

    /**
     * Check if exception indicates payment was already captured
     *
     * @param \Exception $e
     * @return bool
     */
    private function isAlreadyCapturedError(\Exception $e): bool
    {
        $message = strtolower($e->getMessage());

        return (
            strpos($message, 'already been captured') !== false ||
            strpos($message, 'has already been paid') !== false ||
            strpos($message, 'already a paid invoice') !== false ||
            strpos($message, 'duplicated operation') !== false ||
            strpos($message, 'transaction has already been captured') !== false
        );
    }

    /**
     * Create pending invoice for authorized payment
     *
     * @param Order $order
     * @param string $paymentId
     * @param bool $save
     * @return Invoice|null
     * @throws LocalizedException
     */
    public function createPendingInvoice(
        Order $order,
        string $paymentId,
        bool $save = true
    ): ?Invoice {
        // Use a lock to prevent concurrent invoice operations
        return $this->lockManager->executeWithPaymentLock(
            $order->getIncrementId(),
            $paymentId,
            function () use ($order, $paymentId, $save) {
                // If order already has an invoice, don't create a new one
                if (!$order->canInvoice()) {
                    $this->logger->info(
                        sprintf('[Invoice] Order already has an invoice, skipping pending invoice creation'),
                        ['order_id' => $order->getIncrementId()]
                    );

                    return null;
                }

                // Create a new invoice
                $invoice = $this->magentoInvoiceService->prepareInvoice($order);

                // Link the payment ID to the invoice for later capture
                $invoice->setTransactionId($paymentId);
                $order->getPayment()->setLastTransId($paymentId);

                // Set to pending - don't capture yet
                $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE);
                $invoice->register();

                if ($save) {
                    $this->saveInvoice($invoice, $order);
                }

                $this->logger->info(
                    sprintf('[Invoice] Created pending invoice #%s for order #%s', $invoice->getIncrementId(), $order->getIncrementId())
                );

                return $invoice;
            }
        );
    }

    /**
     * Process partial invoice with protection against multiple partial captures
     *
     * @param Order $order
     * @param array $qtys
     * @param string|null $transactionId
     * @param bool $save
     * @return Invoice|null
     * @throws LocalizedException
     */
    public function processPartialInvoice(
        Order $order,
        array $qtys,
        ?string $transactionId = null,
        bool $save = true
    ): ?Invoice {
        return $this->lockManager->executeWithPaymentLock(
            $order->getIncrementId(),
            $order->getPayment()->getLastTransId() ?? $transactionId ?? 'order-payment',
            function () use ($order, $qtys, $transactionId, $save) {
                try {
                    // Check if there's already a partial invoice
                    if ($this->hasPartialCapture($order)) {
                        throw new LocalizedException(
                            __('MONEI only supports a single partial capture per payment. Please capture the full remaining amount.')
                        );
                    }

                    if (!$order->canInvoice()) {
                        $this->logger->info(
                            sprintf('[Invoice] Cannot create partial invoice - order already fully invoiced'),
                            ['order_id' => $order->getIncrementId()]
                        );

                        return null;
                    }

                    // Create a partial invoice
                    $invoice = $this->magentoInvoiceService->prepareInvoice($order, $qtys);

                    if (!$invoice->getTotalQty()) {
                        throw new LocalizedException(
                            __('Cannot create an invoice without items.')
                        );
                    }

                    if ($transactionId) {
                        $invoice->setTransactionId($transactionId);
                        $order->getPayment()->setLastTransId($transactionId);
                    }

                    $invoice->setRequestedCaptureCase(Invoice::CAPTURE_ONLINE);
                    $invoice->register();

                    if ($save) {
                        $this->saveInvoice($invoice, $order);
                    }

                    $this->logger->info(
                        sprintf('[Invoice] Created partial invoice #%s for order #%s', $invoice->getIncrementId(), $order->getIncrementId())
                    );

                    return $invoice;
                } catch (\Exception $e) {
                    $this->logger->error(
                        sprintf('[Invoice] Failed to create partial invoice for order #%s: %s', $order->getIncrementId(), $e->getMessage()),
                        ['order_id' => $order->getIncrementId(), 'exception' => $e]
                    );

                    throw $e;
                }
            }
        );
    }

    /**
     * Check if order already has partial captures
     *
     * @param Order $order
     * @return bool
     */
    private function hasPartialCapture(Order $order): bool
    {
        foreach ($order->getInvoiceCollection() as $invoice) {
            if ($invoice->getState() == Invoice::STATE_PAID &&
                    $invoice->getBaseGrandTotal() < $order->getBaseGrandTotal()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the reason why an order cannot be invoiced
     *
     * @param Order $order
     * @return string
     */
    private function getCannotInvoiceReason(Order $order): string
    {
        $state = $order->getState();

        if ($state === Order::STATE_CANCELED) {
            return 'Order is cancelled';
        }
        if ($state === Order::STATE_CLOSED) {
            return 'Order is closed';
        }
        if ($state === Order::STATE_COMPLETE) {
            return 'Order is complete';
        }

        // Check if all items already invoiced
        $items = $order->getAllItems();
        if ($items) {
            foreach ($items as $item) {
                if ($item->getQtyToInvoice() > 0) {
                    return 'Unknown reason';
                }
            }
        }

        return 'All items already invoiced';
    }
}
