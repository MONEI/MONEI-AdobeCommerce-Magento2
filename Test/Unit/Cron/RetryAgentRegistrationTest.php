<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Cron;

use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;
use PHPUnit\Framework\TestCase;

/**
 * The AgentShop registration retry job, as etc/crontab.xml declares it, over a real AgentRegistration.
 */
class RetryAgentRegistrationTest extends TestCase
{
    use RegistrationFakes;

    protected function setUp(): void
    {
        $this->setUpRegistrationFakes();
    }

    /**
     * Contract test 18. Bug: a register that failed with a 5xx is never sent again by cron, or the job runs less
     * often than every 5 minutes.
     */
    public function testTheCronJobRetriesAFailedRegisterEveryFiveMinutes(): void
    {
        $crontab = simplexml_load_file(dirname(__DIR__, 3) . '/etc/crontab.xml');
        $job = $crontab->xpath("//job[@name='monei_retry_agent_registration']")[0];
        $this->connect('default', 0, 'test', 'mk_test_a', 'mksec_a');
        $this->db->rows['default/0/payment/monei/agent_enabled'] = '1';
        $this->server = $this->monei(503);
        $registration = $this->registration();
        $registration->saveToggle('default', 0);
        $this->server = $this->monei(200);

        $class = (string) $job['instance'];
        (new $class($registration))->{(string) $job['method']}();

        $this->assertSame('*/5 * * * *', (string) $job->schedule);
        $this->assertSame(
            ['{"installPrefix":"","enabled":true}', '{"installPrefix":"","enabled":true}'],
            array_column($this->puts(), 'body')
        );
        $this->assertTrue($registration->state('default', 0, 'test')['enabled']);
    }
}
