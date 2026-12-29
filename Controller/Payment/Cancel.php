<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Controller\Payment;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Redirect as MagentoRedirect;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Service\Checkout\CartRecovery;

/**
 * Monei payment cancel controller.
 * Implements HttpGetActionInterface to specify it handles GET requests
 */
class Cancel implements HttpGetActionInterface
{
    /**
     * @var Session
     */
    private Session $checkoutSession;

    /**
     * @var CartRecovery
     */
    private CartRecovery $cartRecovery;

    /**
     * @var MagentoRedirect
     */
    private MagentoRedirect $resultRedirectFactory;

    /**
     * @var HttpRequest
     */
    private HttpRequest $request;

    /**
     * Constructor.
     *
     * @param Session $checkoutSession
     * @param CartRecovery $cartRecovery
     * @param MagentoRedirect $resultRedirectFactory
     * @param HttpRequest $request
     */
    public function __construct(
        Session $checkoutSession,
        CartRecovery $cartRecovery,
        MagentoRedirect $resultRedirectFactory,
        HttpRequest $request
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->cartRecovery = $cartRecovery;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->request = $request;
    }

    /**
     * Execute action to cancel payment and restore quote.
     * This controller handles GET requests for payment cancellation
     *
     * @return MagentoRedirect
     */
    public function execute()
    {
        $order = $this->checkoutSession->getLastRealOrder();
        // With no checkout session (another browser, an expired session) the order is empty.
        if (!$order->getEntityId()
            || !in_array($order->getPayment()?->getMethod(), Monei::PAYMENT_METHODS_MONEI, true)
        ) {
            return $this->resultRedirectFactory->setPath('checkout/cart');
        }

        return $this->resultRedirectFactory->setPath($this->cartRecovery->recover($order));
    }
}
