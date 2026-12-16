<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Cron;

use Monei\MoneiPayment\Service\Agent\AgentOrder;

/**
 * Cancel the agent orders that hold stock with no payment, 24 h after their AgentCheckout's last attempt
 */
class CleanUpAgentOrders
{
    /**
     * @var AgentOrder
     */
    private AgentOrder $agentOrder;

    /**
     * @param AgentOrder $agentOrder
     */
    public function __construct(AgentOrder $agentOrder)
    {
        $this->agentOrder = $agentOrder;
    }

    /**
     * Run the cleanup
     *
     * @return void
     */
    public function execute(): void
    {
        $this->agentOrder->cleanUp();
    }
}
