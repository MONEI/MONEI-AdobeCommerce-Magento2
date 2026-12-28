<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Plugin;

use Magento\Payment\Model\MethodInterface;
use Magento\Payment\Model\MethodList;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Service\Shared\AvailablePaymentMethods;
use Monei\MoneiPayment\Service\Shared\PaymentMethodMap;

/**
 * Hides the MONEI methods that a buyer cannot use from the payment methods of a cart.
 *
 * Magento builds each list for a cart here: the shipping step, virtual carts, a reload after a coupon, REST and
 * GraphQL.
 */
class HideUnavailablePaymentMethods
{
    /**
     * @var MoneiPaymentModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moduleConfig;

    /**
     * @var AvailablePaymentMethods
     */
    private AvailablePaymentMethods $availablePaymentMethods;

    /**
     * @var PaymentMethodMap
     */
    private PaymentMethodMap $paymentMethodMap;

    /**
     * @param MoneiPaymentModuleConfigInterface $moduleConfig
     * @param AvailablePaymentMethods $availablePaymentMethods
     * @param PaymentMethodMap $paymentMethodMap
     */
    public function __construct(
        MoneiPaymentModuleConfigInterface $moduleConfig,
        AvailablePaymentMethods $availablePaymentMethods,
        PaymentMethodMap $paymentMethodMap
    ) {
        $this->moduleConfig = $moduleConfig;
        $this->availablePaymentMethods = $availablePaymentMethods;
        $this->paymentMethodMap = $paymentMethodMap;
    }

    /**
     * Keep the methods of other providers, and the MONEI methods that are on in MONEI for the store and the country
     *
     * @param MethodList $subject
     * @param MethodInterface[] $result
     * @param CartInterface|Quote|null $quote
     * @return MethodInterface[]
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetAvailableMethods(MethodList $subject, array $result, ?CartInterface $quote = null): array
    {
        $moneiCodes = array_intersect(
            array_map(fn (MethodInterface $method) => $method->getCode(), $result),
            Monei::PAYMENT_METHODS_MONEI
        );
        if ($quote === null || $moneiCodes === []) {
            return $result;
        }
        $hiddenCodes = $this->getHiddenCodes($moneiCodes, $quote);

        return array_values(array_filter(
            $result,
            fn (MethodInterface $method): bool => !in_array($method->getCode(), $hiddenCodes, true)
        ));
    }

    /**
     * Get the MONEI codes that the buyer of a cart cannot use
     *
     * @param string[] $moneiCodes
     * @param CartInterface|Quote $quote
     * @return string[]
     */
    private function getHiddenCodes(array $moneiCodes, CartInterface $quote): array
    {
        // Not the current store: a REST client can read a cart of another store.
        $storeId = (int) $quote->getStoreId();
        if ($this->moduleConfig->getAccountId($storeId) === ''
            || $this->availablePaymentMethods->execute($storeId) === []
        ) {
            return $moneiCodes;
        }
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
        $methods = $this->availablePaymentMethods->execute($storeId, $address->getCountryId());

        return array_filter($moneiCodes, function (string $code) use ($methods): bool {
            $moneiMethods = $this->paymentMethodMap->execute($code);

            // The hosted page has no method of its own: the buyer picks one there.
            return $moneiMethods !== [] && array_intersect($moneiMethods, $methods) === [];
        });
    }
}
