<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Observer;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface as ModuleConfig;
use Monei\MoneiPayment\Model\Config\Backend\CredentialValue;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Service\Connect\CallbackUrl;
use Monei\MoneiPayment\Service\Connect\ConnectService;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Service\Shared\AvailablePaymentMethods;
use Monei\MoneiPayment\Service\Shared\PaymentMethodMap;
use Throwable;

/**
 * After a save of the MONEI settings: ask MONEI for the methods of the saved scope, and tell the merchant which
 * methods are on in Magento but off in MONEI.
 *
 * It changes no switch: the checkout hides these methods. The save is already committed, so no error leaves here.
 */
class RefreshPaymentMethodsAfterSave implements ObserverInterface
{
    private const API_KEY_PATHS = [ModuleConfig::TEST_API_KEY, ModuleConfig::PRODUCTION_API_KEY];

    private const OTHER_CREDENTIAL_PATHS = [
        ModuleConfig::MODE,
        ModuleConfig::TEST_ACCOUNT_ID,
        ModuleConfig::PRODUCTION_ACCOUNT_ID,
    ];

    /**
     * @var CallbackUrl
     */
    private CallbackUrl $callbackUrl;

    /**
     * @var ConnectService
     */
    private ConnectService $connectService;

    /**
     * @var AvailablePaymentMethods
     */
    private AvailablePaymentMethods $availablePaymentMethods;

    /**
     * @var PaymentMethodMap
     */
    private PaymentMethodMap $paymentMethodMap;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var RequestInterface
     */
    private RequestInterface $request;

    /**
     * @var MessageManager
     */
    private MessageManager $messageManager;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @param CallbackUrl $callbackUrl
     * @param ConnectService $connectService
     * @param AvailablePaymentMethods $availablePaymentMethods
     * @param PaymentMethodMap $paymentMethodMap
     * @param ScopeConfigInterface $scopeConfig
     * @param RequestInterface $request
     * @param MessageManager $messageManager
     * @param Logger $logger
     */
    public function __construct(
        CallbackUrl $callbackUrl,
        ConnectService $connectService,
        AvailablePaymentMethods $availablePaymentMethods,
        PaymentMethodMap $paymentMethodMap,
        ScopeConfigInterface $scopeConfig,
        RequestInterface $request,
        MessageManager $messageManager,
        Logger $logger
    ) {
        $this->callbackUrl = $callbackUrl;
        $this->connectService = $connectService;
        $this->availablePaymentMethods = $availablePaymentMethods;
        $this->paymentMethodMap = $paymentMethodMap;
        $this->scopeConfig = $scopeConfig;
        $this->request = $request;
        $this->messageManager = $messageManager;
        $this->logger = $logger;
    }

    /**
     * Refresh the methods of the saved scope when the save changed a setting that decides them
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            $scope = $this->callbackUrl->scope($event->getData('website'), $event->getData('store'));
            if ($scope !== null && $this->hasRelevantChange((array) $event->getData('changed_paths'), ...$scope)) {
                $this->refresh(...$scope);
            }
        } catch (Throwable $e) {
            // Only the class and the code: the text can contain request data.
            $this->logger->error(
                '[PaymentMethods] The check after a settings save failed: ' . get_class($e) . ' (' . $e->getCode() . ')'
            );
        }
    }

    /**
     * Check whether a save changed the key in use, the account or a switch
     *
     * @param string[] $changedPaths
     * @param string $scope
     * @param int $scopeId
     * @return bool
     */
    private function hasRelevantChange(array $changedPaths, string $scope, int $scopeId): bool
    {
        $switchPaths = array_map([self::class, 'getSwitchPath'], Monei::PAYMENT_METHODS_MONEI);
        if (array_intersect($changedPaths, array_merge(self::OTHER_CREDENTIAL_PATHS, $switchPaths)) !== []) {
            return true;
        }
        // The page posts a scoped key as an empty field, so core reports its path as changed on every save.
        $loaded = (array) $this->request->getParam(CredentialValue::LOADED_PARAM);
        $keys = $this->connectService->apiKeys($scope, $scopeId);
        foreach (array_intersect(self::API_KEY_PATHS, $changedPaths) as $path) {
            $mode = CredentialValue::MODES[$path][0];
            if (($loaded[$mode] ?? null) !== CredentialValue::fingerprint($keys[$mode])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ask MONEI with the key in use at a scope and show the merchant what needs attention
     *
     * @param string $scope
     * @param int $scopeId
     * @return void
     */
    private function refresh(string $scope, int $scopeId): void
    {
        $apiKey = $this->connectService->apiKeyInUse($scope, $scopeId);
        if ($apiKey === '') {
            return;
        }
        ['result' => $result, 'methods' => $methods] = $this->availablePaymentMethods->refresh($apiKey);
        if (!AvailablePaymentMethods::isFreshAnswer($result)) {
            $this->availablePaymentMethods->markDue($apiKey);
            $this->messageManager->addWarningMessage($this->availablePaymentMethods->failureMessage($result, $apiKey));

            return;
        }
        $names = $this->getNamesOffInMonei($methods, $scope, $scopeId);
        if ($names !== []) {
            $this->messageManager->addNoticeMessage(__(
                'On in Magento but off in MONEI: %1. The checkout hides these methods until they are on in MONEI. Changed it in MONEI less than a minute ago? Try again in a minute.',
                implode(', ', $names)
            ));
        }
    }

    /**
     * Get the names of the methods that are on at a scope and off in MONEI
     *
     * @param string[] $methods The methods that are on in MONEI
     * @param string $scope
     * @param int $scopeId
     * @return string[]
     */
    private function getNamesOffInMonei(array $methods, string $scope, int $scopeId): array
    {
        // Not here: stored cards have no switch of their own, and the Express buttons ask MONEI themselves.
        $names = [
            Monei::REDIRECT_CODE => __('MONEI Redirect'),
            Monei::CARD_CODE => __('Card'),
            Monei::BIZUM_CODE => __('Bizum'),
            Monei::GOOGLE_APPLE_CODE => __('Google/Apple Pay'),
            Monei::MULTIBANCO_REDIRECT_CODE => __('Multibanco'),
            Monei::MBWAY_REDIRECT_CODE => __('MBWay'),
            Monei::PAYPAL_CODE => __('PayPal'),
        ];
        $scopeCode = $scope === ScopeConfigInterface::SCOPE_TYPE_DEFAULT ? null : $scopeId;
        $offInMonei = [];
        foreach ($names as $code => $name) {
            // The hosted page shows every method that is on in MONEI, so it is off only when there is none.
            $isOnInMonei = $code === Monei::REDIRECT_CODE
                ? $methods !== []
                : array_intersect($this->paymentMethodMap->execute($code), $methods) !== [];
            if (!$isOnInMonei && $this->scopeConfig->getValue(self::getSwitchPath($code), $scope, $scopeCode)) {
                $offInMonei[] = (string) $name;
            }
        }

        return $offInMonei;
    }

    /**
     * Get the config path of the switch of a method
     *
     * @param string $code
     * @return string
     */
    private static function getSwitchPath(string $code): string
    {
        return 'payment/' . $code . '/active';
    }
}
