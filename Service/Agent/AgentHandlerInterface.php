<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Framework\Exception\LocalizedException;
use RuntimeException;

/**
 * The quote and order work behind AgentRoutes. It gets only verified, valid requests: AgentRoutes checked the
 * signature and the fields first.
 */
interface AgentHandlerInterface
{
    /**
     * Price an `agent.quote` request
     *
     * @param array $request The verified request, with null fields removed
     * @param int $storeId
     * @return array The quote answer
     * @throws NegativeAmount A subtotal or a line net below zero
     * @throws LocalizedException|RuntimeException A temporary failure
     */
    public function quote(array $request, int $storeId): array;

    /**
     * Answer an `agent.order` request
     *
     * @param array $request The verified request, with null fields removed
     * @param int $storeId
     * @param string $mode The store view's mode
     * @param bool $enabled Whether agent sales are on for the store view
     * @return array The order answer
     * @throws LocalizedException|RuntimeException A temporary failure, for example a lock wait that ran out
     */
    public function order(array $request, int $storeId, string $mode, bool $enabled): array;
}
