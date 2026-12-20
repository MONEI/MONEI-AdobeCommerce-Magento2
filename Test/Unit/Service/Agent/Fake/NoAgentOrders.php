<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Api\Config\MoneiBizumPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Config\MoneiCardPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\LockManagerInterface as OrderLockManagerInterface;
use Monei\MoneiPayment\Service\Agent\AgentAttempts;
use Monei\MoneiPayment\Service\Agent\AgentCatalog;
use Monei\MoneiPayment\Service\Agent\AgentOrder;
use Monei\MoneiPayment\Service\Api\CreatePayment;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Logger;
use ReflectionClass;

/**
 * A real AgentOrder over an empty attempt table, for the payment processor tests of ordinary orders: no order is an
 * agent order. The services it uses only for agent orders are inert.
 */
trait NoAgentOrders
{
    /**
     * @return AgentOrder
     */
    private function agentOrderWithNoRows(): AgentOrder
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn(new MemoryAttemptAdapter());
        $resource->method('getTableName')->willReturnArgument(0);

        return new AgentOrder(
            new AgentAttempts($resource),
            (new ReflectionClass(AgentCatalog::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(CreatePayment::class))->newInstanceWithoutConstructor(),
            $this->createMock(MoneiApiClient::class),
            $this->createMock(CartRepositoryInterface::class),
            $this->createMock(QuoteManagement::class),
            $this->createMock(OrderFactory::class),
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(LockManagerInterface::class),
            $this->createMock(OrderLockManagerInterface::class),
            $this->createMock(DateTime::class),
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(MoneiCardPaymentModuleConfigInterface::class),
            $this->createMock(MoneiBizumPaymentModuleConfigInterface::class),
            $this->createMock(Logger::class)
        );
    }
}
