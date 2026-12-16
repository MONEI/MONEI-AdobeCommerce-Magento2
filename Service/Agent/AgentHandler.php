<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

/**
 * The quote and order work of the agent routes
 */
class AgentHandler implements AgentHandlerInterface
{
    /**
     * @var AgentCatalog
     */
    private AgentCatalog $catalog;

    /**
     * @var AgentOrder
     */
    private AgentOrder $agentOrder;

    /**
     * @param AgentCatalog $catalog
     * @param AgentOrder $agentOrder
     */
    public function __construct(AgentCatalog $catalog, AgentOrder $agentOrder)
    {
        $this->catalog = $catalog;
        $this->agentOrder = $agentOrder;
    }

    /**
     * @inheritDoc
     */
    public function quote(array $request, int $storeId): array
    {
        return $this->catalog->calculate($request, $storeId)['quote'];
    }

    /**
     * @inheritDoc
     */
    public function order(array $request, int $storeId, string $mode, bool $enabled): array
    {
        return $this->agentOrder->submit($request, $storeId, $mode, $enabled);
    }
}
