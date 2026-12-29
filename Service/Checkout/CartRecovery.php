<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Checkout;

use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Monei\MoneiPayment\Api\LockManagerInterface;
use Monei\MoneiPayment\Service\Api\OrderHeld;
use Monei\MoneiPayment\Service\Logger;

/**
 * Cancels the last order of the buyer and gives the cart back, but only when no payment can hold the order: a second
 * order could charge the buyer twice.
 */
class CartRecovery
{
    /**
     * @var Session
     */
    private Session $checkoutSession;

    /**
     * @var OrderRepositoryInterface
     */
    private OrderRepositoryInterface $orderRepository;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $lockManager;

    /**
     * @var ManagerInterface
     */
    private ManagerInterface $messageManager;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @param Session $checkoutSession
     * @param OrderRepositoryInterface $orderRepository
     * @param LockManagerInterface $lockManager
     * @param ManagerInterface $messageManager
     * @param Logger $logger
     */
    public function __construct(
        Session $checkoutSession,
        OrderRepositoryInterface $orderRepository,
        LockManagerInterface $lockManager,
        ManagerInterface $messageManager,
        Logger $logger
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->orderRepository = $orderRepository;
        $this->lockManager = $lockManager;
        $this->messageManager = $messageManager;
        $this->logger = $logger;
    }

    /**
     * Recover the cart of the order and tell the buyer the result
     *
     * @param OrderInterface $order The last order of the checkout session, paid with a MONEI method
     * @param \Throwable|null $failure Why the payment failed, or null when the buyer canceled it
     *
     * @return string The path of the page to show
     */
    public function recover(OrderInterface $order, ?\Throwable $failure = null): string
    {
        try {
            // Without the lock, this save could overwrite an order that a callback settles at the same time. The
            // callback of a canceled payment often holds the lock when the buyer comes back.
            $isCanceled = !$failure instanceof OrderHeld && $this->lockManager->executeWithOrderLock(
                (string) $order->getIncrementId(),
                fn (): bool => $this->cancelUnpaidOrder((int) $order->getEntityId()),
                LockManagerInterface::DEFAULT_MAX_WAIT_TIME
            );
            if (!$isCanceled) {
                $this->messageManager->addNoticeMessage($failure === null
                    ? __('This order already has a payment, so it was not canceled. Contact us if you do not receive a confirmation.')
                    : __('This order already has a payment, so no new payment was started. Contact us if you do not receive a confirmation.'));

                return 'checkout/onepage/success';
            }

            if (!$this->checkoutSession->restoreQuote()) {
                throw new LocalizedException(__('The cart of the order does not exist.'));
            }
            if ($failure === null) {
                $this->messageManager->addNoticeMessage(__('Payment was canceled. Quote was restored.'));
            } else {
                $this->messageManager->addErrorMessage(
                    __('There was a problem processing your payment. Your cart has been restored so you can try again.')
                );
            }
        } catch (\Throwable $e) {
            $this->logger->critical('[CartRecovery] The cart was not restored', [
                'order_id' => $order->getIncrementId(),
                'error' => $e->getMessage()
            ]);
            $this->messageManager->addErrorMessage(
                __('An unexpected error occurred. Please try again or contact customer support.')
            );
        }

        return 'checkout/cart';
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
        // The session's copy is older than this request: a callback can settle the order meanwhile.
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
}
