<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Model\System\Message;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Service\Shared\AvailablePaymentMethods;
use Throwable;

/**
 * The admin system message that names the store views whose API key MONEI rejected in the last checkout call.
 *
 * It runs on every admin page, so it reads only the stored answers and no error leaves it.
 */
class RejectedApiKey implements MessageInterface
{
    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var MoneiPaymentModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moduleConfig;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var AvailablePaymentMethods
     */
    private AvailablePaymentMethods $availablePaymentMethods;

    /**
     * @var Escaper
     */
    private Escaper $escaper;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * The names by store view ID. One result for the whole request: core asks for the identity several times and
     * drops the message when it changes in between
     *
     * @var array<int, string>|null
     */
    private ?array $rejectedStoreNames = null;

    /**
     * @param StoreManagerInterface $storeManager
     * @param MoneiPaymentModuleConfigInterface $moduleConfig
     * @param ScopeConfigInterface $scopeConfig
     * @param AvailablePaymentMethods $availablePaymentMethods
     * @param Escaper $escaper
     * @param Logger $logger
     */
    public function __construct(
        StoreManagerInterface $storeManager,
        MoneiPaymentModuleConfigInterface $moduleConfig,
        ScopeConfigInterface $scopeConfig,
        AvailablePaymentMethods $availablePaymentMethods,
        Escaper $escaper,
        Logger $logger
    ) {
        $this->storeManager = $storeManager;
        $this->moduleConfig = $moduleConfig;
        $this->scopeConfig = $scopeConfig;
        $this->availablePaymentMethods = $availablePaymentMethods;
        $this->escaper = $escaper;
        $this->logger = $logger;
    }

    /**
     * Get the identity of the message: another set of store views is a new message
     *
     * @return string
     */
    public function getIdentity(): string
    {
        // A hash, because the database column has 100 characters.
        return 'monei_rejected_api_key_' . hash('sha256', implode(',', array_keys($this->getRejectedStoreNames())));
    }

    /**
     * Check whether MONEI rejected the key in use of a store view
     *
     * @return bool
     */
    public function isDisplayed(): bool
    {
        return $this->getRejectedStoreNames() !== [];
    }

    /**
     * Get the text, which core prints as HTML
     *
     * @return string
     */
    public function getText(): string
    {
        return (string) __(
            'MONEI rejected the API key of these store views: %1. Their checkout hides the MONEI payment methods now or within 1 hour. Check the key and the mode in Stores > Configuration > Sales > Payment Methods.',
            implode(', ', array_map([$this->escaper, 'escapeHtml'], $this->getRejectedStoreNames()))
        );
    }

    /**
     * Get the severity. Critical messages are first, and the closed message bar shows only the first one
     *
     * @return int
     */
    public function getSeverity(): int
    {
        return self::SEVERITY_CRITICAL;
    }

    /**
     * Get the names of the store views with a rejected key
     *
     * @return array<int, string>
     */
    private function getRejectedStoreNames(): array
    {
        if ($this->rejectedStoreNames === null) {
            try {
                $this->rejectedStoreNames = $this->findRejectedStoreNames();
            } catch (Throwable $e) {
                $this->rejectedStoreNames = [];
                // Only the class and the code: the text can contain request data.
                $this->logger->error(
                    '[PaymentMethods] The check for rejected API keys failed: '
                    . get_class($e) . ' (' . $e->getCode() . ')'
                );
            }
        }

        return $this->rejectedStoreNames;
    }

    /**
     * Read the stored answer for the key of each store view that offers a MONEI method
     *
     * @return array<int, string>
     */
    private function findRejectedStoreNames(): array
    {
        $isRejected = [];
        $names = [];
        foreach ($this->storeManager->getStores() as $store) {
            $storeId = (int) $store->getId();
            if (!$this->hasActiveMethod($storeId)) {
                continue;
            }
            $apiKey = $this->moduleConfig->getApiKey($storeId);
            $isRejected[$apiKey] ??= $this->availablePaymentMethods->isKeyRejected($apiKey);
            if ($isRejected[$apiKey]) {
                $names[$storeId] = (string) $store->getName();
            }
        }
        ksort($names);

        return $names;
    }

    /**
     * Check whether a store view has a MONEI method on that the checkout hides without a list
     *
     * @param int $storeId
     * @return bool
     */
    private function hasActiveMethod(int $storeId): bool
    {
        // Not these two: stored cards are on by default, and the Express buttons do not use the list.
        $codes = array_diff(Monei::PAYMENT_METHODS_MONEI, [Monei::CC_VAULT_CODE, Monei::EXPRESS_CODE]);
        foreach ($codes as $code) {
            if ($this->scopeConfig->getValue('payment/' . $code . '/active', ScopeInterface::SCOPE_STORE, $storeId)) {
                return true;
            }
        }

        return false;
    }
}
