<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Controller\Adminhtml\PaymentMethods;

use IntlDateFormatter;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Monei\Model\PaymentMethods;
use Monei\MoneiPayment\Service\Connect\CallbackUrl;
use Monei\MoneiPayment\Service\Connect\ConnectService;
use Monei\MoneiPayment\Service\Shared\AvailablePaymentMethods;

/**
 * Ask MONEI now for the payment methods of the config scope being edited, and show them.
 *
 * The checkout then uses this answer. It changes no switch, and a failure leaves the stored list as it is.
 */
class Refresh extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Monei_MoneiPayment::config';

    /**
     * @var ConnectService
     */
    private ConnectService $connectService;

    /**
     * @var CallbackUrl
     */
    private CallbackUrl $callbackUrl;

    /**
     * @var AvailablePaymentMethods
     */
    private AvailablePaymentMethods $availablePaymentMethods;

    /**
     * @var TimezoneInterface
     */
    private TimezoneInterface $timezone;

    /**
     * @param Context $context
     * @param ConnectService $connectService
     * @param CallbackUrl $callbackUrl
     * @param AvailablePaymentMethods $availablePaymentMethods
     * @param TimezoneInterface $timezone
     */
    public function __construct(
        Context $context,
        ConnectService $connectService,
        CallbackUrl $callbackUrl,
        AvailablePaymentMethods $availablePaymentMethods,
        TimezoneInterface $timezone
    ) {
        parent::__construct($context);
        $this->connectService = $connectService;
        $this->callbackUrl = $callbackUrl;
        $this->availablePaymentMethods = $availablePaymentMethods;
        $this->timezone = $timezone;
    }

    /**
     * Refresh the methods and go back to the payment configuration
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $website = $this->getRequest()->getParam('website');
        $store = $this->getRequest()->getParam('store');
        $scopeOfRequest = $this->callbackUrl->scope($website, $store);
        if ($scopeOfRequest === null) {
            $this->messageManager->addErrorMessage(__('This scope does not exist. Nothing was changed.'));

            return $this->resultRedirectFactory->create()->setPath(
                'adminhtml/system_config/edit',
                ['section' => 'payment']
            );
        }
        $this->refresh($this->connectService->apiKeyInUse(...$scopeOfRequest));

        return $this->resultRedirectFactory->create()->setPath(
            'adminhtml/system_config/edit',
            array_filter(['section' => 'payment', 'website' => $website, 'store' => $store])
        );
    }

    /**
     * Ask MONEI with an API key and tell the merchant the answer
     *
     * @param string $apiKey
     * @return void
     */
    private function refresh(string $apiKey): void
    {
        if ($apiKey === '') {
            $this->messageManager->addWarningMessage(
                __('This scope has no API key for the mode in use. Select a website or store view that has one.')
            );

            return;
        }
        ['result' => $result, 'methods' => $methods] = $this->availablePaymentMethods->refresh($apiKey);
        if ($methods !== []) {
            $this->messageManager->addSuccessMessage(__(
                'On in MONEI: %1. Checked: %2. Changed it in MONEI less than a minute ago? Try again in a minute.',
                implode(', ', self::getNames($methods)),
                $this->getCurrentTime()
            ));
        } elseif (AvailablePaymentMethods::isFreshAnswer($result)) {
            $this->messageManager->addNoticeMessage(__(
                'No payment method is on in MONEI. Checked: %1. Changed it in MONEI less than a minute ago? Try again in a minute.',
                $this->getCurrentTime()
            ));
        } else {
            $this->messageManager->addWarningMessage($this->availablePaymentMethods->failureMessage($result, $apiKey));
        }
    }

    /**
     * Get the names of MONEI methods for the merchant. A method that this module does not know keeps its MONEI name
     *
     * @param string[] $methods
     * @return string[]
     */
    private static function getNames(array $methods): array
    {
        $names = [
            PaymentMethods::PAYMENT_METHODS_CARD => __('Card'),
            PaymentMethods::PAYMENT_METHODS_BIZUM => __('Bizum'),
            PaymentMethods::PAYMENT_METHODS_GOOGLE_PAY => __('Google Pay'),
            PaymentMethods::PAYMENT_METHODS_APPLE_PAY => __('Apple Pay'),
            PaymentMethods::PAYMENT_METHODS_MULTIBANCO => __('Multibanco'),
            PaymentMethods::PAYMENT_METHODS_MBWAY => __('MBWay'),
            PaymentMethods::PAYMENT_METHODS_PAYPAL => __('PayPal'),
        ];

        return array_map(fn (string $method): string => (string) ($names[$method] ?? $method), $methods);
    }

    /**
     * Get the current date and time in the configured time zone and the language of the admin
     *
     * @return string
     */
    private function getCurrentTime(): string
    {
        return $this->timezone->formatDateTime(
            $this->timezone->date(),
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::MEDIUM
        );
    }
}
