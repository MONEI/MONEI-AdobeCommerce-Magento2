<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Catalog\Model\Product;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Api\GroupManagementInterface;
use Magento\Quote\Model\Quote;
use Magento\Tax\Api\Data\QuoteDetailsInterfaceFactory;
use Magento\Tax\Api\Data\QuoteDetailsItemInterfaceFactory;
use Magento\Tax\Api\Data\TaxClassKeyInterface;
use Magento\Tax\Api\Data\TaxClassKeyInterfaceFactory;
use Magento\Tax\Api\TaxCalculationInterface;
use Magento\Tax\Model\Config as TaxConfig;

/**
 * The unit price of one item that a guest sees on the storefront, in base-currency cents, on the tax basis of the
 * store view's catalog price display; and a carrier rate net of tax for a guest cart.
 *
 * It reads nothing from the customer session: the feed is built by whichever request comes first, and a logged-in
 * requester's group, tax class or default address must not price the public file. Catalog\Helper\Data::getTaxPrice
 * reads all three.
 */
class GuestPrice
{
    /**
     * @var TaxCalculationInterface
     */
    private TaxCalculationInterface $taxCalculation;

    /**
     * @var QuoteDetailsInterfaceFactory
     */
    private QuoteDetailsInterfaceFactory $detailsFactory;

    /**
     * @var QuoteDetailsItemInterfaceFactory
     */
    private QuoteDetailsItemInterfaceFactory $itemFactory;

    /**
     * @var TaxClassKeyInterfaceFactory
     */
    private TaxClassKeyInterfaceFactory $classKeyFactory;

    /**
     * @var TaxConfig
     */
    private TaxConfig $taxConfig;

    /**
     * @var GroupManagementInterface
     */
    private GroupManagementInterface $groups;

    /**
     * @param TaxCalculationInterface $taxCalculation
     * @param QuoteDetailsInterfaceFactory $detailsFactory
     * @param QuoteDetailsItemInterfaceFactory $itemFactory
     * @param TaxClassKeyInterfaceFactory $classKeyFactory
     * @param TaxConfig $taxConfig
     * @param GroupManagementInterface $groups
     */
    public function __construct(
        TaxCalculationInterface $taxCalculation,
        QuoteDetailsInterfaceFactory $detailsFactory,
        QuoteDetailsItemInterfaceFactory $itemFactory,
        TaxClassKeyInterfaceFactory $classKeyFactory,
        TaxConfig $taxConfig,
        GroupManagementInterface $groups
    ) {
        $this->taxCalculation = $taxCalculation;
        $this->detailsFactory = $detailsFactory;
        $this->itemFactory = $itemFactory;
        $this->classKeyFactory = $classKeyFactory;
        $this->taxConfig = $taxConfig;
        $this->groups = $groups;
    }

    /**
     * Get the active (charged) and the regular unit price of one item
     *
     * @param Product $product
     * @param int $storeId
     * @return array{active: int, regular: int}
     */
    public function cents(Product $product, int $storeId): array
    {
        // Without a group on the product, tier and catalog rule prices take the session's group.
        $product->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID);
        // With no quantity, Magento skips tier prices, which the cart applies to one unit.
        $active = (float) $product->getFinalPrice(1);

        return [
            'active' => self::toCents($this->display($product, $active, $storeId)),
            'regular' => self::toCents($this->display($product, (float) $product->getPrice(), $storeId)),
        ];
    }

    /**
     * Get a carrier rate net of tax, at the guest cart's addresses
     *
     * Not Tax\Helper\Data::getShippingPrice(): it returns the rate unchanged when the catalog shows prices with tax
     * and the cart shows them without (Tax\Model\Config::needPriceConversion() is false), so a rate that includes
     * tax stays gross.
     *
     * @param float $price The rate's price, as the carrier gives it
     * @param Quote $cart
     * @param int $storeId
     * @return float
     */
    public function shippingNet(float $price, Quote $cart, int $storeId): float
    {
        if ($price <= 0) {
            return $price;
        }
        $item = $this->itemFactory->create();
        $item->setCode('shipping')
            ->setType('shipping')
            ->setQuantity(1)
            ->setUnitPrice($price)
            ->setIsTaxIncluded((bool) $this->taxConfig->shippingPriceIncludesTax($storeId))
            ->setTaxClassKey($this->classKey((int) $this->taxConfig->getShippingTaxClass($storeId)));
        $details = $this->detailsFactory->create();
        $details->setItems([$item])
            ->setShippingAddress($cart->getShippingAddress()->getDataModel())
            ->setBillingAddress($cart->getBillingAddress()->getDataModel())
            ->setCustomerTaxClassKey($this->classKey((int) $this->groups->getNotLoggedInGroup()->getTaxClassId()));
        $taxed = $this->taxCalculation->calculateTax($details, $storeId)->getItems();

        return (float) reset($taxed)->getPrice();
    }

    /**
     * Put a catalog price on the display tax basis, at the store's default tax address
     *
     * @param Product $product
     * @param float $price
     * @param int $storeId
     * @return float
     */
    private function display(Product $product, float $price, int $storeId): float
    {
        if ($price <= 0 || !$this->taxConfig->needPriceConversion($storeId)) {
            return $price;
        }
        $item = $this->itemFactory->create();
        $item->setCode('feed')
            ->setType('product')
            ->setQuantity(1)
            ->setUnitPrice($price)
            ->setIsTaxIncluded((bool) $this->taxConfig->priceIncludesTax($storeId))
            ->setTaxClassKey($this->classKey((int) $product->getTaxClassId()));
        // No customer ID and no address: Magento would take a customer's default address for the rate.
        $details = $this->detailsFactory->create();
        $details->setItems([$item])
            ->setCustomerTaxClassKey($this->classKey((int) $this->groups->getNotLoggedInGroup()->getTaxClassId()));
        $taxed = $this->taxCalculation->calculateTax($details, $storeId)->getItems();
        $taxed = reset($taxed);

        return (int) $this->taxConfig->getPriceDisplayType($storeId) === TaxConfig::DISPLAY_TYPE_INCLUDING_TAX
            ? (float) $taxed->getPriceInclTax()
            : (float) $taxed->getPrice();
    }

    /**
     * Build a tax class key by ID
     *
     * @param int $id
     * @return TaxClassKeyInterface
     */
    private function classKey(int $id): TaxClassKeyInterface
    {
        $key = $this->classKeyFactory->create();
        $key->setType(TaxClassKeyInterface::TYPE_ID)->setValue((string) $id);

        return $key;
    }

    /**
     * Convert a base-currency amount to cents, as AgentCatalog does
     *
     * @param float $amount
     * @return int
     */
    private static function toCents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
