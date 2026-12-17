<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Cron;

use Monei\MoneiPayment\Service\Agent\AgentRegistration;

/**
 * Send again the AgentShop registrations that failed with no answer, 429 or 5xx
 */
class RetryAgentRegistration
{
    /**
     * @var AgentRegistration
     */
    private AgentRegistration $registration;

    /**
     * @param AgentRegistration $registration
     */
    public function __construct(AgentRegistration $registration)
    {
        $this->registration = $registration;
    }

    /**
     * Retry the failed registrations
     *
     * @return void
     */
    public function execute(): void
    {
        $this->registration->retry();
    }
}
