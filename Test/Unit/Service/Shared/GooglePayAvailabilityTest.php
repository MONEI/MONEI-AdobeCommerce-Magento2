<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Shared;

use Monei\MoneiPayment\Model\Config\MoneiGoogleApplePaymentModuleConfig;
use Monei\MoneiPayment\Service\Shared\GooglePayAvailability;
use Monei\MoneiPayment\Test\Unit\Fake\PaymentMethodsFakes;
use PHPUnit\Framework\TestCase;

/**
 * Test class for GooglePayAvailability service.
 */
class GooglePayAvailabilityTest extends TestCase
{
    use PaymentMethodsFakes;

    protected function setUp(): void
    {
        $this->setUpPaymentMethodsFakes();
        $this->config['default/0/payment/monei_google_apple/active'] = '1';
    }

    public function testItIsAvailableWhenItIsOnInMonei(): void
    {
        $this->monei->append(self::methodList('card', 'googlePay'));

        $this->assertTrue($this->isAvailable());
    }

    /**
     * Bug: the button shows because the other wallet of the same Magento method is on.
     */
    public function testItIsNotAvailableWhenOnlyTheOtherWalletIsOnInMonei(): void
    {
        $this->monei->append(self::methodList('card', 'applePay'));

        $this->assertFalse($this->isAvailable());
    }

    /**
     * Bug: a shop with the method off shows the button, or waits for MONEI.
     */
    public function testItIsNotAvailableAndSendsNoRequestWhenTheMethodIsOffInMagento(): void
    {
        $this->config['default/0/payment/monei_google_apple/active'] = '0';
        $this->monei->append(self::methodList('googlePay'));

        $this->assertFalse($this->isAvailable());
        $this->assertSame([], $this->moneiKeys);
    }

    private function isAvailable(): bool
    {
        $service = new GooglePayAvailability(
            new MoneiGoogleApplePaymentModuleConfig($this->fakeScopeConfig()),
            $this->availablePaymentMethods()
        );

        return $service->execute();
    }
}
