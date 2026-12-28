<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Fake;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Monei\MoneiPayment\Service\Connect\Broker;
use Monei\MoneiPayment\Service\Connect\ConnectService;
use Monei\MoneiPayment\Service\Connect\LockedCredentials;
use Monei\MoneiPayment\Test\Unit\Service\Agent\Fake\RegistrationFakes;

/**
 * A real ConnectService for the admin modules that read the keys of a config scope.
 *
 * The config in effect is $this->config. The committed rows that AgentRegistration reads are $this->db->rows, apart
 * from it, so a read of the wrong one fails. Stores 1 and 2 are in website 1, store 3 in website 2.
 */
trait ConnectServiceFakes
{
    use PaymentMethodsFakes;
    use RegistrationFakes;

    /**
     * Get the service. Call setUpPaymentMethodsFakes() and setUpRegistrationFakes() first
     *
     * @return ConnectService
     */
    protected function connectService(): ConnectService
    {
        return new ConnectService(
            $this->flags,
            $this->fakeScopeConfig(),
            $this->fakeConfigWriter(),
            $this->createMock(TypeListInterface::class),
            $this->moneiApiClient(),
            new Broker(),
            $this->createMock(DateTime::class),
            $this->recordingLogger(),
            $this->createMock(LockedCredentials::class),
            $this->storeManager(),
            $this->registration(),
            $this->availablePaymentMethods()
        );
    }
}
