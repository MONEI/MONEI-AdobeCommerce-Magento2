<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Api;

use Magento\Framework\Exception\LocalizedException;
use Monei\Model\Payment;
use Monei\Model\PaymentRefundReason;
use Monei\Model\RefundPaymentRequest;
use Monei\MoneiPayment\Api\Service\RefundPaymentInterface;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Service\Shared\MoneiAmount;
use Monei\MoneiClient;

/**
 * Monei refund payment service class using the official MONEI PHP SDK.
 */
class RefundPayment extends AbstractApiService implements RefundPaymentInterface
{
    /**
     * @var array
     */
    private $requiredArguments = [
        'payment_id',
        'refund_reason',
        'amount',
    ];

    /**
     * @var array
     */
    private $refundReasons = [
        PaymentRefundReason::DUPLICATED,
        PaymentRefundReason::FRAUDULENT,
        PaymentRefundReason::REQUESTED_BY_CUSTOMER,
    ];

    /**
     * @param Logger $logger
     * @param ApiExceptionHandler $exceptionHandler
     * @param MoneiApiClient $apiClient
     */
    public function __construct(
        Logger $logger,
        ApiExceptionHandler $exceptionHandler,
        MoneiApiClient $apiClient
    ) {
        parent::__construct($logger, $exceptionHandler, $apiClient);
    }

    /**
     * Execute payment refund request.
     *
     * @param array $data Payment data: payment_id, refund_reason, amount, and store_id for the API key of that store
     *
     * @return Payment Response from the Monei API as Payment object
     * @throws LocalizedException If refund fails
     */
    public function execute(array $data): Payment
    {
        // Convert any camelCase keys to snake_case to ensure consistency
        $data = $this->convertKeysToSnakeCase($data);

        // Validate the request parameters
        $this->validateParams($data, $this->requiredArguments, [
            'refund_reason' => function ($value) {
                return in_array($value, $this->refundReasons, true);
            },
            'amount' => function ($value) {
                return is_numeric($value);
            }
        ]);

        $amount = MoneiAmount::toMinorUnits((float) $data['amount']);

        return $this->executeMoneiSdkCall(
            'refundPayment',
            function (MoneiClient $moneiSdk) use ($data, $amount) {
                $payment = $moneiSdk->payments->get($data['payment_id']);
                $refundable = (int) $payment->getAmount() - (int) $payment->getRefundedAmount();
                $refundRequest = new RefundPaymentRequest();
                $refundRequest->setAmount(MoneiAmount::fitToPayable($amount, $refundable));
                $refundRequest->setRefundReason($data['refund_reason']);

                return $moneiSdk->payments->refund($data['payment_id'], $refundRequest);
            },
            $data,
            isset($data['store_id']) ? (int) $data['store_id'] : null
        );
    }
}
