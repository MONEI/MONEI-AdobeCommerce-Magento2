<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Monei\ApiException;
use Monei\Configuration;
use Monei\MoneiClient;

/**
 * Verifies a signed agent call: its `MONEI-Signature` v2 with the signing secret of the store view's registration
 * in the request's mode, the signed `t` within 300 seconds of now, the route's `type` and the registered
 * `agentShopId`.
 */
class AgentSignature
{
    private const MAX_BODY = 262144;
    private const MAX_AGE = 300;

    /**
     * @var AgentRegistration
     */
    private AgentRegistration $registration;

    /**
     * @var DateTime
     */
    private DateTime $dateTime;

    /**
     * @param AgentRegistration $registration
     * @param DateTime $dateTime
     */
    public function __construct(AgentRegistration $registration, DateTime $dateTime)
    {
        $this->registration = $registration;
        $this->dateTime = $dateTime;
    }

    /**
     * Verify a call
     *
     * @param string $body The raw request body
     * @param string $header The MONEI-Signature header, or '' when it is missing
     * @param string $type agent.quote or agent.order: the route's type
     * @param int $storeId The store view of the request URL
     * @return array|null The decoded request, or null when the call is refused
     */
    public function verify(string $body, string $header, string $type, int $storeId): ?array
    {
        if (strlen($body) > self::MAX_BODY) {
            return null;
        }
        $request = json_decode($body, true);
        if (!is_array($request) || ($request['type'] ?? null) !== $type
            || !in_array($request['mode'] ?? null, AgentRegistration::MODES, true)) {
            return null;
        }
        $registration = $this->registration->registrationFor($storeId, $request['mode']);
        $secret = (string) ($registration['signingSecret'] ?? '');
        if ($secret === '' || ($request['agentShopId'] ?? null) !== $registration['agentShopId']) {
            return null;
        }
        // Exactly one t: the SDK reads the last one, so a second t could pass the age check with a fresh value
        // while the HMAC uses an old one.
        if (preg_match_all('/(?:^|,)t=([^,]*)/', $header, $matches) !== 1
            || !preg_match('/^[1-9][0-9]{0,10}\z/', $matches[1][0])
            || abs((int) $this->dateTime->gmtTimestamp() - (int) $matches[1][0]) > self::MAX_AGE) {
            return null;
        }
        try {
            (new MoneiClient('', new Configuration()))->verifySignature($body, $header, $secret);
        } catch (ApiException $e) {
            return null;
        }

        return $request;
    }
}
