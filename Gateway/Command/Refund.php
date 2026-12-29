<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Gateway\Command;

use Magento\Payment\Gateway\Command\ResultInterface;
use Magento\Payment\Gateway\CommandInterface;
use Monei\Model\PaymentRefundReason;
use Monei\MoneiPayment\Api\Data\OrderInterface as MoneiOrderInterface;
use Monei\MoneiPayment\Api\Data\PaymentInfoInterface;
use Monei\MoneiPayment\Api\Service\RefundPaymentInterface;
use Monei\MoneiPayment\Model\Payment\Status;
use Monei\MoneiPayment\Service\Api\OutcomeUnknown;
use Monei\MoneiPayment\Service\Logger;

/**
 * Refund Monei payment command.
 */
class Refund implements CommandInterface
{
    /**
     * @var RefundPaymentInterface
     */
    private $refundPaymentService;

    /**
     * @var Logger
     */
    private $logger;

    /**
     * Constructor.
     *
     * @param RefundPaymentInterface $refundPaymentService Service for processing refunds
     * @param Logger $logger Logger for tracking operations
     */
    public function __construct(
        RefundPaymentInterface $refundPaymentService,
        Logger $logger
    ) {
        $this->refundPaymentService = $refundPaymentService;
        $this->logger = $logger;
    }

    /**
     * Execute refund command.
     *
     * The exception must not be a LocalizedException. For an invoice without a capture transaction, Magento replaces
     * the text of a LocalizedException with the advice to create an offline credit memo. That returns no money.
     *
     * @param array $commandSubject Command subject containing payment and amount
     *
     * @return ResultInterface|null
     * @throws \RuntimeException
     */
    public function execute(array $commandSubject): ?ResultInterface
    {
        $payment = $commandSubject['payment']->getPayment();
        $order = $payment->getOrder();

        // Try to get payment ID from multiple sources
        $paymentId = $order->getData(MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID);

        // If not found on order, try to get from payment additional information
        if (empty($paymentId)) {
            $paymentId = $payment->getAdditionalInformation(PaymentInfoInterface::PAYMENT_ID);
        }

        // If still not found, try to get from payment's last transaction ID
        if (empty($paymentId)) {
            $paymentId = $payment->getLastTransId();
        }

        // If payment ID is still empty, throw an exception
        if (empty($paymentId)) {
            $this->logger->critical(
                '[Refund] Missing payment ID',
                ['order_id' => $order->getIncrementId()]
            );

            throw new \RuntimeException((string) __('Cannot process refund: Monei payment ID is missing.'));
        }

        $data = [
            'paymentId' => $paymentId,
            'amount' => $commandSubject['amount'],  // Amount will be converted to cents in the service
            'refundReason' => $payment->getCreditmemo()->getData('refund_reason') ?? 'requested_by_customer',
            'storeId' => (int) $order->getStoreId(),
        ];

        $this->logger->debug('[Refund] Payment request', [
            'payment_id' => $paymentId,
            'amount' => $commandSubject['amount'],
            'reason' => $data['refundReason']
        ]);

        try {
            // Execute the refund request
            $response = $this->refundPaymentService->execute($data);

            // Log the response for debugging
            $this->logger->debug('[Refund] Payment response', [
                'response_type' => is_object($response) ? get_class($response) : gettype($response)
            ]);

            // Get the refund ID from the response
            $refundId = $response->getId();

            if ($refundId) {
                // Update payment transaction IDs
                $payment->setTransactionId($refundId);
                $payment->setLastTransId($refundId);

                // Update payment additional information
                $payment->setAdditionalInformation(
                    PaymentInfoInterface::PAYMENT_STATUS,
                    $payment->getCreditmemo()->getBaseGrandTotal() >= $order->getBaseGrandTotal()
                        ? Status::REFUNDED
                        : Status::PARTIALLY_REFUNDED
                );

                $this->logger->info(
                    '[Refund] Transaction stored',
                    [
                        'order_id' => $order->getIncrementId(),
                        'transaction_id' => $refundId
                    ]
                );
            } else {
                $this->logger->warning(
                    '[Refund] No refund ID in response',
                    ['order_id' => $order->getIncrementId()]
                );
            }
        } catch (\Exception $e) {
            $this->logger->error(
                '[Refund] Refund failed',
                [
                    'order_id' => $order->getIncrementId(),
                    'message' => $e->getMessage()
                ]
            );

            // A second try after a refund that exists returns the money twice.
            $phrase = $e instanceof OutcomeUnknown
                ? __('MONEI gave no clear answer. The refund may already exist. Check the payment in MONEI before you try again.')
                : __('Error processing refund: %1', $e->getMessage());

            throw new \RuntimeException((string) $phrase, 0, $e);
        }

        return null;
    }
}
