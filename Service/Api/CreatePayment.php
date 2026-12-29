<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Api;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Url;
use Magento\Payment\Model\InfoInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monei\ApiException;
use Monei\Model\Address;
use Monei\Model\CreatePaymentRequest;
use Monei\Model\Payment;
use Monei\Model\PaymentBillingDetails;
use Monei\Model\PaymentCustomer;
use Monei\Model\PaymentPaymentMethodBizumInput;
use Monei\Model\PaymentPaymentMethodInput;
use Monei\Model\PaymentShippingDetails;
use Monei\Model\PaymentTransactionType;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Api\Data\PaymentInfoInterface;
use Monei\MoneiPayment\Api\Service\CreatePaymentInterface;
use Monei\MoneiPayment\Api\Service\Customer\CustomerServiceInterface;
use Monei\MoneiPayment\Model\Config\Source\TypeOfPayment;
use Monei\MoneiPayment\Model\Payment\Monei;
use Monei\MoneiPayment\Service\Logger;
use Monei\MoneiClient;

/**
 * Monei create payment service class using the official MONEI PHP SDK.
 *
 * This class handles payment creation requests by building properly formatted
 * payment requests according to the MONEI SDK specifications and processing
 * responses from the API.
 */
class CreatePayment extends AbstractApiService implements CreatePaymentInterface
{
    /**
     * The payment metadata key of the Magento store view that created the payment. The callback verifier refuses
     * a fetched payment of another store view: increment IDs repeat across stores.
     */
    public const STORE_METADATA = 'magento_store_id';

    /**
     * Required parameters for payment creation
     *
     * @var array
     */
    private array $requiredArguments = [
        'amount',
        'currency',
        'order_id',
        'shipping_details',
    ];

    /**
     * Module configuration provider
     *
     * @var MoneiPaymentModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moduleConfig;

    /**
     * URL Builder
     *
     * @var Url
     */
    private Url $urlBuilder;

    /**
     * Links Magento customers to MONEI customers
     *
     * @var CustomerServiceInterface
     */
    private CustomerServiceInterface $customerService;

    /**
     * Resolves the current store
     *
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @param Logger $logger Logger for tracking operations
     * @param ApiExceptionHandler $exceptionHandler Exception handler for MONEI API errors
     * @param MoneiApiClient $apiClient API client factory for MONEI SDK
     * @param MoneiPaymentModuleConfigInterface $moduleConfig Module configuration provider
     * @param Url $urlBuilder URL builder for creating frontend URLs
     * @param CustomerServiceInterface $customerService Links Magento customers to MONEI customers
     * @param StoreManagerInterface $storeManager Store manager to access current store
     */
    public function __construct(
        Logger $logger,
        ApiExceptionHandler $exceptionHandler,
        MoneiApiClient $apiClient,
        MoneiPaymentModuleConfigInterface $moduleConfig,
        Url $urlBuilder,
        CustomerServiceInterface $customerService,
        StoreManagerInterface $storeManager
    ) {
        parent::__construct($logger, $exceptionHandler, $apiClient);
        $this->moduleConfig = $moduleConfig;
        $this->urlBuilder = $urlBuilder;
        $this->customerService = $customerService;
        $this->storeManager = $storeManager;
    }

    /**
     * Execute a payment creation request to the Monei API.
     *
     * Creates a new payment using the official MONEI SDK.
     * The payment can be configured for authorization or capture based on the module configuration.
     *
     * @param array $data Payment data including amount, currency, order_id, customer and address details
     *
     * @return Payment Response from the API with payment creation results as Payment object
     * @throws OrderHeld If another payment of this order is paid, authorized or in progress
     * @throws OutcomeUnknown If MONEI gave no clear answer: the payment can exist
     * @throws LocalizedException If payment creation fails
     */
    public function execute(array $data): Payment
    {
        // Convert any camelCase keys to snake_case to ensure consistency
        $data = $this->convertKeysToSnakeCase($data);

        // Validate the request data
        $this->validateParams($data, $this->requiredArguments);

        // Build the payment request from the data
        $paymentRequest = $this->buildPaymentRequest($data);

        // Execute the SDK call with the standardized pattern
        return $this->executeMoneiSdkCall(
            'createPayment',
            function (MoneiClient $moneiSdk) use ($paymentRequest, $data) {
                try {
                    return $moneiSdk->payments->create($paymentRequest);
                } catch (ApiException $e) {
                    $staleCustomerId = $paymentRequest->getCustomerId();
                    $body = json_decode((string) $e->getResponseBody(), true);
                    // The status alone is not enough: other missing resources also give 404.
                    if ($staleCustomerId === null
                        || !isset($data['platform_customer_id'])
                        || $e->getCode() !== 404
                        || ($body['message'] ?? null) !== 'Customer not found'
                    ) {
                        throw $e;
                    }
                    $platformCustomerId = (int) $data['platform_customer_id'];
                    $storeId = (int) $this->storeManager->getStore()->getId();
                    $this->logger->error('[MONEI Customers] Stale customer, retrying payment without it', [
                        'monei_customer_id' => $staleCustomerId,
                        'customer_id' => $platformCustomerId,
                        'store_id' => $storeId,
                    ]);
                    $this->customerService->forgetCustomerId($platformCustomerId, $storeId, $staleCustomerId);
                    // setCustomerId(null) throws; offsetUnset makes the serializer warn.
                    $paymentRequest->offsetSet('customer_id', null);

                    return $moneiSdk->payments->create($paymentRequest);
                }
            },
            $data
        );
    }

    /**
     * Create the payment of an agent order: always SALE, no auto recovery, one payment method
     *
     * Keys are the snake_case keys that `execute()` reads, plus `payment_method.bizum.phone_number` for a Bizum push.
     * MONEI matches the agent checkout on the metadata keys, so they are sent as given, not snake-cased.
     * The caller maps each create error by its HTTP status and body, so an `ApiException` and a transport error
     * reach it unchanged, and a stale customer is not retried.
     *
     * @param array $data
     * @return Payment
     * @throws ApiException
     * @throws LocalizedException When a required parameter is missing; nothing was sent
     */
    public function submitAgentPayment(array $data): Payment
    {
        $this->validateParams($data, $this->requiredArguments);
        $paymentRequest = $this->buildPaymentRequest($data);
        $paymentRequest->setTransactionType(PaymentTransactionType::SALE);
        $paymentRequest->setAutoRecover(false);
        $bizumPhone = $data['payment_method']['bizum']['phone_number'] ?? null;
        if ($bizumPhone !== null) {
            $paymentRequest->setPaymentMethod(new PaymentPaymentMethodInput([
                'bizum' => new PaymentPaymentMethodBizumInput(['phone_number' => $bizumPhone]),
            ]));
        }

        $this->logger->logApiRequest('createAgentPayment', $data);
        $payment = $this->apiClient->getMoneiSdk()->payments->create($paymentRequest);
        $this->logger->logApiResponse('createAgentPayment', $this->apiClient->convertResponseToArray($payment));

        return $payment;
    }

    /**
     * Store the mode of a created payment in the additional information of the quote or order payment it pays
     *
     * @param Payment $payment The created payment
     * @param InfoInterface $paymentInfo
     * @return void
     */
    public static function storePaymentMode(Payment $payment, InfoInterface $paymentInfo): void
    {
        $livemode = $payment->getLivemode();
        if (is_bool($livemode)) {
            $paymentInfo->setAdditionalInformation(PaymentInfoInterface::PAYMENT_MODE, $livemode ? 'live' : 'test');
            return;
        }
        // A mode left from an earlier payment of this quote would let that payment's callbacks settle the order.
        $paymentInfo->unsAdditionalInformation(PaymentInfoInterface::PAYMENT_MODE);
    }

    /**
     * Build payment request object from provided data
     *
     * @param array $data Payment data
     * @return CreatePaymentRequest The constructed payment request
     */
    private function buildPaymentRequest(array $data): CreatePaymentRequest
    {
        // Create base payment request with required fields
        $paymentRequest = new CreatePaymentRequest([
            'amount' => $data['amount'],  // Already converted to cents
            'currency' => $data['currency'],
            'order_id' => $data['order_id'],
            'complete_url' => $this->urlBuilder->getUrl('monei/payment/complete'),
            'callback_url' => $this->urlBuilder->getUrl('monei/payment/callback'),
            'cancel_url' => $this->urlBuilder->getUrl('monei/payment/cancel')
        ]);

        // Set allowed payment methods if available
        if (isset($data['allowed_payment_methods']) && is_array($data['allowed_payment_methods'])) {
            $paymentRequest->setAllowedPaymentMethods($data['allowed_payment_methods']);
        }

        // Set transaction type if necessary using the SDK enum
        if (TypeOfPayment::TYPE_PRE_AUTHORIZED === $this->moduleConfig->getTypeOfPayment()) {
            $allowedPaymentMethods = $paymentRequest->getAllowedPaymentMethods();

            // Define the payment methods that don't support AUTH
            $mbwayCode = Monei::REDIRECT_PAYMENT_MAP[Monei::MBWAY_REDIRECT_CODE][0];
            $multibancoCode = Monei::REDIRECT_PAYMENT_MAP[Monei::MULTIBANCO_REDIRECT_CODE][0];

            // Only set AUTH if the allowed payment methods don't include MBway or Multibanco
            $hasMbwayOrMultibanco = $allowedPaymentMethods &&
                is_array($allowedPaymentMethods) &&
                (in_array($mbwayCode, $allowedPaymentMethods) ||
                    in_array($multibancoCode, $allowedPaymentMethods));

            if (!$hasMbwayOrMultibanco) {
                $paymentRequest->setTransactionType(PaymentTransactionType::AUTH);
            }
        }

        if (isset($data['session_id'])) {
            $paymentRequest->setSessionId($data['session_id']);
        }

        // Set payment token if available
        if (isset($data['payment_token'])) {
            $paymentRequest->setPaymentToken($data['payment_token']);
        }

        // Set customer information if available
        if (isset($data['customer'])) {
            $customer = new PaymentCustomer($data['customer']);
            $paymentRequest->setCustomer($customer);
        }

        // Set MONEI customer ID if available
        if (!empty($data['customer_id']) && is_string($data['customer_id'])) {
            $paymentRequest->setCustomerId($data['customer_id']);
        }

        // Set billing details if available
        if (isset($data['billing_details']) && isset($data['billing_details']['address'])) {
            $billingAddress = new Address($data['billing_details']['address']);
            $billingDetails = new PaymentBillingDetails();
            $billingDetails->setAddress($billingAddress);
            $paymentRequest->setBillingDetails($billingDetails);
        }

        // Set shipping details if available
        if (isset($data['shipping_details']) && isset($data['shipping_details']['address'])) {
            $shippingAddress = new Address($data['shipping_details']['address']);
            $shippingDetails = new PaymentShippingDetails();
            $shippingDetails->setAddress($shippingAddress);
            $paymentRequest->setShippingDetails($shippingDetails);
        }

        // Set description if available
        if (isset($data['description'])) {
            $paymentRequest->setDescription($data['description']);
        }

        $metadata = isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : [];
        $metadata[self::STORE_METADATA] = (string) $this->storeManager->getStore()->getId();
        $paymentRequest->setMetadata($metadata);

        return $paymentRequest;
    }
}
