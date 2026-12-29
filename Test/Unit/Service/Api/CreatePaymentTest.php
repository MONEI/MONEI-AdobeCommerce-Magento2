<?php

/**
 * Test class for CreatePayment API service
 *
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Api;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Url;
use Magento\Payment\Model\InfoInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monei\Api\PaymentsApi;
use Monei\Model\CreatePaymentRequest;
use Monei\Model\Payment as MoneiPayment;
use Monei\Model\PaymentNextAction;
use Monei\Model\PaymentTransactionType;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Service\Customer\CustomerServiceInterface;
use Monei\MoneiPayment\Model\Config\Source\TypeOfPayment;
use Monei\MoneiPayment\Service\Api\ApiExceptionHandler;
use Monei\MoneiPayment\Service\Api\CreatePayment;
use Monei\MoneiPayment\Service\Api\OutcomeUnknown;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Test\Unit\Fake\PaymentMethodsFakes;
use Monei\ApiException;
use Monei\MoneiClient;
use Monei\ObjectSerializer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Test for CreatePayment API service
 *
 * php version 8.1
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */
class CreatePaymentTest extends TestCase
{
    use PaymentMethodsFakes;

    private const ADDRESS = ['country' => 'ES', 'city' => 'Madrid', 'line1' => 'Calle Mayor 1', 'zip' => '28013'];

    /**
     * CreatePayment service instance
     *
     * @var CreatePayment
     */
    private CreatePayment $_createPaymentService;

    /**
     * Logger mock
     *
     * @var Logger|MockObject
     */
    private Logger $_loggerMock;

    /**
     * Exception handler mock
     *
     * @var ApiExceptionHandler|MockObject
     */
    private ApiExceptionHandler $_exceptionHandlerMock;

    /**
     * API client mock
     *
     * @var MoneiApiClient|MockObject
     */
    private MoneiApiClient $_apiClientMock;

    /**
     * MoneiClient mock
     *
     * @var MoneiClient|MockObject
     */
    private MoneiClient $_moneiClientMock;

    /**
     * PaymentsApi mock
     *
     * @var PaymentsApi|MockObject
     */
    private PaymentsApi $_paymentsApiMock;

    /**
     * Module config mock
     *
     * @var MoneiPaymentModuleConfigInterface|MockObject
     */
    private MoneiPaymentModuleConfigInterface $_moduleConfigMock;

    /**
     * URL builder mock
     *
     * @var Url|MockObject
     */
    private Url $_urlBuilderMock;

    /**
     * Links Magento customers to MONEI customers
     *
     * @var CustomerServiceInterface|MockObject
     */
    private CustomerServiceInterface $_customerServiceMock;

    /**
     * The request of the last create call
     *
     * @var CreatePaymentRequest|null
     */
    private ?CreatePaymentRequest $sentRequest = null;

    /**
     * Set up the test environment
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->_loggerMock = $this->createMock(Logger::class);
        $this->_exceptionHandlerMock = $this->createMock(ApiExceptionHandler::class);

        // Create mock for PaymentsApi
        $this->_paymentsApiMock = $this->createMock(PaymentsApi::class);

        // Create mock for MoneiClient with payments property
        $this->_moneiClientMock = $this->createMock(MoneiClient::class);
        // Set up the payments property to provide access to the PaymentsApi
        $this->_moneiClientMock->payments = $this->_paymentsApiMock;

        // Create API client mock that returns our MoneiClient mock
        $this->_apiClientMock = $this->createMock(MoneiApiClient::class);
        $this->_apiClientMock->method('getMoneiSdk')->willReturn($this->_moneiClientMock);

        $this->_moduleConfigMock = $this->createMock(MoneiPaymentModuleConfigInterface::class);
        $this->_urlBuilderMock = $this->createMock(Url::class);
        $this->_customerServiceMock = $this->createMock(CustomerServiceInterface::class);

        $storeMock = $this->createMock(StoreInterface::class);
        $storeMock->method('getId')->willReturn(3);
        $storeManagerMock = $this->createMock(StoreManagerInterface::class);
        $storeManagerMock->method('getStore')->willReturn($storeMock);

        $this->_createPaymentService = new CreatePayment(
            $this->_loggerMock,
            $this->_exceptionHandlerMock,
            $this->_apiClientMock,
            $this->_moduleConfigMock,
            $this->_urlBuilderMock,
            $this->_customerServiceMock,
            $storeManagerMock
        );
    }

    /**
     * Test with minimal parameters
     *
     * @return void
     */
    public function testExecuteWithMinimalParams(): void
    {
        // Set up test data
        $paymentData = [
            'amount' => 1000,
            'currency' => 'EUR',
            'order_id' => '123456',
            'customer' => ['email' => 'test@example.com'],
            'allowed_payment_methods' => ['card'],
            'transaction_type' => PaymentTransactionType::SALE,
            'shipping_details' => ['address' => ['city' => 'Test City', 'country' => 'ES', 'line1' => 'Test Street 123', 'postal_code' => '12345']]
        ];

        // Configure URL Builder
        $this->_urlBuilderMock->method('getUrl')->willReturnMap(
            [
                ['monei/payment/complete', [], 'https://example.com/monei/payment/complete'],
                ['monei/payment/callback', [], 'https://example.com/monei/payment/callback'],
                ['monei/payment/cancel', [], 'https://example.com/monei/payment/cancel']
            ]
        );

        // Create payment response mock
        $mockPayment = $this->createMock(MoneiPayment::class);
        $mockNextAction = $this->createMock(PaymentNextAction::class);

        $mockNextAction->method('getType')->willReturn('REDIRECT');
        $mockNextAction->method('getRedirectUrl')->willReturn('https://checkout.monei.com/123456');

        $mockPayment->method('getId')->willReturn('pay_123456');
        $mockPayment->method('getStatus')->willReturn('PENDING');
        $mockPayment->method('getNextAction')->willReturn($mockNextAction);

        // Configure PaymentsApi mock to create payment
        $this
            ->_paymentsApiMock
            ->expects($this->once())
            ->method('create')
            ->willReturn($mockPayment);

        // Execute the service
        $result = $this->_createPaymentService->execute($paymentData);

        // Verify the result
        $this->assertSame($mockPayment, $result);
        $this->assertEquals('pay_123456', $result->getId());
        $this->assertEquals('PENDING', $result->getStatus());
        $this->assertEquals($mockNextAction, $result->getNextAction());
    }

    /**
     * Bug: a payment carries no Magento store view, so the callback verifier cannot refuse a payment of another
     * store view with the same increment ID; or the store view replaces the caller's metadata.
     */
    public function testThePaymentNamesItsStoreViewInItsMetadata(): void
    {
        $this->_urlBuilderMock->method('getUrl')->willReturn('https://example.com/monei/payment/x');
        $this->_paymentsApiMock->expects($this->once())->method('create')
            ->willReturnCallback(function ($request) {
                $this->assertSame(
                    ['custom_field' => 'custom_value', 'magento_store_id' => '3'],
                    (array) $request->getMetadata()
                );
                return $this->createMock(MoneiPayment::class);
            });

        $this->_createPaymentService->execute([
            'amount' => 1000,
            'currency' => 'EUR',
            'order_id' => '123456',
            'customer' => ['email' => 'test@example.com'],
            'shipping_details' => ['address' => ['city' => 'Test City', 'country' => 'ES', 'line1' => 'Test Street 123', 'postal_code' => '12345']],
            'metadata' => ['custom_field' => 'custom_value'],
        ]);
    }

    /**
     * Test with all parameters
     *
     * @return void
     */
    public function testExecuteWithAllParams(): void
    {
        // Set up complete test data
        $paymentData = [
            'amount' => 1000,
            'currency' => 'EUR',
            'order_id' => '123456',
            'customer' => [
                'email' => 'test@example.com',
                'name' => 'Test Customer',
                'phone' => '+1234567890'
            ],
            'billing_details' => [
                'address' => [
                    'city' => 'Test City',
                    'country' => 'ES',
                    'line1' => 'Test Street 123',
                    'postal_code' => '12345'
                ]
            ],
            'shipping_details' => [
                'address' => [
                    'city' => 'Test City',
                    'country' => 'ES',
                    'line1' => 'Test Street 123',
                    'postal_code' => '12345'
                ]
            ],
            'allowed_payment_methods' => ['card', 'paypal'],
            'transaction_type' => PaymentTransactionType::AUTH,
            'description' => 'Test payment',
            'metadata' => ['custom_field' => 'custom_value'],
            'session_id' => 'sess_abc'
        ];

        // Configure URL Builder
        $this->_urlBuilderMock->method('getUrl')->willReturnMap(
            [
                ['monei/payment/complete', [], 'https://example.com/monei/payment/complete'],
                ['monei/payment/callback', [], 'https://example.com/monei/payment/callback'],
                ['monei/payment/cancel', [], 'https://example.com/monei/payment/cancel']
            ]
        );

        // Create payment response mock
        $mockPayment = $this->createMock(MoneiPayment::class);
        $mockNextAction = $this->createMock(PaymentNextAction::class);

        $mockNextAction->method('getType')->willReturn('REDIRECT');
        $mockNextAction->method('getRedirectUrl')->willReturn('https://checkout.monei.com/123456');

        $mockPayment->method('getId')->willReturn('pay_123456');
        $mockPayment->method('getStatus')->willReturn('PENDING');
        $mockPayment->method('getNextAction')->willReturn($mockNextAction);

        // Configure PaymentsApi mock to create payment
        $this
            ->_paymentsApiMock
            ->expects($this->once())
            ->method('create')
            // An express token made with a session id is refused unless the payment has it too.
            ->with($this->callback(fn ($request) => $request->getSessionId() === 'sess_abc'))
            ->willReturn($mockPayment);

        // Execute the service
        $result = $this->_createPaymentService->execute($paymentData);

        // Verify the result
        $this->assertSame($mockPayment, $result);
        $this->assertEquals('pay_123456', $result->getId());
        $this->assertEquals('PENDING', $result->getStatus());
        $this->assertEquals($mockNextAction, $result->getNextAction());
    }

    /**
     * A buyer deleted in the MONEI dashboard must still be able to pay: one retry without the stale customerId.
     *
     * The retry must never repeat, and its own failure must reach the caller.
     *
     * @dataProvider staleCustomerRetryProvider
     * @param bool $retryFails
     * @return void
     */
    public function testStaleCustomerIsForgottenAndRetriedOnce(bool $retryFails): void
    {
        $payment = $this->createMock(MoneiPayment::class);
        $retryError = $this->staleCustomerError();
        $calls = 0;
        $this
            ->_paymentsApiMock
            ->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(function (CreatePaymentRequest $request) use (
                &$calls,
                $retryFails,
                $retryError,
                $payment
            ) {
                if (++$calls === 1) {
                    $this->assertSame('cus_stale', $request->getCustomerId());
                    throw $this->staleCustomerError();
                }
                $this->assertNull($request->getCustomerId());
                $this->assertFalse(property_exists(ObjectSerializer::sanitizeForSerialization($request), 'customerId'));
                if ($retryFails) {
                    throw $retryError;
                }

                return $payment;
            });
        $this
            ->_customerServiceMock
            ->expects($this->once())
            ->method('forgetCustomerId')
            ->with(42, 3, 'cus_stale');
        $this
            ->_loggerMock
            ->expects($this->once())
            ->method('error')
            ->with(
                $this->stringStartsWith('[MONEI Customers]'),
                ['monei_customer_id' => 'cus_stale', 'customer_id' => 42, 'store_id' => 3]
            );

        if ($retryFails) {
            $this
                ->_exceptionHandlerMock
                ->expects($this->once())
                ->method('handle')
                ->with($this->identicalTo($retryError))
                ->willThrowException(new LocalizedException(__('Customer not found')));
            $this->expectException(LocalizedException::class);
        } else {
            $this->_exceptionHandlerMock->expects($this->never())->method('handle');
        }

        $result = $this->_createPaymentService->execute($this->linkedPaymentData());

        $this->assertSame($payment, $result);
    }

    /**
     * @return array
     */
    public static function staleCustomerRetryProvider(): array
    {
        return [
            'retry succeeds' => [false],
            'retry fails' => [true],
        ];
    }

    /**
     * Only a stale customer is retried; any other error must reach the caller unchanged and untried.
     *
     * @dataProvider notRetriedProvider
     * @param array $removeKeys
     * @param int $code
     * @param string $message
     * @return void
     */
    public function testOtherErrorIsRethrownWithoutRetry(array $removeKeys, int $code, string $message): void
    {
        $error = new ApiException('error', $code, [], json_encode(['statusCode' => $code, 'message' => $message]));
        $this
            ->_paymentsApiMock
            ->expects($this->once())
            ->method('create')
            ->willThrowException($error);
        $this->_customerServiceMock->expects($this->never())->method('forgetCustomerId');
        $this
            ->_exceptionHandlerMock
            ->expects($this->once())
            ->method('handle')
            ->with($this->identicalTo($error))
            ->willThrowException(new LocalizedException(__('error')));

        $this->expectException(LocalizedException::class);

        $this->_createPaymentService->execute(array_diff_key($this->linkedPaymentData(), array_flip($removeKeys)));
    }

    /**
     * @return array
     */
    public static function notRetriedProvider(): array
    {
        return [
            'other 404' => [[], 404, 'Payment method not found'],
            'other status' => [[], 400, 'Customer not found'],
            'no customerId' => [['customer_id'], 404, 'Customer not found'],
            'no platform customer' => [['platform_customer_id'], 404, 'Customer not found'],
        ];
    }

    /**
     * @return ApiException
     */
    private function staleCustomerError(): ApiException
    {
        return new ApiException('[404] Not Found', 404, [], json_encode([
            'status' => 'NotFoundError',
            'statusCode' => 404,
            'message' => 'Customer not found',
        ]));
    }

    /**
     * @return array
     */
    private function linkedPaymentData(): array
    {
        return [
            'amount' => 1000,
            'currency' => 'EUR',
            'order_id' => '123456',
            'customer_id' => 'cus_stale',
            'platform_customer_id' => 42,
            'shipping_details' => ['address' => ['country' => 'ES']]
        ];
    }

    /**
     * Test parameter validation
     *
     * @return void
     */
    public function testValidateParamsThrowsExceptionWithMissingParams(): void
    {
        $this->expectException(LocalizedException::class);

        // Call the method without required parameters
        $this->_createPaymentService->execute(
            [
                'amount' => 1000,
                'currency' => 'EUR',
                // Missing order_id
                // Missing customer
            ]
        );
    }

    /**
     * Test API error handling
     *
     * @return void
     */
    public function testExecuteWithApiError(): void
    {
        // Set up test data
        $paymentData = [
            'amount' => 1000,
            'currency' => 'EUR',
            'order_id' => '123456',
            'customer' => ['email' => 'test@example.com'],
            'allowed_payment_methods' => ['card'],
            'transaction_type' => PaymentTransactionType::SALE,
            'shipping_details' => ['address' => ['city' => 'Test City', 'country' => 'ES', 'line1' => 'Test Street 123', 'postal_code' => '12345']]
        ];

        // Configure URL Builder
        $this->_urlBuilderMock->method('getUrl')->willReturnMap(
            [
                ['monei/payment/complete', [], 'https://example.com/monei/payment/complete'],
                ['monei/payment/callback', [], 'https://example.com/monei/payment/callback'],
                ['monei/payment/cancel', [], 'https://example.com/monei/payment/cancel']
            ]
        );

        $apiException = new ApiException('API Error');

        // Mock validation to pass
        $this
            ->_paymentsApiMock
            ->expects($this->once())
            ->method('create')
            ->willThrowException($apiException);

        // Configure exception handler
        $this
            ->_exceptionHandlerMock
            ->expects($this->once())
            ->method('handle')
            ->with($apiException)
            ->willThrowException(new LocalizedException(__('API Error')));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('API Error');

        // Execute the service
        $this->_createPaymentService->execute($paymentData);
    }

    /**
     * Bug: MONEI created the payment, the code that reads the answer fails with a PHP error, and the checkout treats
     * the payment as refused.
     */
    public function testAnUnreadableAnswerIsAnUnknownOutcome(): void
    {
        $this->_paymentsApiMock->method('create')
            ->willThrowException(new \TypeError('Unexpected value in the answer'));

        $this->expectException(OutcomeUnknown::class);
        $this->expectExceptionMessage('An unexpected error occurred. Please try again or contact customer support.');

        $this->_createPaymentService->execute($this->linkedPaymentData());
    }

    /**
     * Bug: the agent create path changes the request of ordinary checkout (the order page redirect, camelCase keys):
     * the configured AUTH is lost, metadata keys stop being snake-cased, or agent fields leak in.
     */
    public function testExecuteKeepsTheRedirectCheckoutRequest(): void
    {
        $this->_moduleConfigMock->method('getTypeOfPayment')->willReturn(TypeOfPayment::TYPE_PRE_AUTHORIZED);
        $this->captureCreateRequest();

        $this->_createPaymentService->execute([
            'amount' => 2550,
            'currency' => 'EUR',
            'orderId' => '000000042',
            'customer' => ['email' => 'buyer@example.com', 'name' => 'Ana López', 'phone' => '+34600000000'],
            'billingDetails' => ['address' => self::ADDRESS],
            'shippingDetails' => ['address' => self::ADDRESS],
            'allowedPaymentMethods' => ['card'],
            'metadata' => ['orderSource' => 'web'],
        ]);

        $this->assertEquals([
            'amount' => 2550,
            'currency' => 'EUR',
            'orderId' => '000000042',
            'callbackUrl' => 'https://shop.example/monei/payment/callback/',
            'completeUrl' => 'https://shop.example/monei/payment/complete/',
            'cancelUrl' => 'https://shop.example/monei/payment/cancel/',
            'allowedPaymentMethods' => ['card'],
            'transactionType' => 'AUTH',
            'customer' => ['email' => 'buyer@example.com', 'name' => 'Ana López', 'phone' => '+34600000000'],
            'billingDetails' => ['address' => self::ADDRESS],
            'shippingDetails' => ['address' => self::ADDRESS],
            'metadata' => ['order_source' => 'web', 'magento_store_id' => '3'],
            'generatePaymentToken' => false,
        ], self::wire($this->sentRequest));
    }

    /**
     * Bug: the agent create path changes the Express request (snake_case keys, a session id, the SALE config).
     */
    public function testExecuteKeepsTheExpressCheckoutRequest(): void
    {
        $this->_moduleConfigMock->method('getTypeOfPayment')->willReturn(TypeOfPayment::TYPE_AUTHORIZED);
        $this->captureCreateRequest();

        $this->_createPaymentService->execute([
            'amount' => 2550,
            'currency' => 'EUR',
            'order_id' => '000000042',
            'shipping_details' => ['address' => self::ADDRESS],
            'allowed_payment_methods' => ['applePay'],
            'session_id' => 'sess_express',
        ]);

        $this->assertEquals([
            'amount' => 2550,
            'currency' => 'EUR',
            'orderId' => '000000042',
            'callbackUrl' => 'https://shop.example/monei/payment/callback/',
            'completeUrl' => 'https://shop.example/monei/payment/complete/',
            'cancelUrl' => 'https://shop.example/monei/payment/cancel/',
            'sessionId' => 'sess_express',
            'allowedPaymentMethods' => ['applePay'],
            'shippingDetails' => ['address' => self::ADDRESS],
            'metadata' => ['magento_store_id' => '3'],
            'generatePaymentToken' => false,
        ], self::wire($this->sentRequest));
    }

    /**
     * Bug: a payment goes on without the check of the API key format, or its error does not name the problem.
     */
    public function testAPaymentWithAWrongApiKeyFormatStopsWithAClearText(): void
    {
        $service = $this->serviceWithAWrongApiKeyFormat();

        try {
            $service->execute([
                'amount' => 2550,
                'currency' => 'EUR',
                'order_id' => '000000042',
                'shipping_details' => ['address' => self::ADDRESS],
            ]);
            $this->fail('The payment was created with a wrong API key format.');
        } catch (LocalizedException $e) {
            $this->assertNotInstanceOf(OutcomeUnknown::class, $e, 'Nothing was sent to MONEI.');
            $log = implode("\n", $this->logLines);
            foreach ([$e->getMessage(), $log] as $text) {
                $this->assertStringContainsString('The MONEI API key has a character that is not allowed', $text);
                $this->assertStringNotContainsString('FIRSTHALF', $text);
                $this->assertStringNotContainsString('SECONDHALF', $text);
            }
        }
    }

    /**
     * Bug: the API key format check lets a wrong key through, or its error has more than the text for the merchant.
     */
    public function testAnAgentPaymentWithAWrongApiKeyFormatStops(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 ignores SensitiveParameter.');
        }
        $service = $this->serviceWithAWrongApiKeyFormat();
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

        try {
            $service->submitAgentPayment($this->agentPaymentData());
            $this->fail('The payment was created with a wrong API key format.');
        } catch (LocalizedException $e) {
            $arguments = [];
            $trace = $e->getTrace();
            array_walk_recursive($trace, function ($value) use (&$arguments): void {
                $arguments[] = is_string($value) ? $value : '';
            });
            $arguments = implode("\n", $arguments);
            // The order ID of the payment data: the trace has its arguments.
            $this->assertStringContainsString('000000042', $arguments);
            $this->assertStringNotContainsString('FIRSTHALF', $arguments);
            $this->assertStringNotContainsString('SECONDHALF', $arguments);
            $this->assertNull($e->getPrevious());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }
    }

    /**
     * Get the service over a real MoneiApiClient, in a store whose API key has a wrong format
     *
     * @return CreatePayment
     */
    private function serviceWithAWrongApiKeyFormat(): CreatePayment
    {
        $this->setUpPaymentMethodsFakes();
        $this->config['default/0/payment/monei/test_api_key'] = "pk_test_FIRSTHALF\nSECONDHALF";

        return new CreatePayment(
            $this->recordingLogger(),
            new ApiExceptionHandler($this->recordingLogger()),
            $this->moneiApiClient(),
            $this->_moduleConfigMock,
            $this->_urlBuilderMock,
            $this->_customerServiceMock,
            $this->currentStoreManager()
        );
    }

    /**
     * Contract item 4 and order rule 4. Bugs: MONEI's identity check fails on `agent_checkout_id`, an agent order
     * only authorizes under the store's pre-authorize setting, the card token fails its session binding, or MONEI
     * recovers the payment on another method.
     */
    public function testAnAgentCardPaymentIsASaleWithTheAgentMetadata(): void
    {
        $this->_moduleConfigMock->method('getTypeOfPayment')->willReturn(TypeOfPayment::TYPE_PRE_AUTHORIZED);
        $this->captureCreateRequest();

        $payment = $this->_createPaymentService->submitAgentPayment($this->agentPaymentData() + [
            'allowed_payment_methods' => ['card'],
            'session_id' => 'ucp_7f3a',
        ]);

        $this->assertSame('pay_1', $payment->getId());
        $this->assertEquals([
            'amount' => 2550,
            'currency' => 'EUR',
            'orderId' => '000000042',
            'callbackUrl' => 'https://shop.example/monei/payment/callback/',
            'completeUrl' => 'https://shop.example/monei/payment/complete/',
            'cancelUrl' => 'https://shop.example/monei/payment/cancel/',
            'sessionId' => 'ucp_7f3a',
            'generatePaymentToken' => false,
            'allowedPaymentMethods' => ['card'],
            'transactionType' => 'SALE',
            'autoRecover' => false,
            'customer' => ['name' => 'Ana López', 'email' => 'buyer@example.com', 'phone' => '+34600000000'],
            'shippingDetails' => ['address' => self::ADDRESS],
            'metadata' => [
                'agentCheckoutId' => 'ucs_0123456789abcdef0123456789abcdef',
                'attempt' => 2,
                'magento_store_id' => '3',
            ],
        ], self::wire($this->sentRequest));
        // assertEquals above would accept `attempt` as "2"; MONEI's checkout match needs the request's integer.
        $this->assertSame(2, self::wire($this->sentRequest)['metadata']['attempt']);
    }

    /**
     * Contract "Payment callback rules": the order code maps a create error by its HTTP status and MONEI's error
     * body. Bug: the error handler turns the refusal into a message, so a final 400 looks like a lost response.
     */
    public function testAnAgentCreateErrorReachesTheCallerWithItsStatusAndBody(): void
    {
        $body = '{"status":"BadRequestError","statusCode":400,"message":"Invalid amount"}';
        $error = new ApiException('[400] Bad Request', 400, [], $body);
        $this->_urlBuilderMock->method('getUrl')->willReturn('https://shop.example/x/');
        $this->_paymentsApiMock->expects($this->once())->method('create')->willThrowException($error);
        $this->_exceptionHandlerMock->expects($this->never())->method('handle');

        try {
            $this->_createPaymentService->submitAgentPayment($this->agentPaymentData() + ['session_id' => 'ucp_7f3a']);
            $this->fail('The create error did not reach the caller.');
        } catch (ApiException $caught) {
            $this->assertSame($error, $caught);
            $this->assertSame(400, $caught->getCode());
            $this->assertSame($body, $caught->getResponseBody());
        }
    }

    /**
     * @return array
     */
    private function agentPaymentData(): array
    {
        return [
            'amount' => 2550,
            'currency' => 'EUR',
            'order_id' => '000000042',
            'customer' => ['name' => 'Ana López', 'email' => 'buyer@example.com', 'phone' => '+34600000000'],
            'shipping_details' => ['address' => self::ADDRESS],
            'metadata' => ['agentCheckoutId' => 'ucs_0123456789abcdef0123456789abcdef', 'attempt' => 2],
        ];
    }

    /**
     * Expect one create call and keep its request in `sentRequest`
     *
     * @return void
     */
    private function captureCreateRequest(): void
    {
        $this->_urlBuilderMock->method('getUrl')
            ->willReturnCallback(fn (string $route) => 'https://shop.example/' . $route . '/');
        $this->_paymentsApiMock->expects($this->once())->method('create')
            ->willReturnCallback(function (CreatePaymentRequest $request) {
                $this->sentRequest = $request;
                return new MoneiPayment(['id' => 'pay_1']);
            });
    }

    /**
     * @param CreatePaymentRequest $request
     * @return array The request as MONEI receives it
     */
    private static function wire(CreatePaymentRequest $request): array
    {
        return json_decode(json_encode(ObjectSerializer::sanitizeForSerialization($request)), true);
    }

    /**
     * Bug: a payment whose answer has no livemode is stored as a test payment, so the live order's signed callbacks
     * are refused. Bug: a test mode left from an earlier payment of the quote lets that test payment's signed
     * callback pay the live order. With no mode stored, the callback falls back to the store's mode.
     */
    public function testAPaymentWithoutLivemodeClearsTheStoredMode(): void
    {
        $paymentInfo = $this->createMock(InfoInterface::class);
        $paymentInfo->expects($this->never())->method('setAdditionalInformation');
        $paymentInfo->expects($this->once())->method('unsAdditionalInformation')->with('monei_payment_mode');

        CreatePayment::storePaymentMode(new MoneiPayment(['id' => 'pay_1']), $paymentInfo);
    }
}
