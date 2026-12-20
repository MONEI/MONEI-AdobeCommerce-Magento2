<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Controller\Agent;

use Monei\MoneiPayment\Service\Agent\AgentRoutes;

/**
 * The signed agent.quote route: `/monei/agent/quote/`
 */
class Quote extends SignedRoute
{
    protected const TYPE = AgentRoutes::QUOTE;
}
