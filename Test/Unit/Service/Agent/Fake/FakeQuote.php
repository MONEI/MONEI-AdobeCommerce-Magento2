<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use ReflectionClass;

/**
 * Magento's pricing, faked: a guest quote whose items, totals and rates are the figures a test gives. It prices
 * nothing itself, so a test of AgentCatalog checks only how the figures become the answer.
 */
class FakeQuote extends Quote
{
    /**
     * The item figures by product ID, for example ['name' => 'Tee', 'base_row_total' => 20.0, 'base_tax_amount' => 4.2]
     *
     * @var array<int, array>
     */
    public array $figures = [];

    /**
     * The products whose add fails as a stock error does, by product ID
     *
     * @var array<int, string>
     */
    public array $stockErrors = [];

    /**
     * @var bool
     */
    public bool $virtual = false;

    /**
     * @var FakeAddress
     */
    public FakeAddress $shipping;

    /**
     * @var FakeAddress
     */
    public FakeAddress $billing;

    /**
     * @var Item[]
     */
    private array $added = [];

    /**
     * Skip Magento's constructor: the fake needs none of its services
     */
    public function __construct()
    {
        $this->shipping = new FakeAddress();
        $this->billing = new FakeAddress();
    }

    /**
     * @inheritDoc
     */
    public function addProduct(
        Product $product,
        $request = null,
        $processMode = AbstractType::PROCESS_MODE_FULL
    ) {
        $id = (int) $product->getId();
        if (isset($this->stockErrors[$id])) {
            throw new LocalizedException(__($this->stockErrors[$id]));
        }
        /** @var Item $item */
        $item = (new ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        $item->addData($this->figures[$id] + ['qty' => $request->getData('qty')]);
        $this->added[] = $item;

        return $item;
    }

    /**
     * @inheritDoc
     */
    public function getAllItems()
    {
        return $this->added;
    }

    /**
     * @inheritDoc
     */
    public function isVirtual()
    {
        return $this->virtual;
    }

    /**
     * @inheritDoc
     */
    public function getShippingAddress()
    {
        return $this->shipping;
    }

    /**
     * @inheritDoc
     */
    public function getBillingAddress()
    {
        return $this->billing;
    }

    /**
     * The figures are fixed: nothing to collect
     *
     * @return $this
     */
    public function collectTotals()
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getExtensionAttributes()
    {
        return null;
    }
}
