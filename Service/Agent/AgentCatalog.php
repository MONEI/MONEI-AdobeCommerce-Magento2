<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Service\Quote\SetExpressAddressesOnQuote;
use Monei\MoneiPayment\Service\Shared\MoneiAmount;

/**
 * Prices an agent cart on a guest quote that is never saved, with Magento's own catalog, stock, tax, cart rule and
 * shipping rules. Amounts are in base-currency cents, as every other payment of the module.
 */
class AgentCatalog
{
    /** The contract refuses these by name: the unit of their MONEI amounts is not settled */
    public const REFUSED_CURRENCIES = ['JPY', 'JOD'];

    /** The name of a quote address with none: the order takes the buyer's name */
    private const QUOTE_NAME = 'Agent Buyer';

    /**
     * @var QuoteFactory
     */
    private QuoteFactory $quoteFactory;

    /**
     * @var ProductRepositoryInterface
     */
    private ProductRepositoryInterface $productRepository;

    /**
     * @var Configurable
     */
    private Configurable $configurable;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var GuestPrice
     */
    private GuestPrice $guestPrice;

    /**
     * @var SetExpressAddressesOnQuote
     */
    private SetExpressAddressesOnQuote $setAddresses;

    /**
     * @param QuoteFactory $quoteFactory
     * @param ProductRepositoryInterface $productRepository
     * @param Configurable $configurable
     * @param StoreManagerInterface $storeManager
     * @param GuestPrice $guestPrice
     * @param SetExpressAddressesOnQuote $setAddresses
     */
    public function __construct(
        QuoteFactory $quoteFactory,
        ProductRepositoryInterface $productRepository,
        Configurable $configurable,
        StoreManagerInterface $storeManager,
        GuestPrice $guestPrice,
        SetExpressAddressesOnQuote $setAddresses
    ) {
        $this->quoteFactory = $quoteFactory;
        $this->productRepository = $productRepository;
        $this->configurable = $configurable;
        $this->storeManager = $storeManager;
        $this->guestPrice = $guestPrice;
        $this->setAddresses = $setAddresses;
    }

    /**
     * Price a quote or order request
     *
     * @param array $request A verified agent.quote or agent.order request
     * @param int $storeId The store view of the AgentShop
     * @return array{quote: array, cart: Quote} The quote answer, and the priced guest quote it was read from
     * @throws NegativeAmount A subtotal, a line or a tax below zero
     * @throws LocalizedException
     */
    public function calculate(array $request, int $storeId): array
    {
        /** @var Store $store */
        $store = $this->storeManager->getStore($storeId);
        // An unsaved quote has no currency codes: Quote::beforeSave sets them.
        $currency = (string) $store->getBaseCurrencyCode();
        $cart = $this->quoteFactory->create();
        $cart->setStore($store);
        $cart->setCustomerIsGuest(true);
        $cart->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID);
        // The totals are collected per address: a cart with no address object yet totals 0.
        $cart->getBillingAddress();
        $cart->getShippingAddress();

        $quantities = [];
        foreach ($request['lines'] as $line) {
            $quantities[$line['id']] = ($quantities[$line['id']] ?? 0) + $line['quantity'];
        }
        $messages = [];
        $items = [];
        foreach ($quantities as $id => $quantity) {
            $id = (string) $id;
            $item = $this->add($cart, $id, $quantity, $storeId);
            if (is_string($item)) {
                $messages[] = ['code' => $item, 'lineId' => $id];
                continue;
            }
            $items[$id] = $item;
        }

        $options = [];
        $selected = $request['selectedShipping'] ?? null;
        $isShipped = false;
        $shipTo = (string) ($request['shippingAddress']['address_country'] ?? '');
        $billTo = (string) ($request['billingAddress']['address_country'] ?? '');
        // SetExpressAddressesOnQuote throws on an address with no country: the first quote has none.
        if ($items !== [] && ($shipTo !== '' || $billTo !== '')) {
            $this->setAddresses->execute(
                $cart,
                self::walletAddress($request['billingAddress'] ?? [], $request),
                self::walletAddress($request['shippingAddress'] ?? [], $request)
            );
            if (!$cart->isVirtual() && $shipTo !== '') {
                $options = self::isRefusedAddress($cart, $request['shippingAddress'])
                    ? []
                    : $this->collectShippingOptions($cart, $storeId);
                if ($options === []) {
                    $messages[] = ['code' => 'no_shipping'];
                } elseif ($selected !== null && in_array($selected, array_column($options, 'id'), true)) {
                    $this->applyShippingMethod($cart, $selected);
                    $isShipped = true;
                }
            }
        }
        if ($selected !== null && !$isShipped && !in_array(['code' => 'no_shipping'], $messages, true)) {
            $messages[] = ['code' => 'no_shipping'];
        }
        $this->recollectTotals($cart);

        $totals = $cart->isVirtual() ? $cart->getBillingAddress() : $cart->getShippingAddress();
        $shipping = $isShipped
            ? self::cents(
                (float) $totals->getBaseShippingAmount() - (float) $totals->getBaseShippingDiscountAmount()
                + (float) $totals->getBaseShippingDiscountTaxCompensationAmount()
            )
            : 0;
        $tax = self::cents((float) $totals->getBaseTaxAmount());
        $total = self::cents((float) $cart->getBaseGrandTotal());
        $subtotal = $total - $shipping - $tax;
        // Contract rule 5: with no shipping, the tax is the sum of the line taxes.
        $shippingTax = $shipping > 0 ? min($tax, self::cents((float) $totals->getBaseShippingTaxAmount())) : 0;
        foreach ($options as $key => $option) {
            if ($isShipped && $option['id'] === $selected) {
                $options[$key]['amount'] = $shipping;
            }
        }

        if ($request['currency'] !== $currency || in_array($currency, self::REFUSED_CURRENCIES, true)) {
            $messages[] = ['code' => 'price_changed'];
        }

        return [
            'quote' => [
                'lines' => self::lines($items, $subtotal, $tax - $shippingTax),
                'shippingOptions' => $options,
                'totals' => ['subtotal' => $subtotal, 'tax' => $tax, 'shipping' => $shipping, 'total' => $total],
                'currency' => $currency,
                'messages' => $messages,
            ],
            'cart' => $cart,
        ];
    }

    /**
     * Find the product a line ID names, when an agent may buy it
     *
     * A simple or virtual product that is enabled, in the store view's website, has no required custom option,
     * and is visible itself or through an enabled, visible configurable parent in the same website.
     *
     * @param string $id The product ID, as the feed sends it
     * @param int $storeId
     * @return array{product: Product, parent: Product|null}|null
     */
    public function product(string $id, int $storeId): ?array
    {
        $product = $this->load($id, $storeId);
        if ($product === null || !in_array($product->getTypeId(), [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL], true)) {
            return null;
        }
        if ((int) $product->getVisibility() !== Visibility::VISIBILITY_NOT_VISIBLE) {
            return ['product' => $product, 'parent' => null];
        }
        foreach ($this->configurable->getParentIdsByChild($product->getId()) as $parentId) {
            $parent = $this->load((string) $parentId, $storeId);
            if ($parent !== null && $parent->getTypeId() === Configurable::TYPE_CODE
                && (int) $parent->getVisibility() !== Visibility::VISIBILITY_NOT_VISIBLE) {
                return ['product' => $product, 'parent' => $parent];
            }
        }

        return null;
    }

    /**
     * Load an enabled product of the store view's website with no required custom option
     *
     * @param string $id
     * @param int $storeId
     * @return Product|null
     */
    private function load(string $id, int $storeId): ?Product
    {
        if (!preg_match('/^[1-9][0-9]{0,9}\z/', $id)) {
            return null;
        }
        try {
            // A fresh copy: addProduct writes the chosen options onto the product, so two children of one cached
            // configurable parent would merge into one cart item.
            /** @var Product $product */
            $product = $this->productRepository->getById((int) $id, false, $storeId, true);
        } catch (NoSuchEntityException $e) {
            return null;
        }
        $websiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
        if ((int) $product->getStatus() !== Status::STATUS_ENABLED
            || !in_array($websiteId, array_map('intval', (array) $product->getWebsiteIds()), true)) {
            return null;
        }
        foreach ((array) $product->getOptions() as $option) {
            if ($option->getIsRequire()) {
                return null;
            }
        }

        return $product;
    }

    /**
     * Add a line to the cart
     *
     * @param Quote $cart
     * @param string $id
     * @param int $quantity
     * @param int $storeId
     * @return Item|string The visible cart item, or the message code
     */
    private function add(Quote $cart, string $id, int $quantity, int $storeId)
    {
        $found = $this->product($id, $storeId);
        if ($found === null) {
            return 'not_found';
        }
        $buyRequest = new DataObject(['qty' => $quantity]);
        $product = $found['product'];
        if ($found['parent'] !== null) {
            $product = $found['parent'];
            $choice = [];
            foreach ($this->configurable->getConfigurableAttributesAsArray($product) as $attributeId => $attribute) {
                $choice[$attributeId] = $found['product']->getData($attribute['attribute_code']);
            }
            $buyRequest->setData('super_attribute', $choice);
        }

        $before = array_map('spl_object_id', $cart->getAllItems());
        try {
            $item = $cart->addProduct($product, $buyRequest);
        } catch (LocalizedException $e) {
            $item = null;
        }
        $option = $item instanceof Item && $found['parent'] !== null ? $item->getOptionByCode('simple_product') : null;
        if ($item instanceof Item && ($found['parent'] === null || ($option && (string) $option->getValue() === $id))) {
            return $item;
        }
        // A failed add can leave the configurable parent item in the cart.
        foreach ($cart->getAllItems() as $added) {
            if (!in_array(spl_object_id($added), $before, true)) {
                $cart->deleteItem($added);
            }
        }

        return $item === null ? 'out_of_stock' : 'not_found';
    }

    /**
     * Split the subtotal and the line tax over the lines
     *
     * Each line takes the change of the rounded running sum, so rounding does not add up. The last priced line takes
     * what is left, so the lines add up to the totals that the payment charges. A subtotal below zero gives that line
     * a net below zero.
     *
     * @param array<string, Item> $items
     * @param int $subtotal
     * @param int $lineTax
     * @return array
     * @throws NegativeAmount
     */
    private static function lines(array $items, int $subtotal, int $lineTax): array
    {
        $nets = [];
        foreach ($items as $id => $item) {
            $nets[$id] = (float) $item->getBaseRowTotal() - (float) $item->getBaseDiscountAmount()
                + (float) $item->getBaseDiscountTaxCompensationAmount();
        }
        $priced = array_keys(array_filter($nets, static fn (float $net): bool => $net > 0));
        $last = $priced === [] ? array_key_last($nets) : end($priced);

        $amounts = [];
        $runningNet = 0.0;
        $runningTax = 0.0;
        foreach ($items as $id => $item) {
            $before = [self::cents($runningNet), self::cents($runningTax)];
            $runningNet += $nets[$id];
            $runningTax += (float) $item->getBaseTaxAmount();
            $amounts[$id] = [
                $nets[$id] === 0.0 ? 0 : self::cents($runningNet) - $before[0],
                self::cents($runningTax) - $before[1],
            ];
        }
        if ($last !== null) {
            $others = array_diff_key($amounts, [$last => true]);
            $amounts[$last] = [
                $subtotal - array_sum(array_column($others, 0)),
                $lineTax - array_sum(array_column($others, 1)),
            ];
        }

        $lines = [];
        foreach ($items as $id => $item) {
            [$net, $tax] = $amounts[$id];
            if ($net < 0 || $tax < 0) {
                throw new NegativeAmount('A quote line amount is below zero.');
            }
            $quantity = (int) $item->getQty();
            $title = trim((string) $item->getName());
            $lines[] = [
                'id' => (string) $id,
                'title' => $title !== '' ? $title : (string) $item->getSku(),
                'quantity' => $quantity,
                'unitAmount' => (int) round($net / max(1, $quantity)),
                'amountTax' => $tax,
                'amountTotal' => $net + $tax,
            ];
        }

        return $lines;
    }

    /**
     * Check whether the order would refuse the shipping address, so the agent fixes it before the order
     *
     * Only an address with a street is the one the order ships to. A coarse locality (country, region, postal code)
     * only asks for shipping options.
     *
     * @param Quote $cart
     * @param array $address The request's UCP shipping address
     * @return bool
     */
    private static function isRefusedAddress(Quote $cart, array $address): bool
    {
        return (string) ($address['street_address'] ?? '') !== '' && $cart->getShippingAddress()->validate() !== true;
    }

    /**
     * Map a UCP postal address to the wallet address that SetExpressAddressesOnQuote takes
     *
     * @param array $address A UCP v2026-08-25 postal address
     * @param array $request
     * @return array
     */
    private static function walletAddress(array $address, array $request): array
    {
        if ($address === []) {
            return [];
        }
        $name = trim(($address['first_name'] ?? '') . ' ' . ($address['last_name'] ?? ''));

        return [
            'name' => $name !== '' ? $name : ($request['buyer']['name'] ?? self::QUOTE_NAME),
            'email' => $request['buyer']['email'] ?? null,
            'phone' => $address['phone_number'] ?? $request['buyer']['phone'] ?? null,
            'address' => [
                'line1' => $address['street_address'] ?? null,
                'line2' => $address['extended_address'] ?? null,
                'city' => $address['address_locality'] ?? null,
                'state' => $address['address_region'] ?? null,
                'zip' => $address['postal_code'] ?? null,
                'country' => $address['address_country'] ?? null,
            ],
        ];
    }

    /**
     * Convert a base-currency amount to cents, as PaymentAmountMatcher does. The quote, the order and the feed all
     * use it, so they agree to the cent.
     *
     * @param float $amount
     * @return int
     */
    public static function cents(float $amount): int
    {
        return MoneiAmount::toMinorUnits($amount);
    }

    /**
     * Recollect totals
     *
     * Duplicated from ExpressCheckout: collectTotals() returns at once while the collected flag is set.
     *
     * @param Quote $quote
     */
    private function recollectTotals(Quote $quote): void
    {
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
    }

    /**
     * Collect the carrier rates for the address on the quote, net of tax
     *
     * Duplicated from ExpressCheckout. The rates are collected inside the totals, which first set the cart's
     * weight and value: a rate request before them prices an empty package.
     *
     * @param Quote $quote
     * @param int $storeId
     * @return array
     */
    private function collectShippingOptions(Quote $quote, int $storeId): array
    {
        $shippingAddress = $quote->getShippingAddress();
        $shippingAddress->setCollectShippingRates(true);
        $this->recollectTotals($quote);

        $options = [];
        foreach ($shippingAddress->getGroupedAllShippingRates() as $rates) {
            foreach ($rates as $rate) {
                // "Show Method if Not Applicable" adds an error rate with no price for a carrier that cannot ship.
                if ($rate->getErrorMessage()) {
                    continue;
                }
                $title = trim((string) $rate->getCarrierTitle() . ' - ' . (string) $rate->getMethodTitle(), ' -');
                $options[] = [
                    'id' => (string) $rate->getCode(),
                    'title' => $title !== '' ? $title : (string) $rate->getCode(),
                    'amount' => self::cents(
                        $this->guestPrice->shippingNet((float) $rate->getPrice(), $quote, $storeId)
                    ),
                ];
            }
        }

        return $options;
    }

    /**
     * Apply a shipping method and recollect totals
     *
     * Duplicated from ExpressCheckout.
     *
     * @param Quote $quote
     * @param string $optionId
     */
    private function applyShippingMethod(Quote $quote, string $optionId): void
    {
        $shippingAddress = $quote->getShippingAddress();
        $shippingAddress->setCollectShippingRates(true);
        $shippingAddress->collectShippingRates();
        $shippingAddress->setShippingMethod($optionId);

        $extension = $quote->getExtensionAttributes();
        foreach (($extension ? $extension->getShippingAssignments() : null) ?? [] as $assignment) {
            $assignment->getShipping()->setMethod($optionId);
        }

        $this->recollectTotals($quote);
    }
}
