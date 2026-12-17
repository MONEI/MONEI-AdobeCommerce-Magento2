<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Block\System\Config\Form\Field;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Monei\MoneiPayment\Service\Agent\AgentFeed;
use Monei\MoneiPayment\Service\Agent\AgentRegistration;
use Monei\MoneiPayment\Service\Connect\CallbackUrl;
use Throwable;

/**
 * The "Sell through AI agents" row, for the scope being edited.
 *
 * It shows only while MONEI has agent checkout on, and only at a Connect scope, at a scope with an enabled
 * registration in any mode (so the merchant can turn off an AgentShop of a mode that is no longer current), or
 * while agent sales are on at a scope that must reconnect. Each render (the admin config page load) also retries
 * and aligns the registrations, at most once a minute.
 *
 * The registration state holds the signing secret: only named fields of it reach the page.
 */
class AgentToggle extends Field
{
    private const RECONCILE_CACHE = 'monei_agent_reconcile';
    private const RECONCILE_LIFETIME = 60;

    /**
     * @var CallbackUrl
     */
    private CallbackUrl $callbackUrl;

    /**
     * @var AgentRegistration
     */
    private AgentRegistration $registration;

    /**
     * @var string
     */
    private string $notesHtml = '';

    /**
     * @param Context $context
     * @param CallbackUrl $callbackUrl
     * @param AgentRegistration $registration
     * @param array $data
     * @param SecureHtmlRenderer|null $secureRenderer
     */
    public function __construct(
        Context $context,
        CallbackUrl $callbackUrl,
        AgentRegistration $registration,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null
    ) {
        $this->callbackUrl = $callbackUrl;
        $this->registration = $registration;
        parent::__construct($context, $data, $secureRenderer);
    }

    /**
     * Render the row, or nothing where the toggle does not apply
     *
     * @param AbstractElement $element
     * @return string
     */
    public function render(AbstractElement $element)
    {
        $this->reconcile();
        $scopeOfRequest = $this->callbackUrl->scope(
            $this->getRequest()->getParam('website'),
            $this->getRequest()->getParam('store')
        );
        if ($scopeOfRequest === null || !$this->registration->isAvailable()) {
            return '';
        }
        [$scope, $scopeId] = $scopeOfRequest;
        $mode = $this->registration->mode($scope, $scopeId);
        $reconnect = false;
        $registered = false;
        foreach (AgentRegistration::MODES as $anyMode) {
            $state = $this->registration->state($scope, $scopeId, $anyMode);
            $reconnect = $reconnect || !empty($state['reconnect']);
            $registered = $registered || !empty($state['enabled']);
        }
        $reconnect = $reconnect && (string) $element->getValue() === '1';
        if (!$reconnect && !$registered && !$this->registration->isConnectScope($scope, $scopeId, $mode)) {
            return '';
        }
        $this->notesHtml = $this->notesHtml($this->registration->state($scope, $scopeId, $mode), $reconnect);

        return parent::render($element);
    }

    /**
     * Render the toggle with its notes
     *
     * @param AbstractElement $element
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element)
    {
        return parent::_getElementHtml($element) . $this->notesHtml;
    }

    /**
     * Retry and align the registrations, at most once a minute
     *
     * @return void
     */
    private function reconcile(): void
    {
        if ($this->_cache->load(self::RECONCILE_CACHE)) {
            return;
        }
        $this->_cache->save('1', self::RECONCILE_CACHE, [], self::RECONCILE_LIFETIME);
        try {
            $this->registration->reconcile();
        } catch (Throwable $e) {
            // The settings page must load also when the registration fails.
            $this->_logger->error('[Agent] AgentShop reconcile on admin load failed: ' . get_class($e));
        }
    }

    /**
     * Render the reconnect prompt, the refusals, the AgentShop profile and the feed URL of a registration
     *
     * @param array $state
     * @param bool $reconnect
     * @return string
     */
    private function notesHtml(array $state, bool $reconnect): string
    {
        $messages = [];
        if ($reconnect) {
            $messages[] = ['warning', __('Reconnect with MONEI')];
        }
        $status = $state['httpStatus'] ?? null;
        if ($status === 400) {
            $messages[] = ['error', __('MONEI rejected the agent shop registration. Check the storefront address.')];
        } elseif ($status === 409) {
            $messages[] = [
                'error',
                __('This storefront is registered to another MONEI account. Contact MONEI support.'),
            ];
        } elseif ($status !== null && !$reconnect && !isset($state['pending'])) {
            // No retry sends this call again: only a new save of the setting does.
            $messages[] = [
                'error',
                __('MONEI did not apply the agent shop change (HTTP %1). Save the setting again.', $status),
            ];
        }
        if (isset($state['duplicateOf'])) {
            $messages[] = [
                'error',
                __(
                    'Another scope (%1) already sells this storefront through AI agents in this mode.',
                    $state['duplicateOf']
                ),
            ];
        }
        $html = '';
        foreach ($messages as [$type, $text]) {
            $html .= '<div class="message message-' . $type . '">' . $this->_escaper->escapeHtml((string) $text)
                . '</div>';
        }
        if (!empty($state['enabled']) && !empty($state['profileUrl'])) {
            $feedUrl = AgentRegistration::storefrontUrl($state) . '/' . AgentFeed::FILE;
            $html .= '<p class="note"><a href="' . $this->_escaper->escapeUrl((string) $state['profileUrl'])
                . '" target="_blank" rel="noopener noreferrer">'
                . $this->_escaper->escapeHtml((string) __('Agent shop profile')) . '</a></p>'
                . '<p class="note">' . $this->_escaper->escapeHtml((string) __('OpenAI product feed: %1', $feedUrl))
                . '</p>';
        }

        return $html;
    }
}
