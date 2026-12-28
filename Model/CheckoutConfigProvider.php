<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Model;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Api\Config\AllMoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Config\MoneiBizumPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Config\MoneiCardPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Config\MoneiGoogleApplePaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Config\MoneiPaypalPaymentModuleConfigInterface;
use Monei\MoneiPayment\Helper\PaymentMethod;
use Monei\MoneiPayment\Model\Config\Source\Mode;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Model\Payment\Status;
use Monei\MoneiPayment\Service\Shared\ApplePayAvailability;
use Monei\MoneiPayment\Service\Shared\AvailablePaymentMethods;
use Monei\MoneiPayment\Service\Shared\GooglePayAvailability;

/**
 * Provides config data for payment.
 */
class CheckoutConfigProvider implements ConfigProviderInterface
{
    /** The icons that show when the card brands of the MONEI account are not known */
    private const DEFAULT_CARD_BRANDS = [
        'visa',
        'mastercard',
        'amex',
        'discover',
        'diners',
        'jcb',
        'unionpay',
        'maestro',
    ];

    /**
     * URL builder interface for creating URLs.
     *
     * @var UrlInterface
     */
    private UrlInterface $urlBuilder;

    /**
     * Configuration settings for the main Monei payment methods.
     *
     * @var MoneiPaymentModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moneiPaymentConfig;

    /**
     * Configuration settings specific to Monei card payments.
     *
     * @var MoneiCardPaymentModuleConfigInterface
     */
    private MoneiCardPaymentModuleConfigInterface $moneiCardPaymentConfig;

    /**
     * Configuration settings for Google Pay and Apple Pay payment methods.
     *
     * @var MoneiGoogleApplePaymentModuleConfigInterface
     */
    private MoneiGoogleApplePaymentModuleConfigInterface $moneiGoogleApplePaymentConfig;

    /**
     * Configuration settings specific to Bizum payment method.
     *
     * @var MoneiBizumPaymentModuleConfigInterface
     */
    private MoneiBizumPaymentModuleConfigInterface $moneiBizumPaymentModuleConfig;

    /**
     * Configuration settings specific to PayPal payment method.
     *
     * @var MoneiPaypalPaymentModuleConfigInterface
     */
    private MoneiPaypalPaymentModuleConfigInterface $moneiPaypalPaymentModuleConfig;

    /**
     * Interface for accessing store-related information.
     *
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * All Monei payment configurations.
     *
     * @var AllMoneiPaymentModuleConfigInterface
     */
    private AllMoneiPaymentModuleConfigInterface $allMoneiPaymentModuleConfig;

    /**
     * Google Pay availability checker.
     *
     * @var GooglePayAvailability
     */
    private GooglePayAvailability $googlePayAvailability;

    /**
     * Apple Pay availability checker.
     *
     * @var ApplePayAvailability
     */
    private ApplePayAvailability $applePayAvailability;

    /**
     * Payment method helper for icons and formatting.
     *
     * @var PaymentMethod
     */
    private PaymentMethod $paymentMethodHelper;

    /**
     * The payment methods and card brands that are on in MONEI.
     *
     * @var AvailablePaymentMethods
     */
    private AvailablePaymentMethods $availablePaymentMethods;

    /**
     * Constructor.
     *
     * @param UrlInterface $urlBuilder
     * @param AllMoneiPaymentModuleConfigInterface $allMoneiPaymentModuleConfig
     * @param MoneiPaymentModuleConfigInterface $moneiPaymentConfig
     * @param MoneiCardPaymentModuleConfigInterface $moneiCardPaymentConfig
     * @param MoneiGoogleApplePaymentModuleConfigInterface $moneiGoogleApplePaymentConfig
     * @param MoneiBizumPaymentModuleConfigInterface $moneiBizumPaymentModuleConfig
     * @param MoneiPaypalPaymentModuleConfigInterface $moneiPaypalPaymentModuleConfig
     * @param GooglePayAvailability $googlePayAvailability
     * @param ApplePayAvailability $applePayAvailability
     * @param StoreManagerInterface $storeManager
     * @param PaymentMethod $paymentMethodHelper
     * @param AvailablePaymentMethods $availablePaymentMethods
     */
    public function __construct(
        UrlInterface $urlBuilder,
        AllMoneiPaymentModuleConfigInterface $allMoneiPaymentModuleConfig,
        MoneiPaymentModuleConfigInterface $moneiPaymentConfig,
        MoneiCardPaymentModuleConfigInterface $moneiCardPaymentConfig,
        MoneiGoogleApplePaymentModuleConfigInterface $moneiGoogleApplePaymentConfig,
        MoneiBizumPaymentModuleConfigInterface $moneiBizumPaymentModuleConfig,
        MoneiPaypalPaymentModuleConfigInterface $moneiPaypalPaymentModuleConfig,
        GooglePayAvailability $googlePayAvailability,
        ApplePayAvailability $applePayAvailability,
        StoreManagerInterface $storeManager,
        PaymentMethod $paymentMethodHelper,
        AvailablePaymentMethods $availablePaymentMethods
    ) {
        $this->allMoneiPaymentModuleConfig = $allMoneiPaymentModuleConfig;
        $this->moneiGoogleApplePaymentConfig = $moneiGoogleApplePaymentConfig;
        $this->moneiBizumPaymentModuleConfig = $moneiBizumPaymentModuleConfig;
        $this->moneiCardPaymentConfig = $moneiCardPaymentConfig;
        $this->moneiPaypalPaymentModuleConfig = $moneiPaypalPaymentModuleConfig;
        $this->googlePayAvailability = $googlePayAvailability;
        $this->applePayAvailability = $applePayAvailability;
        $this->moneiPaymentConfig = $moneiPaymentConfig;
        $this->urlBuilder = $urlBuilder;
        $this->storeManager = $storeManager;
        $this->paymentMethodHelper = $paymentMethodHelper;
        $this->availablePaymentMethods = $availablePaymentMethods;
    }

    /**
     * Get configuration for checkout.
     *
     * Provides configuration data needed for the checkout process.
     * Includes account ID, mode settings, and payment method configurations.
     *
     * Never place the API key here. This array is serialized into window.checkoutConfig
     * and served to every shopper. Only a boolean "is it configured" flag is exposed.
     *
     * @return array Configuration data for checkout
     */
    public function getConfig(): array
    {
        $storeId = $this->getStoreId();
        $isAnyPaymentEnabled = $this->allMoneiPaymentModuleConfig->isAnyPaymentEnabled($storeId);
        $availablePaymentMethods = [];
        $cardBrands = [];
        if ($isAnyPaymentEnabled) {
            $availablePaymentMethods = $this->availablePaymentMethods->execute($storeId);
            $cardBrands = array_unique(
                array_map('strtolower', $this->availablePaymentMethods->getCardBrands($storeId))
            );
        }
        $cardBrands = $cardBrands ?: self::DEFAULT_CARD_BRANDS;

        $config = [
            'moneiAccountId' => $this->moneiPaymentConfig->getAccountId($storeId),
            'moneiApiKeyIsSet' => '' !== trim($this->moneiPaymentConfig->getApiKey($storeId)),
            'moneiPaymentIsEnabled' => $isAnyPaymentEnabled,
            'isMoneiTestMode' => Mode::MODE_TEST === $this->moneiPaymentConfig->getMode($storeId),
            'moneiLanguage' => $this->moneiPaymentConfig->getLanguage($storeId),
            'moneiPaymentMethods' => [
                'ALIPAY' => 'alipay',
                'APPLE_PAY' => 'applePay',
                'BANCONTACT' => 'bancontact',
                'BIZUM' => 'bizum',
                'BLIK' => 'blik',
                'CARD' => 'card',
                'CARD_PRESENT' => 'cardPresent',
                'CLICK_TO_PAY' => 'clickToPay',
                'COFIDIS' => 'cofidis',
                'COFIDIS_LOAN' => 'cofidisLoan',
                'EPS' => 'eps',
                'GIROPAY' => 'giropay',
                'GOOGLE_PAY' => 'googlePay',
                'I_DEAL' => 'iDeal',
                'KLARNA' => 'klarna',
                'MBWAY' => 'mbway',
                'MULTIBANCO' => 'multibanco',
                'PAYPAL' => 'paypal',
                'SEPA' => 'sepa',
                'SOFORT' => 'sofort',
                'TRUSTLY' => 'trustly'
            ],
            'payment' => [
                Monei::REDIRECT_CODE => [
                    'redirectUrl' => $this->urlBuilder->getUrl('monei/payment/redirect'),
                    'cancelOrderUrl' => $this->urlBuilder->getUrl('monei/payment/cancel'),
                    'completeUrl' => $this->urlBuilder->getUrl('monei/payment/complete'),
                    'failOrderStatus' => [
                        Status::EXPIRED,
                        Status::CANCELED,
                        Status::FAILED,
                    ],
                ],
                Monei::CARD_CODE => [
                    'redirectUrl' => $this->urlBuilder->getUrl('monei/payment/redirect'),
                    'cancelOrderUrl' => $this->urlBuilder->getUrl('monei/payment/cancel'),
                    'completeUrl' => $this->urlBuilder->getUrl('monei/payment/complete'),
                    'failOrderStatus' => [
                        Status::EXPIRED,
                        Status::CANCELED,
                        Status::FAILED,
                    ],
                    'accountId' => $this->moneiPaymentConfig->getAccountId($storeId),
                    'isEnabledTokenization' => $this->moneiCardPaymentConfig->isEnabledTokenization($storeId),
                    'ccVaultCode' => Monei::CC_VAULT_CODE,
                    'jsonStyle' => $this->moneiCardPaymentConfig->getJsonStyle($storeId),
                    'cardInputLayout' => $this->moneiCardPaymentConfig->getCardInputLayout($storeId),
                    'icon' => $this->paymentMethodHelper->getIconFromPaymentType('card'),
                    'icons' => $this->getCardIcons($cardBrands),
                ],
                Monei::BIZUM_CODE => [
                    'redirectUrl' => $this->urlBuilder->getUrl('monei/payment/redirect'),
                    'cancelOrderUrl' => $this->urlBuilder->getUrl('monei/payment/cancel'),
                    'completeUrl' => $this->urlBuilder->getUrl('monei/payment/complete'),
                    'failOrderStatus' => [
                        Status::EXPIRED,
                        Status::CANCELED,
                        Status::FAILED,
                    ],
                    'accountId' => $this->moneiPaymentConfig->getAccountId($storeId),
                    'jsonStyle' => $this->moneiBizumPaymentModuleConfig->getJsonStyle($storeId),
                    'icon' => $this->paymentMethodHelper->getIconFromPaymentType('bizum'),
                    'iconDimensions' => $this->paymentMethodHelper->getPaymentMethodDimensions('bizum'),
                ],
                Monei::GOOGLE_APPLE_CODE => [
                    'isEnabledGooglePay' => $this->googlePayAvailability->execute(),
                    'isEnabledApplePay' => $this->applePayAvailability->execute(),
                    'googleTitle' => $this->moneiGoogleApplePaymentConfig->getGoogleTitle($storeId),
                    'appleTitle' => $this->moneiGoogleApplePaymentConfig->getAppleTitle($storeId),
                    'redirectUrl' => $this->urlBuilder->getUrl('monei/payment/redirect'),
                    'cancelOrderUrl' => $this->urlBuilder->getUrl('monei/payment/cancel'),
                    'completeUrl' => $this->urlBuilder->getUrl('monei/payment/complete'),
                    'failOrderStatus' => [
                        Status::EXPIRED,
                        Status::CANCELED,
                        Status::FAILED,
                    ],
                    'accountId' => $this->moneiPaymentConfig->getAccountId($storeId),
                    'jsonStyle' => $this->moneiGoogleApplePaymentConfig->getJsonStyle($storeId),
                    'googlePayIcon' => $this->paymentMethodHelper->getIconFromPaymentType('google_pay'),
                    'googlePayDimensions' => $this->paymentMethodHelper->getPaymentMethodDimensions('google_pay'),
                    'applePayIcon' => $this->paymentMethodHelper->getIconFromPaymentType('apple_pay'),
                    'applePayDimensions' => $this->paymentMethodHelper->getPaymentMethodDimensions('apple_pay'),
                    'availablePaymentMethods' => $availablePaymentMethods,
                ],
                Monei::MULTIBANCO_REDIRECT_CODE => [
                    'icon' => $this->paymentMethodHelper->getIconFromPaymentType('multibanco'),
                    'iconDimensions' => $this->paymentMethodHelper->getPaymentMethodDimensions('multibanco'),
                ],
                Monei::MBWAY_REDIRECT_CODE => [
                    'icon' => $this->paymentMethodHelper->getIconFromPaymentType('mbway'),
                    'iconDimensions' => $this->paymentMethodHelper->getPaymentMethodDimensions('mbway'),
                ],
                Monei::PAYPAL_CODE => [
                    'redirectUrl' => $this->urlBuilder->getUrl('monei/payment/redirect'),
                    'cancelOrderUrl' => $this->urlBuilder->getUrl('monei/payment/cancel'),
                    'completeUrl' => $this->urlBuilder->getUrl('monei/payment/complete'),
                    'failOrderStatus' => [
                        Status::EXPIRED,
                        Status::CANCELED,
                        Status::FAILED,
                    ],
                    'accountId' => $this->moneiPaymentConfig->getAccountId($storeId),
                    'jsonStyle' => $this->moneiPaypalPaymentModuleConfig->getJsonStyle($storeId),
                    'icon' => $this->paymentMethodHelper->getIconFromPaymentType('paypal'),
                    'iconDimensions' => $this->paymentMethodHelper->getPaymentMethodDimensions('paypal'),
                ]
            ],
            'vault' => [
                Monei::CC_VAULT_CODE => [
                    'icons' => $this->getCardIcons($cardBrands),
                    'card_icons' => $this->getCardIconTypeMapping($cardBrands),
                    'redirectUrl' => $this->urlBuilder->getUrl('monei/payment/redirect'),
                    'cancelOrderUrl' => $this->urlBuilder->getUrl('monei/payment/cancel'),
                    'completeUrl' => $this->urlBuilder->getUrl('monei/payment/complete'),
                    'failOrderStatus' => [
                        Status::EXPIRED,
                        Status::CANCELED,
                        Status::FAILED,
                    ],
                    'methodCardCode' => Monei::CARD_CODE,
                ],
            ],
        ];

        return $config;
    }

    /**
     * Get current store ID.
     */
    private function getStoreId(): int
    {
        try {
            return (int) $this->storeManager->getStore()->getId();
        } catch (NoSuchEntityException $e) {
            return 0;
        }
    }

    /**
     * Get mapping between card types and icon codes for the vault
     *
     * @param string[] $cardBrands
     * @return array
     */
    private function getCardIconTypeMapping(array $cardBrands): array
    {
        $mapping = [];

        foreach ($cardBrands as $brand) {
            // Use lowercase brand as key for consistency
            $mapping[strtolower($brand)] = strtolower($brand);

            // Add variations for compatibility (capitalized, uppercase)
            $mapping[ucfirst(strtolower($brand))] = strtolower($brand);
            $mapping[strtoupper($brand)] = strtolower($brand);
        }

        // Add default fallback
        $mapping['default'] = 'default';

        return $mapping;
    }

    /**
     * Get card icons for JavaScript configuration.
     *
     * @param string[] $cardBrands
     * @return array
     */
    private function getCardIcons(array $cardBrands): array
    {
        $paymentMethodDetails = $this->paymentMethodHelper->getPaymentMethodDetails();
        $icons = [];

        // Add card brand icons
        foreach ($cardBrands as $brand) {
            if (isset($paymentMethodDetails[$brand])) {
                $dimensions = $this->paymentMethodHelper->getPaymentMethodDimensions($brand);
                $icons[$brand] = [
                    'url' => $paymentMethodDetails[$brand]['icon'],
                    'width' => (int) str_replace('px', '', $dimensions['width']),
                    'height' => (int) str_replace('px', '', $dimensions['height']),
                    'title' => $paymentMethodDetails[$brand]['name']
                ];
            }
        }

        // Add default icon
        $dimensions = $this->paymentMethodHelper->getPaymentMethodDimensions('default');
        $icons['default'] = [
            'url' => $paymentMethodDetails['default']['icon'],
            'width' => (int) str_replace('px', '', $dimensions['width']),
            'height' => (int) str_replace('px', '', $dimensions['height']),
            'title' => __('Card')
        ];

        return $icons;
    }
}
