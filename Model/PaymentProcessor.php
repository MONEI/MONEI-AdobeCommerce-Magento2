<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Model;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Data\OrderInterface as MoneiOrderInterface;
use Monei\MoneiPayment\Api\Data\PaymentErrorCodeInterface;
use Monei\MoneiPayment\Api\Data\PaymentInfoInterface;
use Monei\MoneiPayment\Api\Service\GetPaymentInterface;
use Monei\MoneiPayment\Api\LockManagerInterface;
use Monei\MoneiPayment\Api\PaymentProcessingResultInterface;
use Monei\MoneiPayment\Api\PaymentProcessorInterface;
use Monei\MoneiPayment\Model\Api\MoneiApiClient;
use Monei\MoneiPayment\Model\Data\PaymentDTO;
use Monei\MoneiPayment\Model\Data\PaymentDTOFactory;
use Monei\MoneiPayment\Model\Data\PaymentProcessingResult;
use Monei\MoneiPayment\Model\Payment\Status;
use Monei\MoneiPayment\Model\Service\PaymentAmountMatcher;
use Monei\MoneiPayment\Service\Order\CreateVaultPayment;
use Monei\MoneiPayment\Service\Order\RestoredOrderStock;
use Monei\MoneiPayment\Service\Agent\AgentOrder;
use Monei\MoneiPayment\Service\InvoiceService;
use Monei\MoneiPayment\Service\Logger;
use Exception;
use Throwable;

/**
 * Processes payments and updates order status
 */
class PaymentProcessor implements PaymentProcessorInterface
{
    /** The states in which a payment that the order already has changes nothing */
    private const ENDED_STATES = [Order::STATE_CANCELED, Order::STATE_COMPLETE, Order::STATE_CLOSED];

    /**
     * @var OrderRepositoryInterface
     */
    private OrderRepositoryInterface $orderRepository;

    /**
     * @var InvoiceService
     */
    private InvoiceService $invoiceService;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @var MoneiApiClient
     */
    private MoneiApiClient $moneiApiClient;

    /**
     * @var MoneiPaymentModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moduleConfig;

    /**
     * @var OrderSender
     */
    private OrderSender $orderSender;

    /**
     * @var SearchCriteriaBuilder
     */
    private SearchCriteriaBuilder $searchCriteriaBuilder;

    /**
     * @var GetPaymentInterface
     */
    private GetPaymentInterface $getPaymentInterface;

    /**
     * @var OrderFactory
     */
    private OrderFactory $orderFactory;

    /**
     * @var CreateVaultPayment
     */
    private CreateVaultPayment $createVaultPayment;

    /**
     * @var PaymentDTOFactory
     */
    private PaymentDTOFactory $paymentDtoFactory;

    /**
     * @var PaymentAmountMatcher
     */
    private PaymentAmountMatcher $paymentAmountMatcher;

    /**
     * @var RestoredOrderStock
     */
    private RestoredOrderStock $restoredOrderStock;

    /**
     * @var AgentOrder
     */
    private AgentOrder $agentOrder;

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param InvoiceService $invoiceService
     * @param LockManagerInterface $lockManager
     * @param Logger $logger
     * @param MoneiApiClient $moneiApiClient
     * @param MoneiPaymentModuleConfigInterface $moduleConfig
     * @param OrderSender $orderSender
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param GetPaymentInterface $getPaymentInterface
     * @param OrderFactory $orderFactory
     * @param CreateVaultPayment $createVaultPayment
     * @param PaymentDTOFactory $paymentDtoFactory
     * @param PaymentAmountMatcher $paymentAmountMatcher
     * @param RestoredOrderStock $restoredOrderStock
     * @param AgentOrder $agentOrder
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        InvoiceService $invoiceService,
        LockManagerInterface $lockManager,
        Logger $logger,
        MoneiApiClient $moneiApiClient,
        MoneiPaymentModuleConfigInterface $moduleConfig,
        OrderSender $orderSender,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        GetPaymentInterface $getPaymentInterface,
        OrderFactory $orderFactory,
        CreateVaultPayment $createVaultPayment,
        PaymentDTOFactory $paymentDtoFactory,
        PaymentAmountMatcher $paymentAmountMatcher,
        RestoredOrderStock $restoredOrderStock,
        AgentOrder $agentOrder
    ) {
        $this->orderRepository = $orderRepository;
        $this->invoiceService = $invoiceService;
        $this->lockManager = $lockManager;
        $this->logger = $logger;
        $this->moneiApiClient = $moneiApiClient;
        $this->moduleConfig = $moduleConfig;
        $this->orderSender = $orderSender;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->getPaymentInterface = $getPaymentInterface;
        $this->orderFactory = $orderFactory;
        $this->createVaultPayment = $createVaultPayment;
        $this->paymentDtoFactory = $paymentDtoFactory;
        $this->paymentAmountMatcher = $paymentAmountMatcher;
        $this->restoredOrderStock = $restoredOrderStock;
        $this->agentOrder = $agentOrder;
    }

    /**
     * @inheritdoc
     */
    public function process(
        string $orderId,
        string $paymentId,
        array $paymentData,
        ?int $orderEntityId = null,
        string $source = self::SOURCE_FETCH
    ): PaymentProcessingResultInterface {
        try {
            // Increment IDs repeat across stores: an order the caller resolved is never looked up again.
            $order = $orderEntityId !== null
                ? $this->getOrderByEntityId($orderEntityId, $orderId)
                : $this->getOrderByIncrementId($orderId);
            if (!$order) {
                return PaymentProcessingResult::createError(
                    'UNKNOWN',
                    $orderId,
                    $paymentId,
                    'Order not found',
                    PaymentErrorCodeInterface::ERROR_NOT_FOUND
                );
            }

            // Create PaymentDTO from payment data
            $payment = $this->paymentDtoFactory->createFromArray($paymentData);

            // Process the payment with locking
            $result = $this->processPayment($order, $payment, $source);

            if ($result) {
                return PaymentProcessingResult::createSuccess(
                    $payment->getStatus(),
                    $orderId,
                    $paymentId
                );
            } else {
                return PaymentProcessingResult::createError(
                    $payment->getStatus(),
                    $orderId,
                    $paymentId,
                    'Payment processing failed',
                    PaymentErrorCodeInterface::ERROR_PROCESSING_FAILED
                );
            }
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                '[Payment] Processing failed for order %s, payment %s: %s',
                $orderId,
                $paymentId,
                $e->getMessage()
            ), ['exception' => $e]);

            return PaymentProcessingResult::createError(
                'UNKNOWN',
                $orderId,
                $paymentId,
                $e->getMessage(),
                PaymentErrorCodeInterface::ERROR_EXCEPTION
            );
        }
    }

    /**
     * @inheritdoc
     */
    public function isProcessing(string $orderId, string $paymentId): bool
    {
        return $this->lockManager->isOrderLocked($orderId) || $this->lockManager->isPaymentLocked($orderId, $paymentId);
    }

    /**
     * @inheritdoc
     */
    public function waitForProcessing(string $orderId, string $paymentId, int $timeout = 15): bool
    {
        $startTime = time();
        while ($this->isProcessing($orderId, $paymentId)) {
            // Check if timeout has been reached
            if (time() - $startTime > $timeout) {
                $this->logger->warning(sprintf(
                    '[Payment] Timeout waiting for processing for order %s, payment %s',
                    $orderId,
                    $paymentId
                ));

                return false;
            }

            // Wait a bit before checking again
            usleep(200000);  // 200ms
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function getPayment(string $paymentId): array
    {
        try {
            $payment = $this->getPaymentInterface->execute($paymentId);
            return [
                'id' => $payment->getId(),
                'status' => $payment->getStatus(),
                'amount' => $payment->getAmount()
            ];
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                '[Payment] Error getting payment status for payment %s: %s',
                $paymentId,
                $e->getMessage()
            ), ['exception' => $e]);

            throw $e;
        }
    }

    /**
     * Process a payment with locking to prevent race conditions
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @param string $source self::SOURCE_CALLBACK or self::SOURCE_FETCH
     * @return bool
     */
    public function processPayment(
        OrderInterface $order,
        PaymentDTO $payment,
        string $source = self::SOURCE_FETCH
    ): bool {
        $orderId = $order->getEntityId();
        $incrementId = $order->getIncrementId();
        $paymentId = $payment->getId();

        try {
            // Acquire lock for the order
            $lockAcquired = $this->lockManager->lockOrder($incrementId);
            if (!$lockAcquired) {
                $this->logger->warning(sprintf(
                    '[Payment] Lock acquisition failed for order %s, payment %s',
                    $incrementId,
                    $paymentId
                ));

                return false;
            }

            try {
                $freshOrder = $this->reloadOrder($order);
                if (null === $freshOrder) {
                    $this->logger->error(sprintf(
                        '[Payment] Order %s not found when reloaded inside the lock, payment %s',
                        $incrementId,
                        $paymentId
                    ));

                    return false;
                }

                return $this->doProcessPayment($freshOrder, $payment, $incrementId, $source);
            } finally {
                // Always release the lock
                $this->lockManager->unlockOrder($incrementId);
            }
        } catch (LocalizedException $e) {
            $this->logger->error(sprintf(
                '[Payment] Processing failed for order %s, payment %s: %s',
                $incrementId,
                $paymentId,
                $e->getMessage()
            ));

            return false;
        }
    }

    /**
     * Read the order again after the lock is held
     *
     * The callback and the customer redirect process the same payment at the same time.
     * The caller loaded the order before it waited for the lock, so its copy predates the
     * other request's commit, and saving it would write the old invoiced and paid totals back.
     *
     * @param OrderInterface $order
     * @return OrderInterface|null Null when the order row is gone
     */
    private function reloadOrder(OrderInterface $order): ?OrderInterface
    {
        $fresh = $this->orderFactory->create();
        // OrderRepository::get() can return its cached instance; this read must reach the database.
        // @phpstan-ignore-next-line
        $fresh->load($order->getEntityId());

        return $fresh->getId() ? $fresh : null;
    }

    /**
     * Process a payment by ID
     *
     * @param OrderInterface $order
     * @param string $paymentId
     * @return bool
     */
    public function processPaymentById(
        OrderInterface $order,
        string $paymentId
    ): bool {
        try {
            // The order's store: API keys are per scope, and a cron has no store of its own.
            $payment = $this->paymentDtoFactory->createFromPaymentObject(
                $this->moneiApiClient->getMoneiSdk((int) $order->getStoreId())->payments->get($paymentId)
            );
            // The order is authorized already. This answer was fetched outside the order lock: a cancel callback
            // in between would see the order reopened by handleAuthorizedPayment().
            if ($payment->isAuthorized() || $payment->isPending()) {
                return true;
            }

            // Process the payment
            return $this->processPayment($order, $payment);
        } catch (LocalizedException $e) {
            $this->logger->error(sprintf(
                '[Payment] Processing failed for order %s, payment %s: %s',
                $order->getIncrementId(),
                $paymentId,
                $e->getMessage()
            ));

            return false;
        }
    }

    /**
     * Internal method to process a payment
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @param string $incrementId
     * @param string $source
     * @return bool
     */
    private function doProcessPayment(
        OrderInterface $order,
        PaymentDTO $payment,
        string $incrementId,
        string $source
    ): bool {
        $paymentId = $payment->getId();
        $this->logger->info(sprintf(
            '[Payment] Processing order %s, payment %s, status: %s',
            $incrementId,
            $paymentId,
            $payment->getStatus()
        ));

        /** @var Order $order */
        if (!$this->agentOrder->onPayment($order, $payment, $source)) {
            return true;
        }

        // Check if payment is successful
        if ($payment->isSucceeded()) {
            return $this->handleSuccessfulPayment($order, $payment);
        }

        // Check if payment is authorized
        if ($payment->isAuthorized()) {
            return $this->handleAuthorizedPayment($order, $payment);
        }

        // Check if payment is pending
        if ($payment->isPending()) {
            return $this->handlePendingPayment($order, $payment);
        }

        // Check if payment failed
        if ($payment->isFailed() || $payment->isCanceled() || $payment->isExpired()) {
            return $this->handleFailedPayment($order, $payment);
        }

        // Payment is in a pending or unknown state
        $this->logger->info(sprintf(
            '[Payment] Pending state for order %s, payment %s, status: %s',
            $incrementId,
            $paymentId,
            $payment->getStatus()
        ));

        return true;
    }

    /**
     * Handle a successful payment
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @return bool
     */
    private function handleSuccessfulPayment(OrderInterface $order, PaymentDTO $payment): bool
    {
        $incrementId = $order->getIncrementId();
        $paymentId = $payment->getId();

        try {
            // A PENDING payment also moves the order to processing (handlePendingPayment), but leaves it unpaid.
            $isUnpaid = $order->getState() === Order::STATE_HOLDED
                ? $this->isUnpaidOnHold($order)
                : $this->getStoredStatus($order) === Status::PENDING && $order->canInvoice();
            $isProcessed = $this->getStateWithoutHold($order) === Order::STATE_PROCESSING && !$isUnpaid;
            $hasEndedPaid = in_array($order->getState(), [Order::STATE_COMPLETE, Order::STATE_CLOSED], true)
                && $this->hasStoredFlag($order, $paymentId, PaymentInfoInterface::PAYMENT_IS_CAPTURED);
            if ($isProcessed || $hasEndedPaid) {
                $this->logger->info(sprintf(
                    '[Payment] Order already processed for order %s, payment %s',
                    $incrementId,
                    $paymentId
                ));

                return true;
            }

            if (!$this->verifyPaymentAmount($order, $payment)) {
                return true;
            }

            // Check if order was cancelled but payment succeeded - restore it
            $stockToTake = [];
            if ($order->getState() === Order::STATE_CANCELED) {
                $this->logger->warning(sprintf(
                    '[Payment] Race condition: Order %s cancelled but payment %s succeeded. Restoring order.',
                    $incrementId,
                    $paymentId
                ));

                $stockToTake = $this->restoreCancelledOrder($order, $payment);
            }

            // Update payment information first
            $this->updatePaymentInformation($order, $payment);

            $this->logger->info(sprintf(
                '[Payment] Payment information updated for order %s, payment %s',
                $incrementId,
                $paymentId
            ));

            // Before creating a new invoice, check for and mark existing history entries
            $this->markExistingCaptureHistoryAsNotified($order);

            // Generate invoice
            try {
                $invoice = $this->invoiceService->processInvoice($order, $paymentId);
            } catch (Exception $e) {
                // Invoice registration runs SetOrderStatusAfterInvoice, whose order save can commit the restore
                // before the invoice save fails. A retry then finds a processing order and restores nothing.
                $fresh = $stockToTake !== [] ? $this->reloadOrder($order) : null;
                if ($fresh !== null && $fresh->getState() !== Order::STATE_CANCELED) {
                    $this->takeRestoredStock($fresh, $stockToTake);
                }
                throw $e;
            }
            // The invoice save commits the restored order, so a retry does not restore it again: take the stock now.
            if ($invoice !== null) {
                $this->takeRestoredStock($order, $stockToTake);
                $stockToTake = [];
            }

            // Update order status
            $this->setProcessing($order, $this->moduleConfig->getConfirmedStatus((int) $order->getStoreId()));

            // Set the flag to allow sending the email now
            $order->setCanSendNewEmailFlag(true);

            // Send order email if it hasn't been sent yet
            if (!$order->getEmailSent()) {
                try {
                    if ($this->moduleConfig->shouldSendOrderEmail((int) $order->getStoreId())) {
                        $this->logger->debug('[Payment] Sending order email');
                        $this->orderSender->send($order);
                    }
                } catch (Exception $e) {
                    $this->logger->critical('[Payment] Email sending error: ' . $e->getMessage());
                }
            }

            // After saving the order, check for newly added history entries related to capture
            $this->orderRepository->save($order);
            $this->markExistingCaptureHistoryAsNotified($order);
            // With no invoice, only this save commits the restore: a retry after a failure restores it again.
            $this->takeRestoredStock($order, $stockToTake);

            $this->logger->info(sprintf(
                '[Payment] Payment successful for order %s, payment %s',
                $incrementId,
                $paymentId
            ));

            return true;
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                '[Payment] Error processing successful payment for order %s, payment %s: %s',
                $incrementId,
                $paymentId,
                $e->getMessage()
            ));

            return false;
        }
    }

    /**
     * Restore a cancelled order that has a payment
     * Follows Stripe's approach for handling race conditions
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @return array The stock the cancel released, for RestoredOrderStock::take()
     */
    private function restoreCancelledOrder(OrderInterface $order, PaymentDTO $payment): array
    {
        // Reset order state to allow processing
        $order->setState(Order::STATE_NEW);
        $order->setStatus('pending');

        // Reset cancelled quantities on all items (critical for invoicing)
        $hasCancelledItems = false;
        foreach ($order->getAllItems() as $item) {
            if ($item->getQtyCanceled() > 0) {
                $hasCancelledItems = true;
                $item->setQtyCanceled(0);
            }
            $item->setQtyToInvoice($item->getQtyOrdered() - $item->getQtyInvoiced());
        }

        // Document the restoration
        $order->addCommentToStatusHistory($payment->isSucceeded()
            ? __('Order restored: Payment confirmed as successful by MONEI callback after order was cancelled.')
            : __('Order restored: MONEI has a payment for it (%1) after the order was cancelled.', $payment->getStatus()));

        $this->logger->info(sprintf(
            '[Payment] Order %s restored from CANCELED to NEW',
            $order->getIncrementId()
        ));

        // Earlier module versions cancelled with the state only: Magento's cancel, and its stock release, never ran
        if (!$hasCancelledItems) {
            return [];
        }
        try {
            /** @var Order $order */
            return $this->restoredOrderStock->collect($order);
        } catch (Throwable $e) {
            $this->noteStockNotTaken($order, $e);

            return [];
        }
    }

    /**
     * Take back the stock of a restored order, and name the SKUs it oversells in an order comment
     *
     * @param OrderInterface $order
     * @param array $stockToTake The result of restoreCancelledOrder()
     * @return void
     */
    private function takeRestoredStock(OrderInterface $order, array $stockToTake): void
    {
        if ($stockToTake === []) {
            return;
        }
        try {
            /** @var Order $order */
            $oversold = $this->restoredOrderStock->take($order, $stockToTake);
        } catch (Throwable $e) {
            $this->noteStockNotTaken($order, $e);
            $this->orderRepository->save($order);

            return;
        }
        if ($oversold !== []) {
            $order->addCommentToStatusHistory(__(
                'The restored order oversells these products: %1. Their available quantity is now below zero.',
                implode(', ', $oversold)
            ));
            $this->orderRepository->save($order);
        }
    }

    /**
     * Log a failure to take back the stock of a restored order, and tell the merchant in an order comment
     *
     * The payment is taken, so the order is restored all the same.
     *
     * @param OrderInterface $order
     * @param Throwable $e
     * @return void
     */
    private function noteStockNotTaken(OrderInterface $order, Throwable $e): void
    {
        $this->logger->critical(sprintf(
            '[Payment] Stock of restored order %s not taken back: %s',
            $order->getIncrementId(),
            $e->getMessage()
        ));
        $order->addCommentToStatusHistory(__(
            'The stock of the restored items could not be taken back. Correct the stock by hand.'
        ));
    }

    /**
     * Mark existing "Captured amount" history entries as notified
     *
     * @param OrderInterface $order
     * @return void
     */
    private function markExistingCaptureHistoryAsNotified(OrderInterface $order): void
    {
        try {
            // Get all status history entries
            $historyEntries = $order->getStatusHistories();
            if (!$historyEntries) {
                return;
            }

            $updated = false;

            // Find and update invoice and capture related entries
            foreach ($historyEntries as $history) {
                if (!$history->getIsCustomerNotified() && $history->getComment()) {
                    $comment = (string) $history->getComment();
                    // Check for various capture-related texts
                    if (stripos($comment, 'Captured amount') !== false ||
                            stripos($comment, 'Invoice') !== false ||
                            stripos($comment, 'Capture') !== false) {
                        $history->setIsCustomerNotified(true);
                        $this->logger->debug(sprintf(
                            '[Payment] Order history entry marked as notified for order %s, Comment: %s',
                            $order->getIncrementId(),
                            $comment
                        ));
                        $updated = true;
                    }
                }
            }

            // Only save if we actually updated an entry
            if ($updated) {
                $this->orderRepository->save($order);
            }
        } catch (Exception $e) {
            $this->logger->error(
                sprintf(
                    '[Payment] Error marking history as notified: %s',
                    $e->getMessage()
                ),
                ['exception' => $e]
            );
        }
    }

    /**
     * Handle an authorized payment
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @return bool
     */
    private function handleAuthorizedPayment(OrderInterface $order, PaymentDTO $payment): bool
    {
        $incrementId = $order->getIncrementId();
        $paymentId = $payment->getId();

        try {
            // Check if order is already processed
            if ($this->getStateWithoutHold($order) === Order::STATE_PROCESSING) {
                // Else the capture's SUCCEEDED reads as a PENDING order's payment and invoices it a second time
                if ($this->getStoredStatus($order) === Status::PENDING) {
                    $this->updatePaymentInformation($order, $payment);
                    $this->orderRepository->save($order);
                }
                $this->logger->info(sprintf(
                    '[Payment] Order already processed for order %s, payment %s',
                    $incrementId,
                    $paymentId
                ));

                return true;
            }

            // A cancel after the authorization is the merchant's decision: a reload of the complete page or a repeated
            // callback must not reopen the order. A complete or closed order keeps its status too.
            if (in_array($order->getState(), self::ENDED_STATES, true)
                && $this->hasStoredFlag($order, $paymentId, PaymentInfoInterface::PAYMENT_IS_AUTHORIZED)) {
                $this->logger->info(sprintf(
                    '[Payment] Order %s stays %s, its payment %s was authorized before',
                    $incrementId,
                    $order->getState(),
                    $paymentId
                ));

                return true;
            }

            if (!$this->verifyPaymentAmount($order, $payment)) {
                return true;
            }

            // Without this, the items stay canceled and the order can never be invoiced.
            $stockToTake = $order->getState() === Order::STATE_CANCELED
                ? $this->restoreCancelledOrder($order, $payment)
                : [];

            // Update payment information
            $this->updatePaymentInformation($order, $payment);

            // Before updating order status, check for and mark existing history entries
            $this->markExistingCaptureHistoryAsNotified($order);

            // No longer creating pending invoice for authorized payment
            // The merchant will create the invoice manually, which will be automatically captured

            // Update order status
            $this->setProcessing($order, $this->moduleConfig->getPreAuthorizedStatus((int) $order->getStoreId()));

            // Set the flag to allow sending the email now
            $order->setCanSendNewEmailFlag(true);

            // Send order email if it hasn't been sent yet
            if (!$order->getEmailSent()) {
                try {
                    if ($this->moduleConfig->shouldSendOrderEmail((int) $order->getStoreId())) {
                        $this->logger->debug('[Payment] Sending order email for authorized payment');
                        $this->orderSender->send($order);
                    }
                } catch (Exception $e) {
                    $this->logger->critical('[Payment] Email sending error for authorized payment: ' . $e->getMessage());
                }
            }

            // After saving the order, check for newly added history entries
            $this->orderRepository->save($order);
            $this->takeRestoredStock($order, $stockToTake);
            $this->markExistingCaptureHistoryAsNotified($order);

            $this->logger->info(sprintf(
                '[Payment] Payment authorized for order %s, payment %s',
                $incrementId,
                $paymentId
            ));

            return true;
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                '[Payment] Error processing authorized payment for order %s, payment %s: %s',
                $incrementId,
                $paymentId,
                $e->getMessage()
            ));

            return false;
        }
    }

    /**
     * Handle a failed payment
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @return bool
     */
    private function handleFailedPayment(OrderInterface $order, PaymentDTO $payment): bool
    {
        $incrementId = $order->getIncrementId();
        $paymentId = $payment->getId();
        $errorCode = $payment->getStatusCode();
        $errorMessage = $payment->getStatusMessage();

        try {
            // Check if order is already canceled
            if ($order->getState() === Order::STATE_CANCELED) {
                $this->logger->info(sprintf(
                    '[Payment] Order already canceled for order %s, payment %s',
                    $incrementId,
                    $paymentId
                ));

                return true;
            }

            // A failed sibling payment for the same order id must not undo a settled one
            $storedPaymentId = $order->getData(MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID);
            if ($order->hasInvoices() || ($storedPaymentId && $storedPaymentId !== $paymentId)) {
                $this->logger->warning(sprintf(
                    '[Payment] Order %s not canceled: payment %s failed, but the order is invoiced or uses payment %s',
                    $incrementId,
                    $paymentId,
                    $storedPaymentId ?: 'n/a'
                ));

                return true;
            }

            // Build cancellation comment with error details if available
            $comment = __('Payment error');
            if ($errorCode && $errorMessage) {
                $comment = __('Payment error with code %1: %2', $errorCode, $errorMessage);
            } elseif ($payment->isCanceled()) {
                $comment = __('Payment was canceled by the customer or the payment processor');
            } elseif ($payment->isExpired()) {
                $comment = __('Payment expired');
            }

            // Cancel the order
            $state = $order->getState();
            $allowedStatesToCancel = [
                Order::STATE_NEW,
                Order::STATE_PROCESSING,
            ];

            if (in_array($state, $allowedStatesToCancel)) {
                $this->updatePaymentInformation($order, $payment);
                // Magento's cancel releases the items and their stock. MONEI methods have no void command, so it
                // calls no API.
                /** @var Order $order */
                $order->cancel();
                $order->addCommentToStatusHistory($comment);
                $this->orderRepository->save($order);

                $this->logger->info(sprintf(
                    '[Payment] Order canceled for order %s, payment %s, error_code: %s',
                    $incrementId,
                    $paymentId,
                    $errorCode ?? 'n/a'
                ));
            } else {
                $this->logger->warning(sprintf(
                    '[Payment] Order could not be canceled for order %s, payment %s, state: %s, error_code: %s',
                    $incrementId,
                    $paymentId,
                    $order->getState(),
                    $errorCode ?? 'n/a'
                ));
            }

            return true;
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                '[Payment] Error handling failed payment for order %s, payment %s, error_code: %s, exception: %s',
                $incrementId,
                $paymentId,
                $errorCode ?? 'n/a',
                $e->getMessage()
            ));

            return false;
        }
    }

    /**
     * Handle a pending payment
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @return bool
     */
    private function handlePendingPayment(OrderInterface $order, PaymentDTO $payment): bool
    {
        $incrementId = $order->getIncrementId();
        $paymentId = $payment->getId();

        try {
            // Check if order is already processed
            if ($this->getStateWithoutHold($order) === Order::STATE_PROCESSING) {
                $this->logger->info(sprintf(
                    '[Payment] Order already processed for order %s, payment %s',
                    $incrementId,
                    $paymentId
                ));

                return true;
            }

            // The payment holds no money yet. If the buyer pays, SUCCEEDED or AUTHORIZED restores the order.
            if (in_array($order->getState(), self::ENDED_STATES, true)) {
                $this->logger->info(sprintf(
                    '[Payment] Order %s stays %s, payment %s is pending',
                    $incrementId,
                    $order->getState(),
                    $paymentId
                ));

                return true;
            }

            if (!$this->verifyPaymentAmount($order, $payment)) {
                return true;
            }

            // Update payment information
            $this->updatePaymentInformation($order, $payment);

            // Before updating order status, check for and mark existing history entries
            $this->markExistingCaptureHistoryAsNotified($order);

            // Update order status similar to authorized payment
            $this->setProcessing($order, $this->moduleConfig->getPreAuthorizedStatus((int) $order->getStoreId()));

            // Set the flag to allow sending the email now
            $order->setCanSendNewEmailFlag(true);

            // Send order email if it hasn't been sent yet
            if (!$order->getEmailSent()) {
                try {
                    if ($this->moduleConfig->shouldSendOrderEmail((int) $order->getStoreId())) {
                        $this->logger->debug('[Payment] Sending order email for pending payment');
                        $this->orderSender->send($order);
                    }
                } catch (Exception $e) {
                    $this->logger->critical('[Payment] Email sending error for pending payment: ' . $e->getMessage());
                }
            }

            // After saving the order, check for newly added history entries
            $this->orderRepository->save($order);
            $this->markExistingCaptureHistoryAsNotified($order);

            $this->logger->info(sprintf(
                '[Payment] Payment pending for order %s, payment %s',
                $incrementId,
                $paymentId
            ));

            return true;
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                '[Payment] Error processing pending payment for order %s, payment %s: %s',
                $incrementId,
                $paymentId,
                $e->getMessage()
            ));

            return false;
        }
    }

    /**
     * Hold the order when the payment amount or currency differs from the order's base grand total
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @return bool True when the payment matches the order
     */
    private function verifyPaymentAmount(OrderInterface $order, PaymentDTO $payment): bool
    {
        $orderTotal = (float) $order->getBaseGrandTotal();
        $orderCurrency = (string) $order->getBaseCurrencyCode();
        $paymentAmount = $payment->getAmountInCents();
        $paymentCurrency = $payment->getCurrency();

        if ($this->paymentAmountMatcher->matches($paymentAmount, $paymentCurrency, $orderTotal, $orderCurrency)) {
            return true;
        }

        $this->logger->error(sprintf(
            '[Payment] Amount mismatch for order %s, payment %s: payment %.2f %s, order total %.2f %s',
            $order->getIncrementId(),
            $payment->getId(),
            $paymentAmount / 100,
            $paymentCurrency,
            $orderTotal,
            $orderCurrency
        ));

        if ($order->canHold()) {
            $order->hold();
            $order->addCommentToStatusHistory(__(
                'MONEI payment %1 amount (%2 %3) does not match the order total (%4 %5). Order put on hold for review.',
                $payment->getId(),
                sprintf('%.2f', $paymentAmount / 100),
                $paymentCurrency,
                sprintf('%.2f', $orderTotal),
                $orderCurrency
            ));
            $this->orderRepository->save($order);
        }

        return false;
    }

    /**
     * Check whether an order on hold still waits for the money of its payment
     *
     * Magento's canInvoice() is false for each order on hold, so it cannot tell a paid one.
     *
     * @param OrderInterface $order
     * @return bool
     */
    private function isUnpaidOnHold(OrderInterface $order): bool
    {
        $storedStatus = $this->getStoredStatus($order);

        // The merchant can capture an open invoice of an order on hold. The capture's own SUCCEEDED can arrive before
        // Magento saves that capture, and must not save the order at the same time.
        return $storedStatus === Status::PENDING
            || ($storedStatus === Status::AUTHORIZED && !$order->hasInvoices());
    }

    /**
     * Get the last MONEI status stored for the order
     *
     * @param OrderInterface $order
     * @return string|null
     */
    private function getStoredStatus(OrderInterface $order): ?string
    {
        $orderPayment = $order->getPayment();
        $information = $orderPayment !== null ? (array) $orderPayment->getAdditionalInformation() : [];

        return $information[PaymentInfoInterface::PAYMENT_STATUS] ?? null;
    }

    /**
     * Get the state the order has, or returns to when the merchant releases its hold
     *
     * @param OrderInterface $order
     * @return string|null
     */
    private function getStateWithoutHold(OrderInterface $order): ?string
    {
        // Only for an order on hold: another module can release a hold and leave the old value.
        return $order->getState() === Order::STATE_HOLDED ? $order->getHoldBeforeState() : $order->getState();
    }

    /**
     * Set the order to processing. An order on hold stays on hold, and gets this state when the merchant releases it.
     *
     * @param OrderInterface $order
     * @param string $status
     * @return void
     */
    private function setProcessing(OrderInterface $order, string $status): void
    {
        if ($order->getState() === Order::STATE_HOLDED) {
            $order->setHoldBeforeState(Order::STATE_PROCESSING);
            $order->setHoldBeforeStatus($status);

            return;
        }
        $order->setState(Order::STATE_PROCESSING);
        $order->setStatus($status);
    }

    /**
     * Check whether the order had the authorization or the capture of this payment before. The stored status does not
     * say it: a void or a refund replaces it.
     *
     * @param OrderInterface $order
     * @param string $paymentId
     * @param string $flag PaymentInfoInterface::PAYMENT_IS_AUTHORIZED or PAYMENT_IS_CAPTURED
     * @return bool
     */
    private function hasStoredFlag(OrderInterface $order, string $paymentId, string $flag): bool
    {
        $orderPayment = $order->getPayment();
        $information = $orderPayment !== null ? (array) $orderPayment->getAdditionalInformation() : [];

        return ($information[PaymentInfoInterface::PAYMENT_ID] ?? null) === $paymentId
            && !empty($information[$flag]);
    }

    /**
     * Update payment information in the order
     *
     * @param OrderInterface $order
     * @param PaymentDTO $payment
     * @return void
     */
    private function updatePaymentInformation(OrderInterface $order, PaymentDTO $payment): void
    {
        $orderPayment = $order->getPayment();
        if ($orderPayment) {
            $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_ID, $payment->getId());
            $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_STATUS, $payment->getStatus());
            $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_AMOUNT, $payment->getAmount());
            $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_CURRENCY, $payment->getCurrency());
            $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_UPDATED_AT, $payment->getUpdatedAt());

            // Store status code information if available
            if ($payment->getStatusCode()) {
                $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_ERROR_CODE, $payment->getStatusCode());
                $statusMessage = $payment->getStatusMessage();
                if ($statusMessage) {
                    $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_ERROR_MESSAGE, $statusMessage);
                }
            }

            if ($payment->isAuthorized()) {
                $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_IS_AUTHORIZED, true);
            }

            if ($payment->isSucceeded()) {
                $orderPayment->setAdditionalInformation(PaymentInfoInterface::PAYMENT_IS_CAPTURED, true);
            }

            // Check if we need to tokenize the payment
            if ($order->getData(MoneiOrderInterface::ATTR_FIELD_MONEI_SAVE_TOKENIZATION)) {
                $vaultCreated = $this->createVaultPayment->execute(
                    $payment->getId(),
                    $orderPayment
                );
                $order->setData(MoneiOrderInterface::ATTR_FIELD_MONEI_SAVE_TOKENIZATION, $vaultCreated);
                $this->logger->debug('[Payment] Payment token creation ' . ($vaultCreated ? 'successful' : 'failed'));
            }

            // Also set payment ID directly on the order to maintain compatibility with Block/Info/Monei.php
            $order->setData(MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID, $payment->getId());
        }
    }

    /**
     * Get an order by entity ID, when its increment ID is the one of the payment
     *
     * @param int $entityId
     * @param string $incrementId
     * @return OrderInterface|null
     */
    private function getOrderByEntityId(int $entityId, string $incrementId): ?OrderInterface
    {
        $order = $this->orderFactory->create();
        // @phpstan-ignore-next-line
        $order->load($entityId);

        return $order->getId() && (string) $order->getIncrementId() === $incrementId ? $order : null;
    }

    /**
     * Get order by increment ID or entity ID
     *
     * @param string $orderId
     * @return OrderInterface|null
     */
    private function getOrderByIncrementId(string $orderId): ?OrderInterface
    {
        try {
            $this->logger->debug(sprintf(
                '[Order lookup] Searching for order with ID: %s',
                $orderId
            ));

            // First try to load by increment ID using OrderFactory (similar to main branch)
            $order = $this->orderFactory->create()->loadByIncrementId($orderId);

            if ($order && $order->getId()) {
                $this->logger->debug(sprintf(
                    '[Order found by increment ID] %s (Entity ID: %s)',
                    $orderId,
                    $order->getEntityId()
                ));

                return $order;
            }

            // If still not found, try without leading zeros
            $numericOrderId = ltrim($orderId, '0');
            if ($numericOrderId !== $orderId) {
                $this->logger->debug(sprintf(
                    '[Trying without leading zeros] %s -> %s',
                    $orderId,
                    $numericOrderId
                ));

                $order = $this->orderFactory->create()->loadByIncrementId($numericOrderId);

                if ($order && $order->getId()) {
                    $this->logger->debug(sprintf(
                        '[Order found by numeric increment ID] %s (Entity ID: %s)',
                        $numericOrderId,
                        $order->getEntityId()
                    ));

                    return $order;
                }
            }

            $this->logger->error(sprintf(
                '[Order not found] No order found for ID: %s',
                $orderId
            ));

            return null;
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                '[Error loading order] ID %s: %s',
                $orderId,
                $e->getMessage()
            ), ['exception' => $e]);

            return null;
        }
    }

    /**
     * Get payment data for a specific payment ID
     *
     * @param string $paymentId
     * @return PaymentDTO
     * @throws LocalizedException
     */
    public function getPaymentData(string $paymentId): PaymentDTO
    {
        $paymentData = $this->getPayment($paymentId);

        if (isset($paymentData['status']) && $paymentData['status'] === 'ERROR') {
            throw new LocalizedException(__('Failed to fetch payment data: %1', $paymentData['error'] ?? 'Unknown error'));
        }

        return $this->paymentDtoFactory->createFromArray($paymentData);
    }

    /**
     * Validate payment data
     *
     * @param array $data
     * @return bool
     */
    public function validatePaymentData(array $data): bool
    {
        // Validate that required fields are present
        if (empty($data['id']) || !isset($data['status'])) {
            $this->logger->debug('[Payment data validation failed] Missing required fields', [
                'received_fields' => array_keys($data)
            ]);

            return false;
        }

        return true;
    }
}
