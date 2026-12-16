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
 * The quote and order work of the agent routes. Order placing is not built yet: an order that reaches it gets a
 * temporary failure.
 */
class AgentHandler implements AgentHandlerInterface
{
    /**
     * @var AgentCatalog
     */
    private AgentCatalog $catalog;

    /**
     * @param AgentCatalog $catalog
     */
    public function __construct(AgentCatalog $catalog)
    {
        $this->catalog = $catalog;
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
        if (!$enabled || $mode !== $request['mode']) {
            return ['error' => 'mode'];
        }

        throw new RuntimeException('Agent orders are not available.');
    }
}
