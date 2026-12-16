<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * The attempt rows of each AgentCheckout in `monei_agent_attempt`, one row per (checkout_id, attempt).
 *
 * A row is returned with integer columns as int, `order_entity_id` and `lines_fingerprint` as null when unset,
 * and `result` as a decoded array (empty when unset).
 */
class AgentAttempts
{
    public const STATE_CREATING = 'creating';
    public const STATE_FINISHED = 'finished';
    public const STATE_UNKNOWN = 'unknown';

    private const TABLE = 'monei_agent_attempt';

    private const RESERVED_COLUMNS = [
        'checkout_id',
        'attempt',
        'increment_id',
        'store_id',
        'mode',
        'amount',
        'currency',
        'method',
        'lines_fingerprint',
        'state',
        'started_at',
    ];

    /**
     * @var ResourceConnection
     */
    private ResourceConnection $resource;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * Get the row of one attempt
     *
     * @param string $checkoutId
     * @param int $attempt
     * @return array|null
     */
    public function find(string $checkoutId, int $attempt): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table())
            ->where('checkout_id = ?', $checkoutId)
            ->where('attempt = ?', $attempt);

        return $this->normalise($connection->fetchRow($select));
    }

    /**
     * Get the row with the highest attempt, or the highest attempt below $before
     *
     * @param string $checkoutId
     * @param int|null $before
     * @return array|null
     */
    public function latest(string $checkoutId, ?int $before = null): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table())
            ->where('checkout_id = ?', $checkoutId)
            ->order('attempt DESC')
            ->limit(1);
        if ($before !== null) {
            $select->where('attempt < ?', $before);
        }

        return $this->normalise($connection->fetchRow($select));
    }

    /**
     * Get every row of one AgentCheckout, lowest attempt first
     *
     * @param string $checkoutId
     * @return array[]
     */
    public function forCheckout(string $checkoutId): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table())
            ->where('checkout_id = ?', $checkoutId)
            ->order('attempt ASC');

        return array_map(fn (array $row): array => $this->normalise($row), $connection->fetchAll($select));
    }

    /**
     * Get the rows reserved in a time window
     *
     * @param int $from Unix timestamp, included
     * @param int $to Unix timestamp, included
     * @return array[]
     */
    public function startedBetween(int $from, int $to): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table())
            ->where('started_at >= ?', $from)
            ->where('started_at <= ?', $to);

        return array_map(fn (array $row): array => $this->normalise($row), $connection->fetchAll($select));
    }

    /**
     * Get the row of the attempt that placed an order
     *
     * @param int $orderEntityId
     * @return array|null
     */
    public function byOrder(int $orderEntityId): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table())
            ->where('order_entity_id = ?', $orderEntityId);

        return $this->normalise($connection->fetchRow($select));
    }

    /**
     * Reserve an attempt in state `creating`, before its order is placed
     *
     * @param string $checkoutId
     * @param int $attempt
     * @param array $values increment_id, store_id, mode, amount, currency, method, lines_fingerprint, started_at
     * @return bool True only for the request whose row the database kept.
     */
    public function reserve(string $checkoutId, int $attempt, array $values): bool
    {
        $row = [
            $checkoutId,
            $attempt,
            (string) $values['increment_id'],
            (int) $values['store_id'],
            (string) $values['mode'],
            (int) $values['amount'],
            (string) $values['currency'],
            (string) $values['method'],
            isset($values['lines_fingerprint']) ? (string) $values['lines_fingerprint'] : null,
            self::STATE_CREATING,
            (int) $values['started_at'],
        ];

        return $this->connection()->insertArray(
            $this->table(),
            self::RESERVED_COLUMNS,
            [$row],
            AdapterInterface::INSERT_IGNORE
        ) === 1;
    }

    /**
     * Link the placed order to its attempt
     *
     * @param string $checkoutId
     * @param int $attempt
     * @param int $orderEntityId
     * @return void
     */
    public function linkOrder(string $checkoutId, int $attempt, int $orderEntityId): void
    {
        $this->connection()->update(
            $this->table(),
            ['order_entity_id' => $orderEntityId],
            $this->key($checkoutId, $attempt)
        );
    }

    /**
     * Set the state and replace the result, only while the row is in state $from
     *
     * @param string $checkoutId
     * @param int $attempt
     * @param string $state
     * @param array $result
     * @param string $from
     * @return bool True when the row changed.
     */
    public function finish(
        string $checkoutId,
        int $attempt,
        string $state,
        array $result,
        string $from = self::STATE_CREATING
    ): bool {
        return $this->connection()->update(
            $this->table(),
            ['state' => $state, 'result' => json_encode($result)],
            $this->key($checkoutId, $attempt) + ['state = ?' => $from]
        ) > 0;
    }

    /**
     * Close an attempt: state `finished` and `closed` in the result, which keeps all its other fields
     *
     * @param string $checkoutId
     * @param int $attempt
     * @param array|null $answer The order answer that a replay of a row with no payment returns.
     * @return void
     */
    public function close(string $checkoutId, int $attempt, ?array $answer = null): void
    {
        $this->mergeResult(
            $checkoutId,
            $attempt,
            static function (array $result) use ($answer): array {
                $result['closed'] = true;
                if ($answer !== null && !isset($result['paymentId'])) {
                    $result['answer'] = $answer;
                }

                return $result;
            },
            ['state' => self::STATE_FINISHED]
        );
    }

    /**
     * Mark an attempt whose create got a duplicate refusal as `blocked`; the row stays in state `creating`
     *
     * @param string $checkoutId
     * @param int $attempt
     * @return void
     */
    public function block(string $checkoutId, int $attempt): void
    {
        $this->mergeResult(
            $checkoutId,
            $attempt,
            static function (array $result): array {
                $result['blocked'] = true;

                return $result;
            },
            [],
            self::STATE_CREATING
        );
    }

    /**
     * Link a payment to an attempt that has none: state `finished`, and the payment in the result
     *
     * A closed row keeps its `closed` mark. Its stored `answer` and a `blocked` mark go: a replay now answers the
     * payment. The callback and a create that returns after the row was closed both link this way.
     *
     * @param string $checkoutId
     * @param int $attempt
     * @param array $payment paymentId, amount, currency
     * @return bool True when the row got the payment; false when it has a payment already or does not exist.
     */
    public function linkPayment(string $checkoutId, int $attempt, array $payment): bool
    {
        return $this->mergeResult(
            $checkoutId,
            $attempt,
            static function (array $result, array $row) use ($payment): ?array {
                if (isset($result['paymentId'])) {
                    return null;
                }
                unset($result['answer'], $result['blocked']);

                return [
                    'paymentId' => (string) $payment['paymentId'],
                    'amount' => (int) $payment['amount'],
                    'currency' => (string) $payment['currency'],
                    'orderRef' => $row['increment_id'],
                ] + $result;
            },
            ['state' => self::STATE_FINISHED]
        );
    }

    /**
     * Change the result of a row under a row lock
     *
     * The payment callback can write the payment ID between a plain read and write, so the row is locked first.
     *
     * @param string $checkoutId
     * @param int $attempt
     * @param callable $change Takes the decoded result and the row, and returns the new result, or null to keep it.
     * @param array $bind Other columns to set.
     * @param string|null $from Change the row only while it is in this state.
     * @return bool True when the row changed.
     */
    private function mergeResult(
        string $checkoutId,
        int $attempt,
        callable $change,
        array $bind,
        ?string $from = null
    ): bool {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $select = $connection->select()
                ->from($this->table())
                ->where('checkout_id = ?', $checkoutId)
                ->where('attempt = ?', $attempt)
                ->forUpdate(true);
            $row = $this->normalise($connection->fetchRow($select));
            $result = $row !== null && ($from === null || $row['state'] === $from)
                ? $change($row['result'], $row)
                : null;
            $changed = $result !== null && $connection->update(
                $this->table(),
                $bind + ['result' => json_encode($result)],
                $this->key($checkoutId, $attempt)
            ) > 0;
            $connection->commit();

            return $changed;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Cast a fetched row; MariaDB returns every column as a string
     *
     * @param array|false $row
     * @return array|null
     */
    private function normalise($row): ?array
    {
        if (!is_array($row) || $row === []) {
            return null;
        }
        foreach (['attempt', 'store_id', 'amount', 'started_at'] as $column) {
            $row[$column] = (int) $row[$column];
        }
        $row['order_entity_id'] = $row['order_entity_id'] === null ? null : (int) $row['order_entity_id'];
        $result = $row['result'] === null ? [] : json_decode((string) $row['result'], true);
        $row['result'] = is_array($result) ? $result : [];

        return $row;
    }

    /**
     * Get the WHERE of one row
     *
     * @param string $checkoutId
     * @param int $attempt
     * @return array
     */
    private function key(string $checkoutId, int $attempt): array
    {
        return ['checkout_id = ?' => $checkoutId, 'attempt = ?' => $attempt];
    }

    /**
     * Get the connection
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Get the table name with its prefix
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
