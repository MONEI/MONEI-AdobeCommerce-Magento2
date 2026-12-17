<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use RuntimeException;

/**
 * Answers the signed `agent.quote` and `agent.order` routes with an HTTP status and a JSON body.
 *
 * It checks, in this order, the method (405), the size and the signature (401), the fields (400), and for a quote
 * the mode and agent sales (404). An order goes to the handler also when agent sales are off or the mode differs,
 * so a replay of a paid attempt still answers. A temporary failure is 503, a negative quote amount 422.
 */
class AgentRoutes
{
    public const QUOTE = 'agent.quote';
    public const ORDER = 'agent.order';

    /** `ucs_` and at most 124 more characters: the `checkout_id` column holds 128 */
    private const CHECKOUT_ID = '/^ucs_[A-Za-z0-9_-]{1,124}\z/';

    /**
     * @var AgentRegistration
     */
    private AgentRegistration $registration;

    /**
     * @var AgentSignature
     */
    private AgentSignature $signature;

    /**
     * @var AgentHandlerInterface
     */
    private AgentHandlerInterface $handler;

    /**
     * @param AgentRegistration $registration
     * @param AgentSignature $signature
     * @param AgentHandlerInterface $handler
     */
    public function __construct(
        AgentRegistration $registration,
        AgentSignature $signature,
        AgentHandlerInterface $handler
    ) {
        $this->registration = $registration;
        $this->signature = $signature;
        $this->handler = $handler;
    }

    /**
     * Answer a call to a signed route
     *
     * @param string $method The HTTP method
     * @param string $type agent.quote or agent.order: the route's type
     * @param string $body The raw request body
     * @param string $header The MONEI-Signature header, or '' when it is missing
     * @param int $storeId The store view of the request URL
     * @return array{status: int, body: array}
     */
    public function dispatch(string $method, string $type, string $body, string $header, int $storeId): array
    {
        if ($method !== 'POST') {
            return self::answer(405, ['error' => 'method']);
        }
        $request = $this->signature->verify($body, $header, $type, $storeId);
        if ($request === null) {
            return self::answer(401, ['error' => 'signature']);
        }
        $request = self::withoutNulls($request);
        if (!self::isValid($request)) {
            return self::answer(400, ['error' => 'request']);
        }
        $mode = $this->registration->mode(ScopeInterface::SCOPE_STORES, $storeId);
        // A failed deregister can leave a registration enabled: the committed toggle decides too.
        $enabled = !empty($this->registration->registrationFor($storeId, $mode)['enabled'])
            && $this->registration->isToggleOn(ScopeInterface::SCOPE_STORES, $storeId);
        try {
            if ($type === self::ORDER) {
                return self::answer(200, $this->handler->order($request, $storeId, $mode, $enabled));
            }
            if (!$enabled || $mode !== $request['mode']) {
                return self::answer(404, ['error' => 'mode']);
            }

            return self::answer(200, $this->handler->quote($request, $storeId));
        } catch (NegativeAmount $e) {
            return self::answer(422, ['error' => 'amount']);
        } catch (LocalizedException | RuntimeException $e) {
            return self::answer(503, ['error' => 'unavailable']);
        }
    }

    /**
     * Build an answer
     *
     * @param int $status
     * @param array $body
     * @return array{status: int, body: array}
     */
    private static function answer(int $status, array $body): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /**
     * Remove the null fields of a request, its addresses and its buyer: a null field counts as absent
     *
     * @param array $request
     * @return array
     */
    private static function withoutNulls(array $request): array
    {
        $request = array_filter($request, static fn ($value): bool => $value !== null);
        foreach (['shippingAddress', 'billingAddress', 'buyer'] as $field) {
            if (isset($request[$field]) && is_array($request[$field])) {
                $request[$field] = array_filter($request[$field], static fn ($value): bool => $value !== null);
            }
        }

        return $request;
    }

    /**
     * Check the fields of a verified request (contract v1.2 "Quote and order fields")
     *
     * @param array $request
     * @return bool
     */
    private static function isValid(array $request): bool
    {
        if (!is_string($request['agentCheckoutId'] ?? null) || !preg_match(self::CHECKOUT_ID, $request['agentCheckoutId'])
            || !is_string($request['currency'] ?? null) || !preg_match('/^[A-Z]{3}\z/', $request['currency'])
            || !is_array($request['lines'] ?? null) || $request['lines'] === [] || !array_is_list($request['lines'])
            || (isset($request['selectedShipping']) && !self::isId($request['selectedShipping']))) {
            return false;
        }
        foreach ($request['lines'] as $line) {
            if (!is_array($line) || !self::isId($line['id'] ?? null)
                || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1) {
                return false;
            }
        }
        foreach (['shippingAddress', 'billingAddress'] as $field) {
            if (isset($request[$field]) && !self::isStringMap($request[$field])) {
                return false;
            }
        }
        if ($request['type'] === self::QUOTE) {
            return true;
        }

        $buyer = $request['buyer'] ?? null;
        $isCard = isset($request['sessionId']);
        $isBizum = isset($request['bizumPhone']);

        return is_int($request['attempt'] ?? null) && $request['attempt'] >= 0
            && is_int($request['expectedTotal'] ?? null) && $request['expectedTotal'] >= 0
            && is_int($request['submitBefore'] ?? null)
            && $isCard !== $isBizum
            && (!$isCard || (is_string($request['sessionId']) && strpos($request['sessionId'], 'ucp_') === 0))
            && (!$isBizum || self::isId($request['bizumPhone']))
            && self::isStringMap($buyer)
            && trim((string) ($buyer['name'] ?? '')) !== ''
            && filter_var($buyer['email'] ?? null, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Check a value is a nonempty string, as every ID of the contract
     *
     * @param mixed $value
     * @return bool
     */
    private static function isId($value): bool
    {
        return is_string($value) && $value !== '';
    }

    /**
     * Check a value is an object of string fields, as a UCP postal address or the buyer
     *
     * @param mixed $value
     * @return bool
     */
    private static function isStringMap($value): bool
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return false;
        }
        foreach ($value as $field) {
            if (!is_string($field)) {
                return false;
            }
        }

        return true;
    }
}
