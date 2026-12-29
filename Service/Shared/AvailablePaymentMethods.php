<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Shared;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Monei\Model\PaymentMethods;
use Monei\MoneiPayment\Api\Config\MoneiPaymentModuleConfigInterface;
use Monei\MoneiPayment\Service\Api\MoneiApiClient;
use Monei\MoneiPayment\Service\Logger;
use Throwable;

/**
 * The payment methods that are on in MONEI, by API key: the call, the stored entry and the time of the next call.
 *
 * The checkout reads a stored list for 5 min. While MONEI fails, it reads the last good list for up to 1 h. No error of
 * MONEI or of the cache leaves this class. The log gets only the class and the code of an exception: its text can
 * contain request data.
 */
class AvailablePaymentMethods
{
    /** MONEI sent a list with methods */
    public const RESULT_METHODS = 'methods';
    /** No method is on in MONEI */
    public const RESULT_NONE = 'none';
    /** MONEI rejected the API key */
    public const RESULT_REJECTED = 'rejected';
    /** Anything else: no connection, an error of MONEI, or a body that is not a list */
    public const RESULT_NO_ANSWER = 'no_answer';

    private const RESULTS = [
        self::RESULT_METHODS,
        self::RESULT_NONE,
        self::RESULT_REJECTED,
        self::RESULT_NO_ANSWER,
    ];

    private const CACHE_PREFIX = 'monei_payment_methods_';
    /** Seconds: longer than any wait, so a rejected key stays known through a night without buyers */
    private const CACHE_LIFETIME = 86400;
    /** Seconds after the start of its call that a list can be used */
    private const USABLE = 3600;

    /** Seconds until the next call */
    private const WAIT_FRESH = 300;
    /** MONEI can repeat an old list for a short time after a change */
    private const WAIT_REFRESHED = 60;
    private const WAIT_REJECTED = 300;
    private const WAIT_REJECTED_WITHOUT_LIST = 3600;
    private const WAIT_NO_ANSWER = 30;
    /** The other requests use the stored list while one request calls */
    private const WAIT_CLAIMED = 30;

    private const NO_ENTRY = [
        'methods' => [],
        'countries' => [],
        'brands' => [],
        'goodAt' => 0,
        'result' => self::RESULT_NO_ANSWER,
        'startedAt' => 0,
        'nextAt' => 0,
    ];

    /**
     * @var MoneiApiClient
     */
    private MoneiApiClient $apiClient;

    /**
     * @var MoneiPaymentModuleConfigInterface
     */
    private MoneiPaymentModuleConfigInterface $moduleConfig;

    /**
     * @var CacheInterface
     */
    private CacheInterface $cache;

    /**
     * @var DateTime
     */
    private DateTime $dateTime;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * The entries that this request read or wrote, by cache ID
     *
     * @var array<string, array>
     */
    private array $copies = [];

    /**
     * @param MoneiApiClient $apiClient
     * @param MoneiPaymentModuleConfigInterface $moduleConfig
     * @param CacheInterface $cache
     * @param DateTime $dateTime
     * @param Logger $logger
     */
    public function __construct(
        MoneiApiClient $apiClient,
        MoneiPaymentModuleConfigInterface $moduleConfig,
        CacheInterface $cache,
        DateTime $dateTime,
        Logger $logger
    ) {
        $this->apiClient = $apiClient;
        $this->moduleConfig = $moduleConfig;
        $this->cache = $cache;
        $this->dateTime = $dateTime;
        $this->logger = $logger;
    }

    /**
     * Get the methods that are on in MONEI for the API key of a store
     *
     * @param int|null $storeId Default: the current store
     * @param string|null $countryId Only the methods that MONEI allows in this country. Empty: no country check
     * @return string[] MONEI method names. Empty without a key, and when no list is usable
     */
    public function execute(?int $storeId = null, ?string $countryId = null): array
    {
        $entry = $this->usableEntry($storeId);
        if (!$countryId) {
            return $entry['methods'];
        }

        return array_values(array_filter(
            $entry['methods'],
            fn (string $method): bool => !isset($entry['countries'][$method])
                || in_array($countryId, $entry['countries'][$method], true)
        ));
    }

    /**
     * Get the card brands of the MONEI account of a store
     *
     * @param int|null $storeId Default: the current store
     * @return string[] Empty when the brands are not known
     */
    public function getCardBrands(?int $storeId = null): array
    {
        return $this->usableEntry($storeId)['brands'];
    }

    /**
     * Call MONEI now, for an admin action. A failure changes nothing in the entry
     *
     * @param string $apiKey
     * @return array{result: string, methods: string[]} The answer of this call: a RESULT_* constant and the methods
     */
    public function refresh(#[\SensitiveParameter] string $apiKey): array
    {
        $startedAt = $this->now();
        $answer = $this->call($apiKey);
        if (self::isFreshAnswer($answer['result'])) {
            $this->store(self::cacheId($apiKey), $answer, $startedAt, self::WAIT_REFRESHED);
        }

        return ['result' => $answer['result'], 'methods' => $answer['methods']];
    }

    /**
     * Let the next checkout call MONEI, after a refresh that failed. The stored list stays
     *
     * @param string $apiKey
     * @return void
     */
    public function markDue(#[\SensitiveParameter] string $apiKey): void
    {
        $id = self::cacheId($apiKey);
        unset($this->copies[$id]);
        $entry = $this->load($id);
        if ($entry !== null) {
            $this->save($id, ['nextAt' => $this->now()] + $entry);
        }
    }

    /**
     * Check whether MONEI rejected an API key in the last stored call. Does not call MONEI
     *
     * @param string $apiKey
     * @return bool
     */
    public function isKeyRejected(#[\SensitiveParameter] string $apiKey): bool
    {
        $entry = $this->load(self::cacheId($apiKey));

        return $entry !== null && $entry['result'] === self::RESULT_REJECTED;
    }

    /**
     * Check whether a result tells which methods are on: the other results are failures
     *
     * @param string $result
     * @return bool
     */
    public static function isFreshAnswer(string $result): bool
    {
        return in_array($result, [self::RESULT_METHODS, self::RESULT_NONE], true);
    }

    /**
     * Get the text for a merchant whose refresh failed
     *
     * @param string $result RESULT_REJECTED or RESULT_NO_ANSWER
     * @param string $apiKey The key of the refresh
     * @return string
     */
    public function failureMessage(string $result, #[\SensitiveParameter] string $apiKey): string
    {
        if ($result === self::RESULT_REJECTED) {
            return (string) __('MONEI rejected the API key. Check the key and the mode.');
        }
        try {
            $this->apiClient->validateApiKeyFormat($apiKey);
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }

        return (string) __('MONEI did not answer. Try again later.');
    }

    /**
     * Get the entry for the key of a store, or an empty one when its list is not usable now
     *
     * @param int|null $storeId
     * @return array
     */
    private function usableEntry(?int $storeId): array
    {
        $apiKey = $this->moduleConfig->getApiKey($storeId);
        $entry = $apiKey === '' ? self::NO_ENTRY : $this->read($apiKey);

        return $this->isUsable($entry) ? $entry : self::NO_ENTRY;
    }

    /**
     * Get the entry of a key, after a call to MONEI when the call is due
     *
     * @param string $apiKey
     * @return array
     */
    private function read(#[\SensitiveParameter] string $apiKey): array
    {
        $id = self::cacheId($apiKey);
        $now = $this->now();
        $copy = $this->copies[$id] ?? null;
        if ($copy !== null && $now < $copy['nextAt']) {
            return $copy;
        }
        $entry = $this->load($id);
        if ($entry !== null && $now < $entry['nextAt']) {
            return $this->copies[$id] = $entry;
        }
        if ($entry !== null && $this->isUsable($entry)) {
            $this->save($id, ['nextAt' => $now + self::WAIT_CLAIMED] + $entry);
        }

        return $this->store($id, $this->call($apiKey), $now, self::WAIT_FRESH);
    }

    /**
     * Store the answer of a call, unless a call that started later stored one that counts more
     *
     * The entry is loaded again here: another request can have changed it during the call. A stored failure never
     * stops a fresh answer.
     *
     * @param string $id
     * @param array $answer The result of call()
     * @param int $startedAt The start time of the call
     * @param int $freshWait Seconds until the next call after a fresh answer
     * @return array The entry that is stored now
     */
    private function store(string $id, array $answer, int $startedAt, int $freshWait): array
    {
        $entry = $this->load($id) ?? self::NO_ENTRY;
        $isFresh = self::isFreshAnswer($answer['result']);
        if ($entry[$isFresh ? 'goodAt' : 'startedAt'] > $startedAt) {
            return $this->copies[$id] = $entry;
        }
        if ($isFresh) {
            $entry = ['goodAt' => $startedAt] + $answer + $entry;
            $wait = $freshWait;
        } elseif ($answer['result'] === self::RESULT_REJECTED) {
            $wait = $this->isUsable($entry) ? self::WAIT_REJECTED : self::WAIT_REJECTED_WITHOUT_LIST;
        } else {
            $wait = self::WAIT_NO_ANSWER;
        }
        $entry = [
            'result' => $answer['result'],
            'startedAt' => $startedAt,
            'nextAt' => $this->now() + $wait,
        ] + $entry;
        $this->save($id, $entry);

        return $entry;
    }

    /**
     * Ask MONEI for the methods of a key
     *
     * @param string $apiKey
     * @return array{result: string, methods: string[], countries: array<string, string[]>, brands: string[]}
     */
    private function call(#[\SensitiveParameter] string $apiKey): array
    {
        try {
            $response = $this->apiClient->requestAllowedPaymentMethods($apiKey);
            $answer = self::parse($response->getStatusCode(), (string) $response->getBody());
        } catch (Throwable $e) {
            $this->logException('The call to MONEI failed', $e);

            return self::answer(self::RESULT_NO_ANSWER);
        }
        if (!self::isFreshAnswer($answer['result'])) {
            $this->logger->error(
                '[PaymentMethods] MONEI sent no list: ' . $answer['result'] . ', HTTP ' . $response->getStatusCode()
            );
        }

        return $answer;
    }

    /**
     * Classify an HTTP answer of MONEI
     *
     * Reads the JSON and not the SDK model, which refuses the whole list for one method that the SDK does not know.
     *
     * @param int $status
     * @param string $body
     * @return array{result: string, methods: string[], countries: array<string, string[]>, brands: string[]}
     */
    private static function parse(int $status, string $body): array
    {
        if ($status === 400) {
            return self::answer(self::RESULT_NONE);
        }
        if (in_array($status, [401, 403], true)) {
            return self::answer(self::RESULT_REJECTED);
        }
        $data = $status === 200 ? json_decode($body) : null;
        $methods = $data->paymentMethods ?? null;
        if (!self::isNameList($methods)) {
            return self::answer(self::RESULT_NO_ANSWER);
        }
        // Card terminals are not for a shop. Other methods stay: the hosted page can offer them.
        $methods = array_values(array_diff($methods, [PaymentMethods::PAYMENT_METHODS_CARD_PRESENT]));
        if ($methods === []) {
            return self::answer(self::RESULT_NONE);
        }
        $countries = [];
        foreach ($methods as $method) {
            $allowed = $data->metadata->{$method}->countries ?? null;
            if (self::isNameList($allowed)) {
                $countries[$method] = $allowed;
            }
        }
        $brands = $data->metadata->card->brands ?? null;

        return self::answer(self::RESULT_METHODS, $methods, $countries, self::isNameList($brands) ? $brands : []);
    }

    /**
     * Build the answer of a call
     *
     * @param string $result
     * @param string[] $methods
     * @param array<string, string[]> $countries
     * @param string[] $brands
     * @return array{result: string, methods: string[], countries: array<string, string[]>, brands: string[]}
     */
    private static function answer(string $result, array $methods = [], array $countries = [], array $brands = []): array
    {
        return ['result' => $result, 'methods' => $methods, 'countries' => $countries, 'brands' => $brands];
    }

    /**
     * Check whether the list of an entry has methods and is younger than 1 h
     *
     * @param array $entry
     * @return bool
     */
    private function isUsable(array $entry): bool
    {
        return $entry['methods'] !== [] && $this->now() < $entry['goodAt'] + self::USABLE;
    }

    /**
     * Load an entry
     *
     * @param string $id
     * @return array|null Null without an entry, and when the stored text is not a complete one
     */
    private function load(string $id): ?array
    {
        try {
            $entry = json_decode((string) $this->cache->load($id), true);
        } catch (Throwable $e) {
            $this->logException('The stored list could not be read', $e);

            return null;
        }

        return self::isEntry($entry) ? $entry : null;
    }

    /**
     * Store an entry and keep a copy for this request
     *
     * @param string $id
     * @param array $entry
     * @return void
     */
    private function save(string $id, array $entry): void
    {
        $this->copies[$id] = $entry;
        try {
            $this->cache->save((string) json_encode($entry), $id, [], self::CACHE_LIFETIME);
        } catch (Throwable $e) {
            $this->logException('The list could not be stored', $e);
        }
    }

    /**
     * Check whether decoded JSON has every field of an entry
     *
     * @param mixed $value
     * @return bool
     */
    private static function isEntry($value): bool
    {
        return is_array($value)
            && self::isNameList($value['methods'] ?? null)
            && is_array($value['countries'] ?? null)
            && $value['countries'] === array_filter($value['countries'], [self::class, 'isNameList'])
            && self::isNameList($value['brands'] ?? null)
            && is_int($value['goodAt'] ?? null)
            && in_array($value['result'] ?? null, self::RESULTS, true)
            && is_int($value['startedAt'] ?? null)
            && is_int($value['nextAt'] ?? null);
    }

    /**
     * Check whether a decoded JSON value is an array of strings
     *
     * @param mixed $value
     * @return bool
     */
    private static function isNameList($value): bool
    {
        return is_array($value) && $value === array_filter($value, 'is_string');
    }

    /**
     * Get the cache ID of a key: a hash, so the key is never stored
     *
     * @param string $apiKey
     * @return string
     */
    private static function cacheId(#[\SensitiveParameter] string $apiKey): string
    {
        return self::CACHE_PREFIX . hash('sha256', $apiKey);
    }

    /**
     * Log the class and the code of an exception, never its text
     *
     * @param string $message
     * @param Throwable $e
     * @return void
     */
    private function logException(string $message, Throwable $e): void
    {
        $this->logger->error('[PaymentMethods] ' . $message . ': ' . get_class($e) . ' (' . $e->getCode() . ')');
    }

    /**
     * Get the current Unix time
     *
     * @return int
     */
    private function now(): int
    {
        return (int) $this->dateTime->gmtTimestamp();
    }
}
