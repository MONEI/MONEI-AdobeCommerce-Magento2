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
use Magento\Framework\Controller\Result\Redirect as MagentoRedirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Store\Model\StoreManagerInterface;
use Monei\Model\Payment;
use Monei\Model\PaymentNextAction;
use Monei\MoneiPayment\Api\LockManagerInterface;
use Monei\MoneiPayment\Api\Service\CreatePaymentInterface;
use Monei\MoneiPayment\Api\Service\Customer\CustomerServiceInterface;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Service\Api\CreatePayment;
use Monei\MoneiPayment\Service\Api\OrderHeld;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiPayment\Service\Shared\MoneiAmount;
use Monei\MoneiPayment\Service\Shared\PaymentMethodCodeMapper;

/**
 * Monei payment redirect controller.
 * Implements HttpGetActionInterface to specify it handles GET requests
 */
class Redirect implements HttpGetActionInterface
{
    /**
     * @var Session
     */
    private Session $checkoutSession;

    /**
     * @var CreatePaymentInterface
     */
    private CreatePaymentInterface $createPayment;

    /**
     * @var MagentoRedirect
     */
    private MagentoRedirect $resultRedirectFactory;

    /**
     * @var PaymentMethodCodeMapper
     */
    private PaymentMethodCodeMapper $paymentMethodCodeMapper;

    /**
     * @var CustomerServiceInterface
     */
    private CustomerServiceInterface $customerService;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var OrderPaymentRepositoryInterface
     */
    private OrderPaymentRepositoryInterface $orderPaymentRepository;

    /**
     * @var OrderRepositoryInterface
     */
    private OrderRepositoryInterface $orderRepository;

    /**
     * @var ManagerInterface
     */
    private ManagerInterface $messageManager;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * Constructor.
     *
     * @param Session $checkoutSession
     * @param CreatePaymentInterface $createPayment
     * @param MagentoRedirect $resultRedirectFactory
     * @param PaymentMethodCodeMapper $paymentMethodCodeMapper
     * @param CustomerServiceInterface $customerService
     * @param StoreManagerInterface $storeManager
     * @param OrderPaymentRepositoryInterface $orderPaymentRepository
     * @param OrderRepositoryInterface $orderRepository
     * @param ManagerInterface $messageManager
     * @param Logger $logger
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        Session $checkoutSession,
        CreatePaymentInterface $createPayment,
        MagentoRedirect $resultRedirectFactory,
        PaymentMethodCodeMapper $paymentMethodCodeMapper,
        CustomerServiceInterface $customerService,
        StoreManagerInterface $storeManager,
        OrderPaymentRepositoryInterface $orderPaymentRepository,
        OrderRepositoryInterface $orderRepository,
        ManagerInterface $messageManager,
        Logger $logger,
        LockManagerInterface $lockManager
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->createPayment = $createPayment;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->paymentMethodCodeMapper = $paymentMethodCodeMapper;
        $this->customerService = $customerService;
        $this->storeManager = $storeManager;
        $this->orderPaymentRepository = $orderPaymentRepository;
        $this->orderRepository = $orderRepository;
        $this->messageManager = $messageManager;
        $this->logger = $logger;
        $this->lockManager = $lockManager;
    }

    /**
     * Execute action to create payment and redirect to Monei.
     *
     * @return MagentoRedirect
     */
    public function execute()
    {
        // Ensure this page is not cached by Varnish
        $this->resultRedirectFactory->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $this->resultRedirectFactory->setHeader('Pragma', 'no-cache', true);

        /** @var OrderInterface $order */
        $order = $this->checkoutSession->getLastRealOrder();
        // The order is empty with an expired session, and on a reload after the cart was given back.
        if (!$order->getEntityId()
            || !in_array($order->getPayment()?->getMethod(), Monei::PAYMENT_METHODS_MONEI, true)
        ) {
            return $this->resultRedirectFactory->setPath('checkout/cart');
        }

        try {
            return $this->redirectToPayment($order);
        } catch (\Throwable $e) {
            $this->logger->error('[Redirect] The payment was not created', [
                'order_id' => $order->getIncrementId(),
                'error' => $e->getMessage()
            ]);

            return $this->handleFailure($order, $e);
        }
    }

    /**
     * Create the payment of the order and redirect to it.
     *
     * @param OrderInterface $order
     *
     * @return MagentoRedirect
     */
    private function redirectToPayment($order)
    {
        $data = [
            'amount' => MoneiAmount::toMinorUnits((float) $order->getBaseGrandTotal()),
            'currency' => $order->getBaseCurrencyCode(),
            'orderId' => $order->getIncrementId(),
            'customer' => $this->getCustomerDetails($order),
            'billingDetails' => $this->getAddressDetails($order->getBillingAddress()),
            'shippingDetails' => $this->getAddressDetails($order->getBillingAddress()),
        ];

        $allowedPaymentMethods = $this->getAllowedPaymentMethods($order);
        if ($allowedPaymentMethods) {
            $data['allowedPaymentMethods'] = $allowedPaymentMethods;
        }

        if ($order->getCustomerId()) {
            $moneiCustomerId = $this->customerService->getOrCreateCustomerId(
                (int) $order->getCustomerId(),
                (int) $this->storeManager->getStore()->getId(),
                (string) $order->getCustomerEmail(),
                $order->getCustomerFirstname() . ' ' . $order->getCustomerLastname(),
                (string) $this->getCustomerPhone($order)
            );
            if ($moneiCustomerId !== null) {
                $data['customerId'] = $moneiCustomerId;
                $data['platformCustomerId'] = (int) $order->getCustomerId();
            }
        }

        /** @var Payment $payment */
        $payment = $this->createPayment->execute($data);
        // The order copy predates the create call: a payment of an earlier redirect of this order can settle meanwhile.
        $orderPayment = $this->orderPaymentRepository->get((int) $order->getPayment()->getEntityId());
        CreatePayment::storePaymentMode($payment, $orderPayment);
        $this->orderPaymentRepository->save($orderPayment);
        $nextAction = $payment->getNextAction();

        if ($nextAction instanceof PaymentNextAction && $nextAction->getRedirectUrl()) {
            $this->resultRedirectFactory->setUrl($nextAction->getRedirectUrl());

            return $this->resultRedirectFactory;
        }

        return $this->resultRedirectFactory->setPath(
            'monei/payment/complete',
            ['orderId' => $order->getEntityId()]
        );
    }

    /**
     * Give the cart back, but only when no payment can hold the order: a second order could charge the buyer twice.
     *
     * @param OrderInterface $order
     * @param \Throwable $failure
     *
     * @return MagentoRedirect
     */
    private function handleFailure($order, \Throwable $failure)
    {
        try {
            // Without the lock, this save could overwrite an order that a callback settles at the same time.
            $isCanceled = !$failure instanceof OrderHeld && $this->lockManager->executeWithOrderLock(
                (string) $order->getIncrementId(),
                fn (): bool => $this->cancelUnpaidOrder((int) $order->getEntityId())
            );
            if (!$isCanceled) {
                $this->messageManager->addNoticeMessage(
                    __('This order already has a payment, so no new payment was started. Contact us if you do not receive a confirmation.')
                );

                return $this->resultRedirectFactory->setPath('checkout/onepage/success');
            }

            if (!$this->checkoutSession->restoreQuote()) {
                throw new LocalizedException(__('The cart of the order does not exist.'));
            }
            $this->messageManager->addErrorMessage(
                __('There was a problem processing your payment. Your cart has been restored so you can try again.')
            );
        } catch (\Throwable $e) {
            $this->logger->critical('[Redirect] The cart was not restored', [
                'order_id' => $order->getIncrementId(),
                'error' => $e->getMessage()
            ]);
            $this->messageManager->addErrorMessage(
                __('An unexpected error occurred. Please try again or contact customer support.')
            );
        }

        return $this->resultRedirectFactory->setPath('checkout/cart');
    }

    /**
     * Cancel the order, unless a payment can hold it.
     *
     * @param int $orderId
     *
     * @return bool False when the order is not canceled
     */
    private function cancelUnpaidOrder(int $orderId): bool
    {
        // The session's copy predates the create call: a callback can settle the order meanwhile.
        $order = $this->orderRepository->get($orderId);
        // Magento can cancel an authorized order, because it has no invoice.
        if ($order->getState() === Order::STATE_PROCESSING) {
            return false;
        }
        $order->cancel();
        // Magento keeps an order on hold without an error. The module holds an order whose paid amount is wrong.
        if (!$order->isCanceled()) {
            return false;
        }
        $this->orderRepository->save($order);

        return true;
    }

    /**
     * Get customer details from order for Monei payment.
     *
     * @param OrderInterface $order
     *
     * @return array|string[]
     */
    private function getCustomerDetails($order)
    {
        if (!$order->getEntityId()) {
            return [];
        }

        return [
            'email' => $order->getCustomerEmail(),
            'name' => $order->getCustomerFirstname() . ' ' . $order->getCustomerLastname(),
            'phone' => $this->getCustomerPhone($order),
        ];
    }

    /**
     * Get customer phone number from order.
     *
     * @param OrderInterface $order
     *
     * @return string
     */
    private function getCustomerPhone($order)
    {
        if ($order->getBillingAddress()) {
            return $order->getBillingAddress()->getTelephone();
        }

        return '';
    }

    /**
     * Get billing address details for Monei payment.
     *
     * @param Address $address
     *
     * @return array
     */
    private function getAddressDetails($address)
    {
        if (!$address->getEntityId()) {
            return [];
        }

        $streetAddress = $address->getStreet();
        $moneiAddress = [
            'name' => $address->getFirstname() . ' ' . $address->getLastname(),
            'email' => $address->getEmail(),
            'phone' => $address->getTelephone(),
            'company' => ($address->getCompany() ?? ''),
            'address' => [
                'country' => $address->getCountryId(),
                'city' => $address->getCity(),
                'line1' => ($streetAddress[0] ?? $streetAddress),
                'line2' => ($streetAddress[1] ?? ''),
                'zip' => $address->getPostcode(),
                'state' => $address->getRegion(),
            ],
        ];

        if (!$moneiAddress['company']) {
            unset($moneiAddress['company']);
        }

        if (!$moneiAddress['address']['line2']) {
            unset($moneiAddress['address']['line2']);
        }

        return $moneiAddress;
    }

    /**
     * Get allowed payment methods for the order.
     *
     * @param OrderInterface $order
     *
     * @return array
     */
    private function getAllowedPaymentMethods(OrderInterface $order): array
    {
        $payment = $order->getPayment();
        $paymentCode = $payment ? $payment->getMethod() : null;

        return $paymentCode
            ? $this->paymentMethodCodeMapper->execute($paymentCode)
            : [];
    }
}
