<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Api\Service;

use Magento\Framework\Exception\LocalizedException;
use Monei\Model\Payment;
use Monei\MoneiPayment\Service\Api\OrderHeld;
use Monei\MoneiPayment\Service\Api\OutcomeUnknown;

/**
 * Monei create payment REST integration service interface.
 */
interface CreatePaymentInterface
{
    /**
     * Service execute method.
     *
     * @param array $data Payment data to create payment
     * @return Payment MONEI SDK Payment object
     * @throws OrderHeld If another payment of this order is paid, authorized or in progress
     * @throws OutcomeUnknown If MONEI gave no clear answer: the payment can exist
     * @throws LocalizedException If payment creation fails
     */
    public function execute(array $data): Payment;
}
