<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Api;

use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Model\Config\Source\ModuleVersion;
use Monei\MoneiPayment\Service\Logger;
use Monei\Api\ApplePayDomainApi;
use Monei\ApiException;
use Monei\Configuration;
use Monei\Internal\GuzzleHttp\Client;
use Monei\Internal\GuzzleHttp\HandlerStack;
use Monei\Internal\Psr\Http\Message\ResponseInterface;
use Monei\MoneiClient;

/**
 * Client factory for MONEI Payment Gateway SDK
 *
 * This class provides initialization and configuration for the MONEI PHP SDK,
 * handling store-specific configuration and caching SDK instances.
 */
class MoneiApiClient
{
    /** Seconds for a whole call that a page waits for */
    private const PAGE_TIMEOUT = 5;
    /** Seconds to open its connection */
    private const PAGE_CONNECT_TIMEOUT = 3;

    /**
     * Store manager to access current store
     *
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * Module configuration provider
     *
     * @var MoneiPaymentModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moduleConfig;

    /**
     * Logger for API operations
     *
     * @var Logger
     */
    private Logger $logger;

    /**
     * Module version provider
     *
     * @var ModuleVersion
     */
    private ModuleVersion $moduleVersion;

    /**
     * Product metadata interface to get Magento version
     *
     * @var ProductMetadataInterface
     */
    private ProductMetadataInterface $productMetadata;

    /**
     * Cache of SDK instances by store ID
     *
     * @var array<string, MoneiClient>
     */
    private array $instances = [];

    /**
     * Guzzle handler of the calls with the short limits, null for the default one
     *
     * @var callable|null
     */
    private $httpHandler;

    /**
     * @param StoreManagerInterface $storeManager Store manager to access current store
     * @param MoneiPaymentModuleConfigInterface $moduleConfig Module configuration provider
     * @param Logger $logger Logger for API operations
     * @param ModuleVersion $moduleVersion Module version provider
     * @param ProductMetadataInterface $productMetadata Product metadata to get Magento version
     * @param callable|null $httpHandler Guzzle handler of the calls with the short limits
     */
    public function __construct(
        StoreManagerInterface $storeManager,
        MoneiPaymentModuleConfigInterface $moduleConfig,
        Logger $logger,
        ModuleVersion $moduleVersion,
        ProductMetadataInterface $productMetadata,
        ?callable $httpHandler = null
    ) {
        $this->storeManager = $storeManager;
        $this->moduleConfig = $moduleConfig;
        $this->logger = $logger;
        $this->moduleVersion = $moduleVersion;
        $this->productMetadata = $productMetadata;
        $this->httpHandler = $httpHandler;
    }

    /**
     * Get or create instance of MONEI SDK
     *
     * @param int|null $storeId Store ID to use for configuration, defaults to current store
     * @return MoneiClient Initialized MONEI SDK client
     * @throws LocalizedException If the API key is not configured or its format is not valid
     * @throws NoSuchEntityException If the store doesn't exist
     */
    public function getMoneiSdk(?int $storeId = null): MoneiClient
    {
        $currentStoreId = $storeId ?: $this->storeManager->getStore()->getId();
        $cacheKey = (string) $currentStoreId;

        if (!isset($this->instances[$cacheKey])) {
            try {
                $apiKey = $this->getApiKey((int) $currentStoreId);

                $monei = $this->createSdkForApiKey($apiKey);

                // Store the SDK instance in cache
                $this->instances[$cacheKey] = $monei;
            } catch (LocalizedException $e) {
                $this->logger->logApiError('initSdk', $e->getMessage(), [
                    'store_id' => $currentStoreId
                ]);

                throw $e;
            } catch (ApiException $e) {
                $errorBody = $e->getResponseBody() ? json_decode($e->getResponseBody(), true) : null;
                $errorMessage = $errorBody['message'] ?? $e->getMessage();
                $statusCode = $e->getCode();

                $this->logger->logApiError('initSdk', 'API error during initialization', [
                    'store_id' => $currentStoreId,
                    'status_code' => $statusCode,
                    'error_message' => $errorMessage
                ]);

                throw new LocalizedException(
                    __('Authentication error: Please check your MONEI API credentials')
                );
            } catch (\Exception $e) {
                $this->logger->logApiError('initSdk', 'Unexpected error', [
                    'store_id' => $currentStoreId,
                    'exception' => get_class($e),
                    'message' => $e->getMessage()
                ]);

                throw new LocalizedException(
                    __('Failed to initialize MONEI payment gateway: %1', $e->getMessage())
                );
            }
        }

        return $this->instances[$cacheKey];
    }

    /**
     * Reset SDK instance for a specific store
     *
     * This can be useful if store configuration changes during the request.
     *
     * @param int|null $storeId Store ID to reset, defaults to all stores
     * @return void
     */
    public function resetSdkInstance(?int $storeId = null): void
    {
        if ($storeId !== null) {
            $key = (string) $storeId;
            $this->removeInstanceByKey($key);

            return;
        }

        // Reset all instances
        $this->instances = [];
    }

    /**
     * Reinitialize the SDK with a specific API key
     *
     * This method is useful when the API key has just been updated in the configuration
     * and we need to ensure the SDK uses the new key immediately.
     *
     * @param string $apiKey The API key to use for reinitialization
     * @param int|null $storeId Store ID to reinitialize, defaults to current store
     * @return MoneiClient The reinitialized SDK client
     * @throws LocalizedException If initialization fails
     * @throws NoSuchEntityException If the store doesn't exist
     */
    public function reinitialize(#[\SensitiveParameter] string $apiKey, ?int $storeId = null): MoneiClient
    {
        if (empty($apiKey)) {
            throw new LocalizedException(
                __('Cannot reinitialize MONEI SDK with an empty API key')
            );
        }

        try {
            $currentStoreId = $storeId ?: $this->storeManager->getStore()->getId();
            $cacheKey = (string) $currentStoreId;

            // Reset any existing instance
            $this->removeInstanceByKey($cacheKey);

            $monei = $this->createSdkForApiKey($apiKey);

            // Store the SDK instance in cache
            $this->instances[$cacheKey] = $monei;

            $this->logger->debug('[ApiClient] SDK reinitialized with provided API key', [
                'store_id' => $currentStoreId
            ]);

            return $monei;
        } catch (ApiException $e) {
            $errorBody = $e->getResponseBody() ? json_decode($e->getResponseBody(), true) : null;
            $errorMessage = $errorBody['message'] ?? $e->getMessage();
            $statusCode = $e->getCode();

            $this->logger->logApiError('reinitSdk', 'API error during reinitialization', [
                'status_code' => $statusCode,
                'error_message' => $errorMessage
            ]);

            throw new LocalizedException(
                __('Authentication error during reinitialization: Please check your MONEI API credentials')
            );
        } catch (\Exception $e) {
            $this->logger->logApiError('reinitSdk', 'Unexpected error during reinitialization', [
                'exception' => get_class($e),
                'message' => $e->getMessage()
            ]);

            throw new LocalizedException(
                __('Failed to reinitialize MONEI payment gateway: %1', $e->getMessage())
            );
        }
    }

    /**
     * Create an uncached SDK client for an API key
     *
     * Uses its own Configuration: the SDK default one is shared, so a client built
     * on it would change the key of every other client.
     *
     * @param string $apiKey API key for the new client
     * @return MoneiClient SDK client for the given API key
     * @throws LocalizedException If the format of the key is not valid
     */
    public function createSdkForApiKey(#[\SensitiveParameter] string $apiKey): MoneiClient
    {
        $this->validateApiKeyFormat($apiKey);
        $config = new Configuration();
        $config->setHost($this->apiBaseUrl());
        $monei = new MoneiClient($apiKey, $config);
        $monei->setUserAgent($this->getUserAgent());
        // A settings save waits for this call, so it gets the short limits. http_errors must stay on here: with it
        // off, the SDK returns a refused domain as a normal result.
        $monei->applePayDomain = new ApplePayDomainApi($this->createLimitedHttpClient(), $config);

        return $monei;
    }

    /**
     * Check the format of an API key. Does not call MONEI
     *
     * @param string $apiKey
     * @return void
     * @throws LocalizedException If the format is not valid, with a text for the merchant
     */
    public function validateApiKeyFormat(#[\SensitiveParameter] string $apiKey): void
    {
        if (preg_match('/[^\t\x20-\x7E\x80-\xFF]/', $apiKey)) {
            // PHP 8.1 ignores SensitiveParameter.
            $apiKey = '';
            throw new LocalizedException(
                __('The MONEI API key has a character that is not allowed, for example a line break. Please enter the key again in the module configuration.')
            );
        }
    }

    /**
     * Ask MONEI for the payment methods that are on for an API key
     *
     * The SDK builds the request but does not read the answer: its model refuses a list with a method that it does
     * not know. Do not log the text of an exception from this call: it can contain request data.
     *
     * @param string $apiKey
     * @return ResponseInterface The answer of any status
     * @throws \Throwable When the format of the key is not valid or no answer comes
     */
    public function requestAllowedPaymentMethods(#[\SensitiveParameter] string $apiKey): ResponseInterface
    {
        $request = $this->createSdkForApiKey($apiKey)->paymentMethods->getAllowedRequest();

        return $this->createLimitedHttpClient()->send($request, ['http_errors' => false]);
    }

    /**
     * Create an HTTP client for the calls that a page waits for. The SDK accepts only the Guzzle that it bundles
     *
     * No redirects: each one gets the full time again.
     *
     * @return Client
     */
    private function createLimitedHttpClient(): Client
    {
        return new Client([
            'handler' => HandlerStack::create($this->httpHandler),
            'timeout' => self::PAGE_TIMEOUT,
            'connect_timeout' => self::PAGE_CONNECT_TIMEOUT,
            'allow_redirects' => false,
        ]);
    }

    /**
     * Create a MONEI SDK client with a store's API key of a mode, not of the store's current mode
     *
     * Not cached: getMoneiSdk() keys its clients by store, for the current mode.
     *
     * @param int $storeId
     * @param string $mode live or test
     * @return MoneiClient
     * @throws LocalizedException If the API key of the mode is not configured or its format is not valid
     */
    public function getMoneiSdkForMode(int $storeId, string $mode): MoneiClient
    {
        $apiKey = $mode === 'test'
            ? $this->moduleConfig->getTestApiKey($storeId)
            : $this->moduleConfig->getProductionApiKey($storeId);
        if ($apiKey === '') {
            throw new LocalizedException(
                __('MONEI API key is not configured. Please set it in the module configuration.')
            );
        }

        return $this->createSdkForApiKey($apiKey);
    }

    /**
     * Get the MONEI API base URL
     *
     * MONEI_API_ENVIRONMENT=dev (a PHP constant, else an environment variable) points it at the dev API.
     *
     * @return string
     */
    public function apiBaseUrl(): string
    {
        $environment = defined('MONEI_API_ENVIRONMENT')
            ? constant('MONEI_API_ENVIRONMENT')
            : getenv('MONEI_API_ENVIRONMENT');

        return $environment === 'dev' ? 'https://api.monei-dev.com/v1' : (new Configuration())->getHost();
    }

    /**
     * Remove a SDK instance by its key
     *
     * @param string $key The key for the instance to remove
     * @return void
     */
    private function removeInstanceByKey(string $key): void
    {
        if (array_key_exists($key, $this->instances)) {
            unset($this->instances[$key]);
        }
    }

    /**
     * Convert response object to array
     *
     * Handles different types of API responses and converts them to arrays
     * for consistent handling.
     *
     * @param mixed $response API response to convert
     * @return array Response data as array
     */
    public function convertResponseToArray($response): array
    {
        // Already an array
        if (is_array($response)) {
            return $response;
        }

        // Null response
        if ($response === null) {
            return [];
        }

        if (is_object($response)) {
            if (method_exists($response, 'toArray')) {
                return $response->toArray();
            }

            if (method_exists($response, '__toArray')) {
                return $response->__toArray();
            }

            try {
                // Try to convert using JSON serialization
                return json_decode(json_encode($response), true) ?: [];
            } catch (\Throwable $e) {
                $this->logger->logApiError('response_conversion', 'Failed to convert response to array', [
                    'response_type' => get_class($response),
                    'error' => $e->getMessage()
                ]);

                return ['error' => 'Failed to convert response: ' . $e->getMessage()];
            }
        }

        return ['data' => $response];
    }

    /**
     * Get API key based on store's sandbox mode setting
     *
     * @param int $storeId Store ID to get API key for
     * @return string API key for the specified store
     * @throws LocalizedException If the API key is not configured
     */
    private function getApiKey(int $storeId): string
    {
        $isTestMode = $this->moduleConfig->getMode($storeId) === 1;  // 1 = Test, 0 = Production

        $apiKey = $isTestMode
            ? $this->moduleConfig->getTestApiKey($storeId)
            : $this->moduleConfig->getProductionApiKey($storeId);

        // Log configuration details in debug mode only
        $this->logger->debug('[ApiClient] API configuration loaded', [
            'store_id' => $storeId,
            'mode' => $isTestMode ? 'Test' : 'Production',
            'api_key_configured' => !empty($apiKey)
        ]);

        if (empty($apiKey)) {
            throw new LocalizedException(
                __('MONEI API key is not configured. Please set it in the module configuration.')
            );
        }

        return $apiKey;
    }

    /**
     * Get the current mode (test or production) for a store
     *
     * @param int|null $storeId Store ID to get mode for, defaults to current store
     * @return bool True if in test mode, false if in production mode
     * @throws NoSuchEntityException If the store doesn't exist
     */
    public function getCurrentMode(?int $storeId = null): bool
    {
        $currentStoreId = $storeId !== null ? $storeId : (int) $this->storeManager->getStore()->getId();
        return $this->moduleConfig->getMode($currentStoreId) === 1;  // 1 = Test, 0 = Production
    }

    /**
     * Generate user agent string for API requests
     *
     * @return string User agent string with module, Magento, and PHP versions
     */
    public function getUserAgent(): string
    {
        $magentoVersion = $this->productMetadata->getVersion();
        $phpVersion = phpversion();
        $moduleVersion = $this->moduleVersion->getModuleVersion();

        return sprintf(
            'MONEI/Magento2/%s (Magento v%s; PHP v%s)',
            $moduleVersion,
            $magentoVersion,
            $phpVersion
        );
    }
}
