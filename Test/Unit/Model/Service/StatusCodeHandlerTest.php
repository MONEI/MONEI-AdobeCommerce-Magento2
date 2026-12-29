<?php

/**
 * Test case for StatusCodeHandler.
 *
 * @category  Monei
 * @package   Monei\MoneiPayment
 * @author    Monei <info@monei.com>
 * @copyright 2023 Monei
 * @license   https://opensource.org/license/mit/ MIT License
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Model\Service;

use Monei\MoneiPayment\Model\Data\PaymentDTO;
use Monei\MoneiPayment\Model\Service\StatusCodeHandler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Test case for StatusCodeHandler.
 */
class StatusCodeHandlerTest extends TestCase
{
    /**
     * @var StatusCodeHandler
     */
    private $statusCodeHandler;

    /**
     * Set up test environment
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->statusCodeHandler = new StatusCodeHandler();
    }

    /**
     * Test getStatusMessage method with valid status code
     *
     * @return void
     */
    public function testGetStatusMessageWithValidCode(): void
    {
        $statusCode = 'E000';
        $result = $this->statusCodeHandler->getStatusMessage($statusCode);

        $this->assertEquals('Transaction approved', (string) $result);
    }

    /**
     * Test getStatusMessage method with invalid status code
     *
     * @return void
     */
    public function testGetStatusMessageWithInvalidCode(): void
    {
        $statusCode = 'EABC';
        $result = $this->statusCodeHandler->getStatusMessage($statusCode);

        $this->assertEquals('Unknown status code: EABC', (string) $result);
    }

    /**
     * Test isSuccessCode method with success code
     *
     * @return void
     */
    public function testIsSuccessCodeWithE000(): void
    {
        $this->assertTrue($this->statusCodeHandler->isSuccessCode('E000'));
    }

    /**
     * Test isSuccessCode method with error code
     *
     * @return void
     */
    public function testIsSuccessCodeWithErrorCode(): void
    {
        $this->assertFalse($this->statusCodeHandler->isSuccessCode('E999'));
    }

    /**
     * Test isSuccessCode method with null
     *
     * @return void
     */
    public function testIsSuccessCodeWithNull(): void
    {
        $this->assertFalse($this->statusCodeHandler->isSuccessCode(null));
    }

    /**
     * Test isErrorCode method with error code
     *
     * @return void
     */
    public function testIsErrorCodeWithErrorCode(): void
    {
        $this->assertTrue($this->statusCodeHandler->isErrorCode('E999'));
    }

    /**
     * Test isErrorCode method with success code
     *
     * @return void
     */
    public function testIsErrorCodeWithSuccessCode(): void
    {
        $this->assertFalse($this->statusCodeHandler->isErrorCode('E000'));
    }

    /**
     * Test isErrorCode method with null
     *
     * @return void
     */
    public function testIsErrorCodeWithNull(): void
    {
        $this->assertFalse($this->statusCodeHandler->isErrorCode(null));
    }

    /**
     * Bug: a status code of MONEI is not in the module's list, and the buyer reads "Unknown status code: E004".
     */
    public function testEveryDocumentedStatusCodeHasAText(): void
    {
        // https://docs.monei.com/apis/rest/ (payments, status codes)
        $documented = 'E000 E001 E002 E003 E004 E101 E102 E103 E104 E105 E106 E150 E151 E152 E153 E154 E155 E156 '
            . 'E200 E201 E202 E203 E204 E205 E206 E207 E208 E209 E210 E211 E212 E213 E214 E215 E216 E217 '
            . 'E218 E219 E220 E221 E222 E223 E224 E225 E226 E227 E228 E229 E230 E231 E232 E300 E301 E302 '
            . 'E303 E304 E305 E306 E307 E308 E309 E310 E311 E312 E400 E401 E402 E500 E501 E502 E503 E504 '
            . 'E505 E506 E507 E508 E509 E510 E511 E512 E513 E514 E515 E516 E517 E518 E519 E600 E601 E620 '
            . 'E621 E640 E641 E642 E643 E644 E645 E646 E647 E648 E649 E650 E651 E652 E653 E680 E681 E700 '
            . 'E701 E702 E703 E704 E999';

        $missing = array_diff(explode(' ', $documented), array_keys($this->statusCodeHandler->getAllStatusCodes()));

        $this->assertSame([], array_values($missing));
        $this->assertSame('Transaction expired', (string) $this->statusCodeHandler->getStatusMessage('E004'));
    }

    /**
     * Bug: a new status code has no translation, and the buyer reads an English error in a shop of another language.
     */
    public function testEveryStatusCodeTextIsTranslatedInEveryLanguage(): void
    {
        $files = array_diff(glob(__DIR__ . '/../../../../i18n/*.csv'), glob(__DIR__ . '/../../../../i18n/en_US.csv'));
        $this->assertCount(13, $files);

        $missing = [];
        foreach ($files as $file) {
            $translated = array_column(array_map('str_getcsv', file($file)), 0);
            foreach ($this->statusCodeHandler->getAllStatusCodes() as $code => $text) {
                if (!in_array((string) $text, $translated, true)) {
                    $missing[] = basename($file) . ' ' . $code;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    /**
     * Test getStatusCodesByCategory method
     *
     * @return void
     */
    public function testGetStatusCodesByCategory(): void
    {
        $result = $this->statusCodeHandler->getStatusCodesByCategory();

        $this->assertIsArray($result);
        $this->assertArrayHasKey('general', $result);
        $this->assertArrayHasKey('configuration', $result);
        $this->assertArrayHasKey('transaction', $result);
        $this->assertArrayHasKey('security', $result);
        $this->assertArrayHasKey('card', $result);
        $this->assertArrayHasKey('digital_wallets', $result);
        $this->assertArrayHasKey('alternative_methods', $result);

        // Check general category contains success code
        $this->assertArrayHasKey('E000', $result['general']);
    }

    /**
     * Data provider for extractStatusCodeFromData test
     *
     * @return array
     */
    public function extractStatusCodeDataProvider(): array
    {
        return [
            'direct_status_code' => [
                ['statusCode' => 'E000'],
                'E000'
            ],
            'snake_case_status_code' => [
                ['status_code' => 'E101'],
                'E101'
            ],
            'in_response_array' => [
                ['response' => ['statusCode' => 'E201']],
                'E201'
            ],
            'not_found' => [
                ['other_data' => 'value'],
                null
            ]
        ];
    }

    /**
     * Test extractStatusCodeFromData method
     *
     * @param array $data Input data
     * @param string|null $expected Expected result
     * @return void
     * @dataProvider extractStatusCodeDataProvider
     */
    public function testExtractStatusCodeFromData(array $data, ?string $expected): void
    {
        $result = $this->statusCodeHandler->extractStatusCodeFromData($data);
        $this->assertEquals($expected, $result);
    }

    /**
     * Test extractStatusCodeFromData with original_payment object
     *
     * @return void
     */
    public function testExtractStatusCodeFromOriginalPayment(): void
    {
        // Create a mock for PaymentDTO
        $paymentDtoMock = $this->createMock(PaymentDTO::class);
        $paymentDtoMock->method('getStatusCode')->willReturn('E301');

        $data = ['original_payment' => $paymentDtoMock];

        $result = $this->statusCodeHandler->extractStatusCodeFromData($data);
        $this->assertEquals('E301', $result);
    }

    /**
     * Data provider for extractStatusMessageFromData test
     *
     * @return array
     */
    public function extractStatusMessageDataProvider(): array
    {
        return [
            'direct_status_message' => [
                ['statusMessage' => 'Transaction approved'],
                'Transaction approved'
            ],
            'snake_case_status_message' => [
                ['status_message' => 'Authentication failed'],
                'Authentication failed'
            ],
            'in_response_array' => [
                ['response' => ['statusMessage' => 'Card declined']],
                'Card declined'
            ],
            'not_found' => [
                ['other_data' => 'value'],
                null
            ]
        ];
    }

    /**
     * Test extractStatusMessageFromData method
     *
     * @param array $data Input data
     * @param string|null $expected Expected result
     * @return void
     * @dataProvider extractStatusMessageDataProvider
     */
    public function testExtractStatusMessageFromData(array $data, ?string $expected): void
    {
        $result = $this->statusCodeHandler->extractStatusMessageFromData($data);
        $this->assertEquals($expected, $result);
    }
}
