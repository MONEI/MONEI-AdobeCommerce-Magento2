<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use RuntimeException;

/**
 * A quote whose subtotal or a line net is below zero, for example after a cart rule. The quote route answers 422.
 */
class NegativeAmount extends RuntimeException
{
}
