<?php

/**
 * Test for CheckoutConfigProvider model
 *
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Model;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\MoneiPayment\Helper\PaymentMethod;
use Monei\MoneiPayment\Model\CheckoutConfigProvider;
use Monei\MoneiPayment\Model\Config\AllMoneiPaymentModuleConfig;
use Monei\MoneiPayment\Model\Config\MoneiBizumPaymentModuleConfig;
use Monei\MoneiPayment\Model\Config\MoneiCardPaymentModuleConfig;
use Monei\MoneiPayment\Model\Config\MoneiGoogleApplePaymentModuleConfig;
use Monei\MoneiPayment\Model\Config\MoneiPaymentModuleConfig;
use Monei\MoneiPayment\Model\Config\MoneiPaypalPaymentModuleConfig;
use Monei\MoneiPayment\Service\Shared\ApplePayAvailability;
use Monei\MoneiPayment\Service\Shared\GooglePayAvailability;
use Monei\MoneiPayment\Test\Unit\Fake\PaymentMethodsFakes;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for CheckoutConfigProvider model
 */
class CheckoutConfigProviderTest extends TestCase
{
    use PaymentMethodsFakes;

    private const DEFAULT_ICONS = [
        'visa',
        'mastercard',
        'amex',
        'discover',
        'diners',
        'jcb',
        'unionpay',
        'maestro',
        'default',
    ];

    protected function setUp(): void
    {
        $this->setUpPaymentMethodsFakes();
        $this->config['default/0/payment/monei/test_account_id'] = 'acc_a';
        $this->config['default/0/general/locale/code'] = 'es_ES';
    }

    /**
     * The checkout config is serialized into window.checkoutConfig and served to every shopper. The secret API key
     * must never appear in it, at any depth, under any key name: only a boolean "is it configured" flag.
     */
    public function testTheConfigHasTheAccountAndNeverTheApiKey(): void
    {
        $this->config['default/0/payment/monei_card/active'] = '1';
        $this->monei->append(self::methodList('card'));

        $config = $this->configProvider()->getConfig();

        $this->assertSame('acc_a', $config['payment']['monei_card']['accountId']);
        $this->assertSame(
            'https://shop.example/monei/payment/redirect',
            $config['payment']['monei']['redirectUrl']
        );
        $this->assertTrue($config['moneiApiKeyIsSet']);
        $this->assertStringNotContainsString('pk_test_a', json_encode($config));
    }

    /**
     * Bug: the config always has an empty list and the default brands.
     */
    public function testAGoodAnswerGivesTheMethodsAndTheCardBrands(): void
    {
        $this->config['default/0/payment/monei_google_apple/active'] = '1';
        $this->monei->append(new Response(
            200,
            [],
            '{"paymentMethods":["card","googlePay"],"metadata":{"card":{"brands":["VISA"]}}}'
        ));

        $config = $this->configProvider()->getConfig();

        $wallets = $config['payment']['monei_google_apple'];
        $this->assertSame(['card', 'googlePay'], $wallets['availablePaymentMethods']);
        $this->assertSame([true, false], [$wallets['isEnabledGooglePay'], $wallets['isEnabledApplePay']]);
        $this->assertSame(['visa', 'default'], array_keys($config['payment']['monei_card']['icons']));
        $this->assertSame(['visa', 'default'], array_keys($config['vault']['monei_cc_vault']['icons']));
        $this->assertSame(
            ['visa' => 'visa', 'Visa' => 'visa', 'VISA' => 'visa', 'default' => 'default'],
            $config['vault']['monei_cc_vault']['card_icons']
        );
        $this->assertCount(1, $this->moneiKeys);
    }

    /**
     * Bug: the cart and the checkout render empty in an outage, or wait for several timeouts.
     */
    public function testAnOutageTurnsGooglePayOffAndKeepsTheDefaultCardIcons(): void
    {
        $this->config['default/0/payment/monei_google_apple/active'] = '1';
        $this->monei->append(self::timeout());

        $config = $this->configProvider()->getConfig();

        $wallets = $config['payment']['monei_google_apple'];
        $this->assertSame([], $wallets['availablePaymentMethods']);
        $this->assertSame([false, false], [$wallets['isEnabledGooglePay'], $wallets['isEnabledApplePay']]);
        $this->assertSame(self::DEFAULT_ICONS, array_keys($config['payment']['monei_card']['icons']));
        $this->assertCount(1, $this->moneiKeys);
    }

    /**
     * Bug: a shop that does not use MONEI waits for MONEI.
     */
    public function testNoRequestWhenNoMoneiMethodIsOn(): void
    {
        $config = $this->configProvider()->getConfig();

        $this->assertFalse($config['moneiPaymentIsEnabled']);
        $this->assertSame([], $this->moneiKeys);
    }

    /**
     * Bug: a page that only builds the objects waits for MONEI.
     */
    public function testTheConstructorsSendNoRequest(): void
    {
        $this->config['default/0/payment/monei_google_apple/active'] = '1';

        $this->configProvider();

        $this->assertSame([], $this->moneiKeys);
    }

    /**
     * Get the provider as a new page request has it
     *
     * @return CheckoutConfigProvider
     */
    private function configProvider(): CheckoutConfigProvider
    {
        $scopeConfig = $this->fakeScopeConfig();
        $moneiConfig = new MoneiPaymentModuleConfig($scopeConfig);
        $cardConfig = new MoneiCardPaymentModuleConfig($scopeConfig);
        $walletConfig = new MoneiGoogleApplePaymentModuleConfig($scopeConfig);
        $bizumConfig = new MoneiBizumPaymentModuleConfig($scopeConfig);
        $paypalConfig = new MoneiPaypalPaymentModuleConfig($scopeConfig);
        $availablePaymentMethods = $this->availablePaymentMethods();

        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(fn ($path) => 'https://shop.example/' . $path);
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn($this->currentStore);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new CheckoutConfigProvider(
            $urlBuilder,
            new AllMoneiPaymentModuleConfig($moneiConfig, $cardConfig, $bizumConfig, $walletConfig, $paypalConfig),
            $moneiConfig,
            $cardConfig,
            $walletConfig,
            $bizumConfig,
            $paypalConfig,
            new GooglePayAvailability($walletConfig, $availablePaymentMethods),
            new ApplePayAvailability($walletConfig, $availablePaymentMethods),
            $storeManager,
            new PaymentMethod(
                $this->createMock(RequestInterface::class),
                $this->createMock(Repository::class),
                $scopeConfig,
                $storeManager,
                $this->createMock(ThemeProviderInterface::class),
                $this->createMock(Emulation::class)
            ),
            $availablePaymentMethods
        );
    }
}
