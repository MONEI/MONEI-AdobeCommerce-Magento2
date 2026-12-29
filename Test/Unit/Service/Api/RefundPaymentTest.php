<?php

namespace Monei\MoneiPayment\Test\Unit\Service\Api;

use Magento\Framework\Exception\LocalizedException;
use Monei\Api\PaymentsApi;
use Monei\Model\Payment as MoneiPayment;
use Monei\Model\RefundPaymentRequest;
use Monei\MoneiClient;
use Monei\MoneiPayment\Service\Api\ApiExceptionHandler;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Api\RefundPayment;
use Monei\MoneiPayment\Service\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Test for RefundPayment API service
 */
class RefundPaymentTest extends TestCase
{
    /**
     * @var RefundPayment
     */
    private $_refundPaymentService;

    /**
     * @var Logger|MockObject
     */
    private $_loggerMock;

    /**
     * @var ApiExceptionHandler|MockObject
     */
    private $_exceptionHandlerMock;

    /**
     * @var MoneiApiClient|MockObject
     */
    private $_apiClientMock;

    protected function setUp(): void
    {
        $this->_loggerMock = $this->createMock(Logger::class);
        $this->_exceptionHandlerMock = $this->createMock(ApiExceptionHandler::class);

        // Create a properly configured API client mock with the necessary methods
        $this->_apiClientMock = $this
            ->getMockBuilder(MoneiApiClient::class)
            ->disableOriginalConstructor()
            ->addMethods(['createRefund'])
            ->getMock();

        $this->_refundPaymentService = new RefundPayment(
            $this->_loggerMock,
            $this->_exceptionHandlerMock,
            $this->_apiClientMock
        );
    }

    /**
     * Bug: 19.99 was refunded as 1998, one cent less than the payment took. And a payment created at the
     * truncated 1998 before the fix must still refund in full after the upgrade, also after a partial refund,
     * not fail on a request one cent above what it can refund.
     *
     * @dataProvider refundableAmountProvider
     */
    public function testRefundSendsWhatThePaymentCanRefund(
        int $paymentAmount,
        int $refundedAmount,
        float $refund,
        int $expected
    ): void {
        $paymentsApi = $this->createMock(PaymentsApi::class);
        $paymentsApi
            ->method('get')
            ->with('pay_1')
            ->willReturn(new MoneiPayment(['amount' => $paymentAmount, 'refunded_amount' => $refundedAmount]));
        $paymentsApi
            ->expects($this->once())
            ->method('refund')
            ->with('pay_1', $this->callback(fn (RefundPaymentRequest $request) => $request->getAmount() === $expected))
            ->willReturn(new MoneiPayment(['id' => 'pay_1']));
        $moneiSdk = $this->createMock(MoneiClient::class);
        $moneiSdk->payments = $paymentsApi;
        $apiClient = $this->createMock(MoneiApiClient::class);
        $apiClient->method('getMoneiSdk')->willReturn($moneiSdk);
        $service = new RefundPayment($this->_loggerMock, $this->_exceptionHandlerMock, $apiClient);

        $service->execute(['paymentId' => 'pay_1', 'refundReason' => 'requested_by_customer', 'amount' => $refund]);
    }

    /**
     * @return array<string, array{int, int, float, int}>
     */
    public function refundableAmountProvider(): array
    {
        return [
            'payment created with the rounded amount' => [1999, 0, 19.99, 1999],
            'payment created truncated, before the fix' => [1998, 0, 19.99, 1998],
            'rest of a truncated payment after a partial refund' => [1998, 1000, 9.99, 998],
            // Only the one truncated unit is dropped. A larger request goes out as asked, and MONEI refuses it.
            'request above what the payment holds' => [1998, 0, 25.00, 2500],
        ];
    }

    /**
     * Test with missing required parameters
     */
    public function testExecuteWithMissingRequiredParams(): void
    {
        // Missing required parameters
        $invalidData = [
            'payment_id' => 'pay_123456',
            // Missing refund_reason and amount
        ];

        $this->expectException(LocalizedException::class);
        // The exact message may vary based on implementation
        $this->expectExceptionMessageMatches('/refund_reason|amount/');

        $this->_refundPaymentService->execute($invalidData);
    }

    /**
     * Test with invalid refund reason
     */
    public function testExecuteWithInvalidRefundReason(): void
    {
        // Invalid refund reason
        $invalidData = [
            'payment_id' => 'pay_123456',
            'refund_reason' => 'INVALID_REASON',
            'amount' => 99.99
        ];

        $this->expectException(LocalizedException::class);
        // The exact message may vary based on implementation
        $this->expectExceptionMessageMatches('/refund_reason|validation|invalid/i');

        $this->_refundPaymentService->execute($invalidData);
    }

    /**
     * Test with invalid amount
     */
    public function testExecuteWithInvalidAmount(): void
    {
        // Invalid amount (not numeric)
        $invalidData = [
            'payment_id' => 'pay_123456',
            'refund_reason' => 'REQUESTED_BY_CUSTOMER',
            'amount' => 'not-a-number'
        ];

        $this->expectException(LocalizedException::class);
        // The exact message may vary based on implementation
        $this->expectExceptionMessageMatches('/amount|validation|invalid/i');

        $this->_refundPaymentService->execute($invalidData);
    }

    /**
     * Test with API exception
     */
    public function testExecuteWithApiException(): void
    {
        // Define valid test data
        $paymentId = 'pay_123456';
        $refundReason = 'REQUESTED_BY_CUSTOMER';
        $amount = 99.99;

        $validData = [
            'payment_id' => $paymentId,
            'refund_reason' => $refundReason,
            'amount' => $amount
        ];

        // Create a mock ApiException
        $apiException = $this->createMock(\Monei\ApiException::class);

        // Custom implementation that throws the expected exception
        $service = new class($this->_loggerMock, $this->_exceptionHandlerMock, $this->_apiClientMock, $apiException) extends RefundPayment {
            private $mockException;

            public function __construct(
                Logger $logger,
                ApiExceptionHandler $exceptionHandler,
                MoneiApiClient $apiClient,
                $mockException
            ) {
                parent::__construct($logger, $exceptionHandler, $apiClient);
                $this->mockException = $mockException;
            }

            protected function executeMoneiSdkCall(
                string $operation,
                callable $sdkCall,
                array $logContext = [],
                ?int $storeId = null
            ) {
                // Simulate API exception in the executeMoneiSdkCall method
                throw new LocalizedException(__('Handled API exception'));
            }

            // Skip validation for testing
            protected function validateParams(array $data, array $requiredParams, array $customValidators = []): void
            {
                // Skip validation in this test
            }
        };

        // Execute and expect exception
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Handled API exception');

        // Execute the service
        $service->execute($validData);
    }

    /**
     * Test conversion of camelCase keys to snake_case
     */
    public function testCamelCaseToSnakeCase(): void
    {
        // We need a custom implementation to test internal convertKeysToSnakeCase method
        $mockRefundRequest = $this
            ->getMockBuilder(\Monei\Model\RefundPaymentRequest::class)
            ->disableOriginalConstructor()
            ->getMock();

        $mockRefundRequest->method('setAmount')->willReturnSelf();
        $mockRefundRequest->method('setRefundReason')->willReturnSelf();

        // Use a custom subclass to handle validation and test the case conversion
        $service = new class($this->_loggerMock, $this->_exceptionHandlerMock, $this->_apiClientMock) extends RefundPayment {
            protected function executeMoneiSdkCall(
                string $operation,
                callable $sdkCall,
                array $logContext = [],
                ?int $storeId = null
            ) {
                // Just verify the log context contains snake_case keys
                $this->logger->info('Received data: ' . json_encode($logContext));
                return new \Monei\Model\Payment();
            }

            // Override validation for this test
            protected function validateParams(array $data, array $requiredParams, array $customValidators = []): void
            {
                // Skip validation for this test
            }
        };

        // Test data with camelCase keys
        $camelCaseData = [
            'paymentId' => 'pay_123456',
            'refundReason' => 'REQUESTED_BY_CUSTOMER',
            'amount' => 99.99
        ];

        // Setup logger to verify conversion
        $this
            ->_loggerMock
            ->expects($this->atLeastOnce())
            ->method('info')
            ->with($this->stringContains('payment_id'));

        // Execute the service with camelCase keys
        $service->execute($camelCaseData);
    }

    /**
     * Bug: in the admin, the refund used the API key of the default store, also for an order of a store with its own key
     */
    public function testRefundUsesTheApiKeyOfTheGivenStore(): void
    {
        $paymentsApi = $this->createMock(PaymentsApi::class);
        $paymentsApi->method('get')->willReturn(new MoneiPayment(['amount' => 1000]));
        $paymentsApi->expects($this->once())->method('refund')->willReturn(new MoneiPayment(['id' => 'pay_1']));
        $storeSdk = $this->createMock(MoneiClient::class);
        $storeSdk->payments = $paymentsApi;
        $apiClient = $this->createMock(MoneiApiClient::class);
        $apiClient->method('getMoneiSdk')->with(7)->willReturn($storeSdk);
        $service = new RefundPayment($this->_loggerMock, $this->_exceptionHandlerMock, $apiClient);

        $service->execute(['paymentId' => 'pay_1', 'refundReason' => 'requested_by_customer', 'amount' => 10.0, 'storeId' => 7]);
    }
}
