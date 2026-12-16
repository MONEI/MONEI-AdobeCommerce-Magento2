<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Payment;
use ReflectionClass;
use stdClass;

/**
 * A sales order in an in-memory order table. A loaded copy shares the stored order's data, payment and comments, as
 * a fresh read of the database row would. Cancel and canCancel follow Magento's rules for the states the agent
 * order meets: no cancel of a held, cancelled, complete, closed or fully paid order.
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
     * @inheritDoc
     */
    public function cancel()
    {
        if ($this->canCancel()) {
            $this->setState(self::STATE_CANCELED)->setStatus(self::STATE_CANCELED);
        }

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
        $this->payment = $stored->payment;
        $this->billing = $stored->billing;
        $this->shipping = $stored->shipping;
        $this->refusesCancel = &$stored->refusesCancel;
    }
}
