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
use Monei\MoneiPayment\Service\Logger;
use Monei\ApiException;

/**
 * Centralized handler for MONEI API exceptions
 *
 * Standardizes error handling for all MONEI API interactions by providing
 * consistent error messages based on HTTP status codes and API error types.
 */
class ApiExceptionHandler
{
    /**
     * MONEI gives no error code for these refusals, only status 400 and the text.
     */
    private const ORDER_HELD_PATTERN = '/^The order ".*" (is pending processing|has already been (authorized|paid))$/';

    /**
     * The refusal of a second confirm. MONEI gives it for each final state, so the payment can be paid or failed.
     */
    private const ALREADY_PROCESSED = 'Payment already processed';

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @param Logger $logger
     */
    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * Handle API exception and transform it into LocalizedException with context-aware messages
     *
     * @param ApiException $e The API exception from MONEI SDK
     * @param string $operation The operation name (for context in logs)
     * @param array $context Additional context for logging
     * @return never Always throws an exception
     * @throws OrderHeld
     * @throws OutcomeUnknown
     * @throws LocalizedException
     */
    public function handle(ApiException $e, string $operation, array $context = []): never
    {
        $statusCode = $e->getCode();
        $errorBody = null;

        try {
            // Try to parse the response body for more detailed error information
            if ($e->getResponseBody()) {
                $errorBody = json_decode($e->getResponseBody(), true);
            }
        } catch (\Exception $parseException) {
            $this->logger->warning(
                'Failed to parse API error response: ' . $parseException->getMessage(),
                ['response_body' => $e->getResponseBody()]
            );
        }

        // Extract error details
        $errorMessage = $errorBody['message'] ?? $e->getMessage();
        $errorCode = $errorBody['code'] ?? $statusCode;

        $errorContext = array_merge($context, [
            'status_code' => $statusCode,
            'error_code' => $errorCode,
            'error_message' => $errorMessage
        ]);

        $this->logger->logApiError($operation, $errorMessage, $errorContext);

        // Provide user-friendly error messages based on HTTP status code
        switch ($statusCode) {
            case 400:
                $phrase = __('Invalid request: %1', $errorMessage);
                if ($errorMessage === self::ALREADY_PROCESSED) {
                    throw new OutcomeUnknown($phrase);
                }
                throw preg_match(self::ORDER_HELD_PATTERN, (string) $errorMessage) === 1
                    ? new OrderHeld($phrase)
                    : new LocalizedException($phrase);
            case 401:
                throw new LocalizedException(
                    __('Authentication error: Please check your MONEI API credentials')
                );
            case 402:
                throw new LocalizedException(
                    __('Payment required: %1', $errorMessage)
                );
            case 403:
                throw new LocalizedException(
                    __('Access denied: Your account does not have permission for this operation')
                );
            case 404:
                throw new LocalizedException(
                    __('Resource not found: %1', $errorMessage)
                );
            case 409:
                // The same request is still in progress.
                throw new OutcomeUnknown(
                    __('Operation conflict: %1', $errorMessage)
                );
            case 422:
                throw new LocalizedException(
                    __('Validation error: %1', $errorMessage)
                );
            case 429:
                throw new LocalizedException(
                    __('Too many requests: Please try again later')
                );
            case 500:
            case 502:
            case 503:
            case 504:
                throw new OutcomeUnknown(
                    __('MONEI payment service is currently unavailable. Please try again later.')
                );
            default:
                // Code 0 is a transport error, 408 a timeout, and 200 an answer that the SDK cannot read.
                throw $statusCode > 400 && $statusCode < 500 && $statusCode !== 408
                    ? new LocalizedException(__($errorMessage))
                    : new OutcomeUnknown(__($errorMessage));
        }
    }
}
