<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment;
use ReflectionClass;
use stdClass;

/**
 * A sales order in an in-memory order table. A loaded copy shares the stored order's data, items, payment and
 * comments, as a fresh read of the database row would. Cancel, hold and invoice follow Magento's rules for the states
 * the agent order meets: no cancel of a held, cancelled, complete, closed or fully paid order; no hold of a
 * cancelled, complete, closed or held order; no invoice of those or of a paid order.
 */
class FakeOrder extends Order
{
    /**
     * @var stdClass The order table: `orders` by entity ID
     */
    private stdClass $table;

    /**
     * @var Payment
     */
    public Payment $payment;

    /**
     * @var Address|null
     */
    public ?Address $billing = null;

    /**
     * @var Address|null
     */
    public ?Address $shipping = null;

    /**
     * @var string[]
     */
    public array $comments = [];

    /**
     * @var Item[]
     */
    public array $items = [];

    /**
     * @var bool Magento's canCancel() is false for a reason the fake does not model (a payment review)
     */
    public bool $refusesCancel = false;

    /**
     * Skip Magento's constructor: the fake needs none of its services
     *
     * @param stdClass $table
     */
    public function __construct(stdClass $table)
    {
        $this->table = $table;
        $this->payment = (new ReflectionClass(Payment::class))->newInstanceWithoutConstructor();
    }

    /**
     * Read a stored order: this copy shares its row
     *
     * @param int $modelId
     * @param string|null $field
     * @return $this
     */
    public function load($modelId, $field = null)
    {
        $stored = $this->table->orders[(int) $modelId] ?? null;
        if ($stored !== null) {
            $this->share($stored);
        }

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function loadByIncrementIdAndStoreId($incrementId, $storeId)
    {
        foreach ($this->table->orders as $stored) {
            if ($stored->getIncrementId() === (string) $incrementId && (int) $stored->getStoreId() === (int) $storeId) {
                $this->share($stored);
            }
        }

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getId()
    {
        return $this->getData('entity_id');
    }

    /**
     * @inheritDoc
     */
    public function getEntityId()
    {
        return $this->getData('entity_id');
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
    public function getBillingAddress()
    {
        return $this->billing;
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
    public function getBaseTotalDue()
    {
        return max(0.0, round((float) $this->getBaseGrandTotal() - (float) $this->getBaseTotalPaid(), 2));
    }

    /**
     * @inheritDoc
     */
    public function canCancel()
    {
        return !$this->refusesCancel
            && !in_array($this->getState(), [self::STATE_HOLDED, self::STATE_CANCELED, self::STATE_COMPLETE, self::STATE_CLOSED], true)
            && (float) $this->getBaseTotalPaid() <= 0.0;
    }

    /**
     * Cancel, and release the items as Magento's cancel does
     *
     * @return $this
     */
    public function cancel()
    {
        if ($this->canCancel()) {
            $this->setState(self::STATE_CANCELED)->setStatus(self::STATE_CANCELED);
            foreach ($this->items as $item) {
                $item->setQtyCanceled($item->getQtyOrdered());
            }
        }

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function canHold()
    {
        return !in_array($this->getState(), [self::STATE_CANCELED, self::STATE_COMPLETE, self::STATE_CLOSED, self::STATE_HOLDED], true);
    }

    /**
     * @inheritDoc
     */
    public function hold()
    {
        if (!$this->canHold()) {
            throw new LocalizedException(__('A hold action is not available.'));
        }
        $this->setHoldBeforeState($this->getState())->setHoldBeforeStatus($this->getStatus());
        $this->setState(self::STATE_HOLDED)->setStatus(self::STATE_HOLDED);

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function canInvoice()
    {
        return !in_array($this->getState(), [self::STATE_CANCELED, self::STATE_COMPLETE, self::STATE_CLOSED, self::STATE_HOLDED], true)
            && (float) $this->getBaseTotalDue() > 0.0;
    }

    /**
     * @inheritDoc
     */
    public function hasInvoices()
    {
        return (int) $this->getData('fake_invoices') > 0;
    }

    /**
     * Register an invoice of the whole total, as a captured invoice does
     *
     * @return void
     */
    public function invoice(): void
    {
        $this->setBaseTotalPaid($this->getBaseGrandTotal())->setData('fake_invoices', (int) $this->getData('fake_invoices') + 1);
    }

    /**
     * @inheritDoc
     */
    public function getAllItems()
    {
        return $this->items;
    }

    /**
     * @inheritDoc
     */
    public function getAllVisibleItems()
    {
        return $this->items;
    }

    /**
     * Add an order line of a simple product
     *
     * @param int $productId
     * @param float $qty
     * @return $this
     */
    public function addLine(int $productId, float $qty): self
    {
        /** @var Item $item */
        $item = (new ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        $item->setData(['item_id' => count($this->items) + 1, 'product_id' => $productId, 'sku' => 'sku-' . $productId, 'qty_ordered' => $qty]);
        $this->items[] = $item;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function addCommentToStatusHistory($comment, $status = false, $isVisibleOnFront = false)
    {
        $this->comments[] = (string) $comment;

        return $this;
    }

    /**
     * The comments live in $comments
     *
     * @return array
     */
    public function getStatusHistories()
    {
        return [];
    }

    /**
     * Mark the order paid as an invoice of the whole total does
     *
     * @param string|null $paymentId The payment the order records as succeeded; null for a payment by hand
     * @return $this
     */
    public function pay(?string $paymentId): self
    {
        $this->setState(self::STATE_PROCESSING)->setBaseTotalPaid($this->getBaseGrandTotal());
        if ($paymentId !== null) {
            $this->setData('monei_payment_id', $paymentId);
            $this->payment->setAdditionalInformation('monei_payment_status', 'SUCCEEDED');
        }

        return $this;
    }

    /**
     * Share the row of a stored order
     *
     * @param FakeOrder $stored
     * @return void
     */
    private function share(FakeOrder $stored): void
    {
        $this->_data = &$stored->_data;
        $this->comments = &$stored->comments;
        $this->items = &$stored->items;
        $this->payment = $stored->payment;
        $this->billing = $stored->billing;
        $this->shipping = $stored->shipping;
        $this->refusesCancel = &$stored->refusesCancel;
    }
}
