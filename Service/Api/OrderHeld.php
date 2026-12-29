<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Api;

use Magento\Framework\Exception\LocalizedException;

/**
 * MONEI refused a new payment because another payment of the same order is paid, authorized or in progress.
 * The buyer must not get the cart back: a second order could charge them twice.
 */
class OrderHeld extends LocalizedException
{
}
