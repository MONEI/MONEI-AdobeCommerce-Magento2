<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Block\Info;

use Magento\Framework\View\Element\Template\Context;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment as OrderPayment;
use Monei\Api\PaymentsApi;
use Monei\Model\Payment;
use Monei\Model\PaymentPaymentMethod;
use Monei\Model\PaymentPaymentMethodCard;
use Monei\MoneiClient;
use Monei\MoneiPayment\Api\Helper\PaymentMethodFormatterInterface;
use Monei\MoneiPayment\Block\Info\Monei;
use Monei\MoneiPayment\Service\Api\ApiExceptionHandler;
use Monei\MoneiPayment\Service\Api\FetchedPayments;
use Monei\MoneiPayment\Service\Api\GetPayment;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Logger;
use PHPUnit\Framework\TestCase;

class MoneiTest extends TestCase
{
    /**
     * Bug: the admin order page read the payment with the API key of the default store. For a store with its own key,
     * a paid order showed "Payment details will be available after payment confirmation".
     */
    public function testThePaymentIsReadWithTheApiKeyOfTheOrdersStore(): void
    {
        $card = new PaymentPaymentMethodCard(['last4' => '4242']);
        $paymentsApi = $this->createMock(PaymentsApi::class);
        $paymentsApi->method('get')->with('pay_1')->willReturn(new Payment([
            'id' => 'pay_1',
            'payment_method' => new PaymentPaymentMethod(['method' => 'card', 'card' => $card]),
        ]));
        $storeSdk = $this->createMock(MoneiClient::class);
        $storeSdk->payments = $paymentsApi;
        $apiClient = $this->createMock(MoneiApiClient::class);
        $apiClient->method('getMoneiSdk')->willReturnCallback(function (?int $storeId) use ($storeSdk) {
            return $storeId === 7 ? $storeSdk : throw new \RuntimeException('Not the key of the order store');
        });
        $logger = $this->createMock(Logger::class);
        $getPayment = new GetPayment($logger, new ApiExceptionHandler($logger), $apiClient, new FetchedPayments());

        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn('7');
        $orderPayment = $this->createMock(OrderPayment::class);
        $orderPayment->method('getOrder')->willReturn($order);
        $orderPayment->method('getAdditionalInformation')->with('monei_payment_id')->willReturn('pay_1');
        $block = new Monei(
            $getPayment,
            $this->createMock(Context::class),
            $logger,
            $this->createMock(PaymentMethodFormatterInterface::class),
            ['info' => $orderPayment]
        );

        $info = $block->getPaymentInfo();

        $this->assertSame('pay_1', $info['id'] ?? null);
        $this->assertSame('4242', $info['last4'] ?? null);
    }
}
