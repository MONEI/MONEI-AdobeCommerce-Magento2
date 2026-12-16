<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Model\Config\Backend;

use Magento\Config\Model\ResourceModel\Config\Data as ConfigResource;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Monei\MoneiPayment\Service\Agent\AgentRegistration;

/**
 * Backend model of the "Sell through AI agents" toggle.
 *
 * The registration call runs in a commit callback: never for a rolled-back save, and only after the new row is
 * committed, because the registration reads the committed toggle. The pending mark is written inside the save
 * transaction, so a retry sends the call when the process stops before the callback.
 */
class AgentToggle extends CredentialValue
{
    /**
     * @var AgentRegistration
     */
    private AgentRegistration $registration;

    /**
     * @var ConfigResource
     */
    private ConfigResource $configResource;

    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param RequestInterface $request
     * @param MessageManager $messageManager
     * @param AgentRegistration $registration
     * @param ConfigResource $configResource
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        RequestInterface $request,
        MessageManager $messageManager,
        AgentRegistration $registration,
        ConfigResource $configResource,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->registration = $registration;
        $this->configResource = $configResource;
        parent::__construct(
            $context,
            $registry,
            $config,
            $cacheTypeList,
            $request,
            $messageManager,
            $resource,
            $resourceCollection,
            $data
        );
    }

    /**
     * Keep the toggle off while MONEI has agent checkout off
     *
     * @return $this
     */
    public function beforeSave()
    {
        if ((string) $this->getValue() === '1' && $this->isValueChanged() && !$this->registration->isAvailable()) {
            $this->setValue('0');
            $this->messageManager->addWarningMessage(
                __('Agent sales could not be turned on: MONEI has AI agent checkout off. Try again later.')
            );
        }

        return parent::beforeSave();
    }

    /**
     * Register or deregister after the commit when the toggle changed
     *
     * @return $this
     */
    public function afterSave()
    {
        if ($this->isValueChanged()) {
            $this->applyAfterCommit();
        }

        return parent::afterSave();
    }

    /**
     * Apply the inherited toggle after the commit ("Use Default" or "Use Website")
     *
     * The inherited value can equal the deleted one; the registration call is idempotent.
     *
     * @return $this
     */
    public function afterDelete()
    {
        if (!$this->skipped) {
            $this->applyAfterCommit();
        }

        return parent::afterDelete();
    }

    /**
     * Mark the registrations pending now and send them after the commit
     *
     * @return void
     */
    private function applyAfterCommit(): void
    {
        $scope = $this->getScope() ?: ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
        $scopeId = (int) $this->getScopeId();
        $this->registration->markPending($scope, $scopeId);
        $this->configResource->addCommitCallback(function () use ($scope, $scopeId) {
            $this->registration->saveToggle($scope, $scopeId);
        });
    }
}
