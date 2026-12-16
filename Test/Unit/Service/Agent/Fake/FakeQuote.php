<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Payment;
use ReflectionClass;
use stdClass;

/**
 * Magento's pricing, faked: a guest quote whose items, totals and rates are the figures a test gives. It prices
 * nothing itself, so a test of AgentCatalog checks only how the figures become the answer.
 *
 * A clone is a new empty cart with the same figures, as each QuoteFactory::create() gives.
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
     * @var string[] Payment methods whose importData() refuses the cart, as an availability check does
     */
    public array $refusedMethods = [];

    /**
     * @var stdClass Shared by the clones: `next`, the next reserved order ID
     */
    public stdClass $sequence;

    /**
     * @var Payment
     */
    private Payment $payment;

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
        $this->sequence = (object) ['next' => 1234];
        $this->payment = $this->newPayment();
    }

    /**
     * A new empty cart with the same figures and addresses
     */
    public function __clone()
    {
        $this->shipping = clone $this->shipping;
        $this->billing = clone $this->billing;
        $this->payment = $this->newPayment();
        $this->added = [];
    }

    /**
     * Reserve the next order ID of the shared sequence
     *
     * @return $this
     */
    public function reserveOrderId()
    {
        $this->setReservedOrderId((string) $this->sequence->next);
        $this->sequence->next++;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getAllVisibleItems()
    {
        return $this->added;
    }

    /**
     * @inheritDoc
     */
    public function getPayment()
    {
        return $this->payment;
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
        $item->addData($this->figures[$id] + ['qty' => $request->getData('qty'), 'product_id' => $id]);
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

    /**
     * Get a quote payment whose importData() sets the method, or refuses a method in $refusedMethods. As in Magento,
     * the payment of an unsaved quote has no quote, and its importData() fails.
     *
     * @return Payment
     */
    private function newPayment(): Payment
    {
        $quote = $this;

        return new class ($quote) extends Payment {
            /**
             * @var FakeQuote
             */
            private FakeQuote $cart;

            /**
             * @param FakeQuote $cart
             */
            public function __construct(FakeQuote $cart)
            {
                $this->cart = $cart;
            }

            /**
             * @inheritDoc
             */
            public function importData(array $data)
            {
                if ($this->getQuote() === null) {
                    throw new \LogicException('Magento reads the store of the payment quote, so importData() fails.');
                }
                if (in_array($data['method'], $this->cart->refusedMethods, true)) {
                    throw new LocalizedException(__('The requested Payment Method is not available.'));
                }
                $this->setMethod($data['method']);

                return $this;
            }
        };
    }
}
