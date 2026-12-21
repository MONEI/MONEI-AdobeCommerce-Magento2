<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\ViewModel;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;

/**
 * The "WebMCP for browser agents" setting, for the storefront head flag.
 */
class WebMcp implements ArgumentInterface
{
    /**
     * @var MoneiPaymentModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moduleConfig;

    /**
     * @param MoneiPaymentModuleConfigInterface $moduleConfig
     */
    public function __construct(MoneiPaymentModuleConfigInterface $moduleConfig)
    {
        $this->moduleConfig = $moduleConfig;
    }

    /**
     * Check if browser agents get the MONEI tools in this store
     *
     * @return bool
     */
    public function isWebMcpEnabled(): bool
    {
        return $this->moduleConfig->isWebMcpEnabled();
    }
}
