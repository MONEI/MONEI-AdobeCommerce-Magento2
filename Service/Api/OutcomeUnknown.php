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
 * MONEI gave no clear answer (a timeout, a server error, an answer that the SDK cannot read). The request can have had
 * its effect: a payment with a saved card can be charged.
 */
class OutcomeUnknown extends LocalizedException
{
}
