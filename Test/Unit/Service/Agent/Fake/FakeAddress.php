<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote\Address;

/**
 * A quote address whose totals and carrier rates are the figures a test gives
 */
class FakeAddress extends Address
{
    /**
     * The carrier rates: [code, carrier title, method title, base price, error message (optional)]
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: float}>
     */
    public array $rates = [];

    /**
     * @var string[] The errors of validate(); none means valid
     */
    public array $errors = [];

    /**
     * @var mixed What getDataModel() gives: the customer address that a tax calculation reads
     */
    public $dataModel = null;

    /**
     * Skip Magento's constructor: the fake needs none of its services
     */
    public function __construct()
    {
    }

    /**
     * The rates are fixed: nothing to collect
     *
     * @return $this
     */
    public function collectShippingRates()
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getDataModel($defaultBillingAddressId = null, $defaultShippingAddressId = null)
    {
        return $this->dataModel;
    }

    /**
     * @inheritDoc
     */
    public function validate()
    {
        return $this->errors === [] ? true : $this->errors;
    }

    /**
     * @inheritDoc
     */
    public function getGroupedAllShippingRates()
    {
        $rates = [];
        foreach ($this->rates as $rate) {
            $rates[] = new DataObject([
                'code' => $rate[0],
                'carrier_title' => $rate[1],
                'method_title' => $rate[2],
                'price' => $rate[3],
                'error_message' => $rate[4] ?? null,
            ]);
        }

        return $rates === [] ? [] : ['fake' => $rates];
    }
}
