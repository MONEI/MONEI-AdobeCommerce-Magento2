<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Controller\Adminhtml\Order;

use Magento\Backend\App\Action\Context;
use Magento\Backend\App\Action;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\OrderFactory;
use Monei\MoneiPayment\Api\Data\OrderInterface as MoneiOrderInterface;
use Monei\MoneiPayment\Api\Data\PaymentInfoInterface;
use Monei\MoneiPayment\Api\Service\CancelPaymentInterface;
use Psr\Log\LoggerInterface;

/**
 * Admin controller for cancel order with Monei payment.
 */
class Cancel extends Action
{
    /**
     * Authorization level of a basic admin session.
     *
     * @see _isAllowed()
     */
    public const ADMIN_RESOURCE = 'Magento_Sales::cancel';

    /**
     * @var JsonFactory
     */
    private $resultJsonFactory;

    /**
     * @var CancelPaymentInterface
     */
    private $cancelPaymentService;

    /**
     * @var OrderManagementInterface
     */
    private $orderManagement;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var SerializerInterface
     */
    private $serializer;

    /**
     * @var OrderFactory
     */
    private OrderFactory $orderFactory;

    /**
     * Constructor for Cancel controller.
     *
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param CancelPaymentInterface $cancelPaymentService
     * @param OrderManagementInterface $orderManagement
     * @param OrderRepositoryInterface $orderRepository
     * @param LoggerInterface $logger
     * @param SerializerInterface $serializer
     * @param OrderFactory $orderFactory
     */
    public function __construct(
        Context $context,
        JsonFactory $resultJsonFactory,
        CancelPaymentInterface $cancelPaymentService,
        OrderManagementInterface $orderManagement,
        OrderRepositoryInterface $orderRepository,
        LoggerInterface $logger,
        SerializerInterface $serializer,
        OrderFactory $orderFactory
    ) {
        parent::__construct($context);
        $this->resultJsonFactory = $resultJsonFactory;
        $this->cancelPaymentService = $cancelPaymentService;
        $this->orderManagement = $orderManagement;
        $this->orderRepository = $orderRepository;
        $this->logger = $logger;
        $this->serializer = $serializer;
        $this->orderFactory = $orderFactory;
    }

    /**
     * @inheritdoc
     *
     * @return Json
     */
    public function execute(): Json
    {
        $params = $this->getRequest()->getParams();

        // Debug logging for incoming parameters
        $this->logger->debug('[AdminCancel] Parameters', $params);

        /** @var Json $resultJson */
        $resultJson = $this->resultJsonFactory->create();
        if (!isset($params['cancellation_reason']) || !isset($params['order_id'])) {
            $missingParams = [];
            if (!isset($params['cancellation_reason'])) {
                $missingParams[] = 'cancellation_reason';
            }
            if (!isset($params['order_id'])) {
                $missingParams[] = 'order_id';
            }

            $message = sprintf(
                'Required parameter%s %s %s missing or empty.',
                count($missingParams) > 1 ? 's' : '',
                implode(', ', $missingParams),
                count($missingParams) > 1 ? 'are' : 'is'
            );

            $this->messageManager->addErrorMessage(__($message));
            $this->logger->error(
                '[AdminCancel] Invalid parameters',
                [
                    'message' => $message,
                    'params' => $params
                ]
            );

            $url = $this->getUrl('sales/*/');
            $response = [
                'redirectUrl' => $url,
            ];

            return $resultJson->setData($response);
        }

        try {
            // The payment and the store come from the order, so a request cannot cancel the payment of another order.
            // Not through the repository: it keeps this copy, and MONEI's callback can cancel the order during the call
            // to MONEI. The cancel below would then see the old state and return the stock a second time.
            $order = $this->orderFactory->create();
            // @phpstan-ignore-next-line
            $order->load((int) $params['order_id']);
            $data = [
                'payment_id' => $order->getData(MoneiOrderInterface::ATTR_FIELD_MONEI_PAYMENT_ID),
                'cancellation_reason' => $params['cancellation_reason'],
                'store_id' => (int) $order->getStoreId(),
            ];
            $response = $this->cancelPaymentService->execute($data);

            // Log the response from the cancel payment service
            $this->logger->debug(
                '[AdminCancel] Processing payment cancellation',
                [
                    'order_id' => $params['order_id'],
                    'payment_id' => $data['payment_id'],
                    'response' => $response
                ]
            );

            if (isset($response['error']) && true === $response['error']) {
                $errorMessage = isset($response['errorMessage'])
                    ? __('MONEI payment cancellation failed: %1', $response['errorMessage'])
                    : __('MONEI payment cancellation failed. Please check the logs for more details.');
                $this->messageManager->addErrorMessage($errorMessage);
                $url = $this->getUrl('sales/order/view', ['order_id' => $params['order_id']]);

                return $resultJson->setData(['redirectUrl' => $url]);
            }

            try {
                if (!$this->orderManagement->cancel($params['order_id'])) {
                    throw new LocalizedException(__('The order cannot be canceled.'));
                }
                // Unsigned callbacks process only a forward move from this status, so it changes only with the
                // order: an order left open keeps the old status, and MONEI's CANCELED callback still cancels it.
                $order = $this->orderRepository->get((int) $params['order_id']);
                $order->getPayment()->setAdditionalInformation(
                    PaymentInfoInterface::PAYMENT_STATUS,
                    (string) $response->getStatus()
                );
                $this->orderRepository->save($order);
                $this->messageManager->addSuccessMessage(__('The order has been successfully canceled.'));
            } catch (LocalizedException $e) {
                $this->messageManager->addErrorMessage($e->getMessage());
                $this->logger->critical('[AdminCancel] Order cancellation failed', ['error' => $e->getMessage()]);
            } catch (\Exception $e) {
                $this->messageManager->addErrorMessage(__('Order cancellation failed: %1', $e->getMessage()));
                $this->logger->critical('[AdminCancel] Order cancellation failed', ['error' => $e->getMessage()]);
            }
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            $this->logger->critical('[AdminCancel] ' . $e->getMessage());
        } catch (\Exception $e) {
            $this->messageManager->addErrorMessage(__('An unexpected error occurred during payment cancellation. Please check the logs for more details.'));
            $this->logger->critical('[AdminCancel] Unexpected error', ['error' => $e->getMessage()]);
        }

        $url = $this->getUrl('sales/order/view', ['order_id' => $params['order_id']]);
        $response = [
            'redirectUrl' => $url,
        ];

        return $resultJson->setData($response);
    }
}
