<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Controller\Payment;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Monei\MoneiPayment\Api\Service\Checkout\CreateLoggedMoneiPaymentVaultInterface;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Service\Api\OutcomeUnknown;
use Monei\MoneiPayment\Service\Checkout\CartRecovery;
use Psr\Log\LoggerInterface;

/**
 * Controller for handling direct form submission and redirection for vault payments
 */
class VaultRedirect implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * @var CustomerSession
     */
    protected $customerSession;

    /**
     * @var CheckoutSession
     */
    protected $checkoutSession;

    /**
     * @var CreateLoggedMoneiPaymentVaultInterface
     */
    protected $createLoggedMoneiPaymentVault;

    /**
     * @var FormKeyValidator
     */
    protected $formKeyValidator;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var Redirect
     */
    protected $redirect;

    /**
     * @var ManagerInterface
     */
    protected $messageManager;

    /**
     * @var RequestInterface
     */
    protected $request;

    /**
     * @var CartRecovery
     */
    private CartRecovery $cartRecovery;

    /**
     * @param CustomerSession $customerSession
     * @param CheckoutSession $checkoutSession
     * @param CreateLoggedMoneiPaymentVaultInterface $createLoggedMoneiPaymentVault
     * @param FormKeyValidator $formKeyValidator
     * @param LoggerInterface $logger
     * @param Redirect $redirect
     * @param ManagerInterface $messageManager
     * @param RequestInterface $request
     * @param CartRecovery $cartRecovery
     */
    public function __construct(
        CustomerSession $customerSession,
        CheckoutSession $checkoutSession,
        CreateLoggedMoneiPaymentVaultInterface $createLoggedMoneiPaymentVault,
        FormKeyValidator $formKeyValidator,
        LoggerInterface $logger,
        Redirect $redirect,
        ManagerInterface $messageManager,
        RequestInterface $request,
        CartRecovery $cartRecovery
    ) {
        $this->customerSession = $customerSession;
        $this->checkoutSession = $checkoutSession;
        $this->createLoggedMoneiPaymentVault = $createLoggedMoneiPaymentVault;
        $this->formKeyValidator = $formKeyValidator;
        $this->logger = $logger;
        $this->redirect = $redirect;
        $this->messageManager = $messageManager;
        $this->request = $request;
        $this->cartRecovery = $cartRecovery;
    }

    /**
     * @inheritDoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        $this->redirect->setPath('checkout/cart');

        return new InvalidRequestException(
            $this->redirect,
            [__('Invalid form key. Please refresh the page.')]
        );
    }

    /**
     * @inheritDoc
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // Check for form_key in the request
        $formKey = $request->getParam('form_key');
        if ($formKey) {
            // If form key exists, let Magento validate it normally
            return null;
        }

        // If there's no form key in the request, bypass CSRF validation
        // This allows both scenarios - form submissions with form key and direct API calls
        return true;
    }

    /**
     * Execute the vault redirect action.
     *
     * @return Redirect
     */
    public function execute()
    {
        /** @var OrderInterface|null $order */
        $order = $this->checkoutSession->getLastRealOrder();
        if (!$order || !$order->getEntityId()
            || !in_array($order->getPayment()?->getMethod(), Monei::PAYMENT_METHODS_MONEI, true)
        ) {
            $this->messageManager->addErrorMessage(__('No order found. Please return to checkout and try again.'));

            return $this->redirect->setPath('checkout/cart');
        }
        // Another site can send this request, so it must not change the order.
        if (!$this->formKeyValidator->validate($this->request)) {
            $this->messageManager->addErrorMessage(
                __('Invalid form key. Please refresh the page and try again.')
            );

            return $this->redirect->setPath('checkout/cart');
        }

        try {
            $publicHash = (string) $this->request->getParam('public_hash');
            if (empty($publicHash)) {
                throw new LocalizedException(__('No payment method selected.'));
            }

            // Create the payment using the vault token and order data
            $result = $this->createLoggedMoneiPaymentVault->execute(
                (string) $order->getQuoteId(),
                $publicHash
            );
        } catch (OutcomeUnknown $e) {
            $this->logFailure($order, $e);
            // MONEI charges a saved card when it creates the payment, so the buyer can be charged already.
            $this->messageManager->addNoticeMessage(
                __('We could not confirm your payment. Do not pay again. Contact us if you do not receive a confirmation.')
            );

            return $this->redirect->setPath('checkout/onepage/success');
        } catch (\Throwable $e) {
            $this->logFailure($order, $e);

            return $this->redirect->setPath($this->cartRecovery->recover($order, $e));
        }

        $this->checkoutSession->setLastMoneiPaymentId($result['payment_id']);
        $this->logger->info('[Vault] Payment created successfully', [
            'order_id' => $order->getIncrementId(),
            'payment_id' => $result['payment_id'],
        ]);

        return empty($result['redirect_url'])
            ? $this->redirect->setPath('monei/payment/complete', ['id' => $result['payment_id']])
            : $this->redirect->setUrl($result['redirect_url']);
    }

    /**
     * @param OrderInterface $order
     * @param \Throwable $failure
     * @return void
     */
    private function logFailure(OrderInterface $order, \Throwable $failure): void
    {
        $this->logger->critical('[Vault] The payment was not created', [
            'order_id' => $order->getIncrementId(),
            'error' => $failure->getMessage()
        ]);
    }
}
