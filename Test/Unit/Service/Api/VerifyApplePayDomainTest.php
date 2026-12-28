<?php

/**
 * Test for the VerifyApplePayDomain API service
 *
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Api;

use Magento\Framework\Exception\LocalizedException;
use Monei\Api\ApplePayDomainApi;
use Monei\Model\InlineObject;
use Monei\Model\RegisterApplePayDomainRequest;
use Monei\MoneiPayment\Service\Api\ApiExceptionHandler;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Api\VerifyApplePayDomain;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Test\Unit\Fake\PaymentMethodsFakes;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\MoneiClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Test for VerifyApplePayDomain API service
 *
 * php version 8.1
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */
class VerifyApplePayDomainTest extends TestCase
{
    use PaymentMethodsFakes;

    /**
     * VerifyApplePayDomain service instance
     *
     * @var VerifyApplePayDomain
     */
    private VerifyApplePayDomain $_verifyApplePayDomainService;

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
     * ApplePayDomainApi mock
     *
     * @var ApplePayDomainApi|MockObject
     */
    private ApplePayDomainApi $_applePayDomainApiMock;

    /**
     * Set up the test environment
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->_loggerMock = $this->createMock(Logger::class);
        $this->_exceptionHandlerMock = $this->createMock(ApiExceptionHandler::class);

        // Create mock for ApplePayDomainApi
        $this->_applePayDomainApiMock = $this->createMock(ApplePayDomainApi::class);

        // Create mock for MoneiClient with applePayDomain property
        $this->_moneiClientMock = $this->createMock(MoneiClient::class);
        // Set up the applePayDomain property to provide access to the ApplePayDomainApi
        $this->_moneiClientMock->applePayDomain = $this->_applePayDomainApiMock;

        // Create API client mock that returns our MoneiClient mock
        $this->_apiClientMock = $this->createMock(MoneiApiClient::class);
        $this->_apiClientMock->method('getMoneiSdk')->willReturn($this->_moneiClientMock);
        $this->_apiClientMock->method('convertResponseToArray')->willReturn(['status' => 'verified']);

        $this->_verifyApplePayDomainService = new VerifyApplePayDomain(
            $this->_loggerMock,
            $this->_exceptionHandlerMock,
            $this->_apiClientMock
        );
    }

    /**
     * Test execute with valid domain
     *
     * @return void
     */
    public function testExecuteWithValidDomain(): void
    {
        $domain = 'example.com';
        $storeId = 1;

        // Create a mock response
        $responseMock = $this->getMockBuilder(InlineObject::class)
            ->disableOriginalConstructor()
            ->addMethods(['getStatus', 'getDomainName'])
            ->getMock();
        $responseMock->method('getStatus')->willReturn('verified');
        $responseMock->method('getDomainName')->willReturn($domain);

        // Configure ApplePayDomainApi to return the mock response
        $this
            ->_applePayDomainApiMock
            ->expects($this->once())
            ->method('register')
            ->willReturn($responseMock);

        // Verify the SDK was called with the correct store ID
        $this
            ->_apiClientMock
            ->expects($this->once())
            ->method('getMoneiSdk')
            ->with($this->equalTo($storeId))
            ->willReturn($this->_moneiClientMock);

        // Execute the service
        $result = $this->_verifyApplePayDomainService->execute($domain, $storeId);

        // Verify the result
        $this->assertSame($responseMock, $result);
        $this->assertEquals('verified', $result->getStatus());
        $this->assertEquals($domain, $result->getDomainName());
    }

    /**
     * Test execute with empty domain
     *
     * @return void
     */
    public function testExecuteWithEmptyDomain(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Domain is required for Apple Pay verification');

        $this->_verifyApplePayDomainService->execute('');
    }

    /**
     * Bug: the call has the 35 s limit of the SDK, so a settings save hangs in an outage; or a domain that MONEI
     * refuses is logged as registered.
     *
     * @return void
     */
    public function testARefusedDomainFailsWithinTheShortLimits(): void
    {
        $this->setUpPaymentMethodsFakes();
        $this->monei->append(new Response(400, [], '{"message":"domain refused"}'));
        $service = new VerifyApplePayDomain(
            $this->_loggerMock,
            new ApiExceptionHandler($this->_loggerMock),
            $this->moneiApiClient()
        );

        try {
            $service->execute('shop.example', 1);
            $this->fail('The refused domain counts as registered.');
        } catch (LocalizedException $e) {
            $options = $this->monei->getLastOptions();
            $this->assertSame([5, 3], [$options['timeout'], $options['connect_timeout']]);
        }
    }

    /**
     * Test that default null storeId works correctly
     *
     * @return void
     */
    public function testExecuteWithDefaultStoreId(): void
    {
        $domain = 'example.com';

        // Create a mock response
        $responseMock = $this->getMockBuilder(InlineObject::class)
            ->disableOriginalConstructor()
            ->addMethods(['getStatus', 'getDomainName'])
            ->getMock();
        $responseMock->method('getStatus')->willReturn('verified');
        $responseMock->method('getDomainName')->willReturn($domain);

        // Configure ApplePayDomainApi to return the mock response
        $this
            ->_applePayDomainApiMock
            ->method('register')
            ->willReturn($responseMock);

        // Verify the SDK was called with null store ID
        $this
            ->_apiClientMock
            ->expects($this->once())
            ->method('getMoneiSdk')
            ->with($this->equalTo(null))
            ->willReturn($this->_moneiClientMock);

        // Execute the service with default null storeId
        $result = $this->_verifyApplePayDomainService->execute($domain);

        $this->assertSame($responseMock, $result);
    }
}
