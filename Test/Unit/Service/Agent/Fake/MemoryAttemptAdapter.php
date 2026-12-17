<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;

/**
 * A stateful in-memory `monei_agent_attempt` table behind the adapter calls that AgentAttempts makes.
 *
 * It keeps the primary key (checkout_id, attempt), honours INSERT IGNORE and the WHERE of a conditional update,
 * stores every value as a string as MariaDB returns it, and restores the rows on a rollback.
 * Any query shape it does not model throws, so a test never passes on a WHERE that MariaDB reads differently.
 */
class MemoryAttemptAdapter extends Mysql
{
    public const TABLE = 'monei_agent_attempt';

    private const COLUMNS = [
        'checkout_id',
        'attempt',
        'order_entity_id',
        'increment_id',
        'store_id',
        'mode',
        'amount',
        'currency',
        'method',
        'lines_fingerprint',
        'state',
        'started_at',
        'result',
    ];

    /**
     * Rows keyed by checkout_id and attempt
     *
     * @var array<string, array<string, string|null>>
     */
    public array $rows = [];

    /**
     * @var callable|null Runs before each update with its bind, as a failing database would
     */
    public $beforeUpdate = null;

    /**
     * @var array<string, array<string, string|null>>|null
     */
    private ?array $snapshot = null;

    /**
     * @var int
     */
    private int $level = 0;

    /**
     * No connection: the rows live in memory.
     */
    public function __construct()
    {
    }

    /**
     * @inheritdoc
     */
    public function select()
    {
        return new class extends Select {
            /**
             * @var array<int, array{0: string, 1: mixed}>
             */
            public array $conditions = [];

            /**
             * @var string|null
             */
            public ?string $orderBy = null;

            /**
             * @var int|null
             */
            public ?int $limitCount = null;

            /**
             * @var string|null
             */
            public ?string $table = null;

            /**
             * No adapter: the fake reads the recorded parts.
             */
            public function __construct()
            {
            }

            /**
             * @inheritdoc
             */
            public function from($name, $cols = '*', $schema = null)
            {
                if ($cols !== '*') {
                    throw new \LogicException('The fake selects whole rows only.');
                }
                $this->table = $name;

                return $this;
            }

            /**
             * @inheritdoc
             */
            public function where($cond, $value = null, $type = null)
            {
                $this->conditions[] = [$cond, $value];

                return $this;
            }

            /**
             * @inheritdoc
             */
            public function order($spec)
            {
                $this->orderBy = $spec;

                return $this;
            }

            /**
             * @inheritdoc
             */
            public function limit($count = null, $offset = null)
            {
                if ($offset !== null) {
                    throw new \LogicException('The fake has no offset.');
                }
                $this->limitCount = $count;

                return $this;
            }

            /**
             * @inheritdoc
             */
            public function forUpdate($flag = true)
            {
                return $this;
            }
        };
    }

    /**
     * @inheritdoc
     */
    public function insertArray($table, array $columns, array $data, $strategy = 0)
    {
        $this->checkTable($table);
        if ($strategy !== AdapterInterface::INSERT_IGNORE) {
            throw new \LogicException('The fake models INSERT IGNORE only.');
        }
        $inserted = 0;
        foreach ($data as $values) {
            $row = array_fill_keys(self::COLUMNS, null);
            foreach (array_combine($columns, $values) as $column => $value) {
                $this->checkColumn($column);
                $row[$column] = $this->stored($value);
            }
            $key = $row['checkout_id'] . "\0" . $row['attempt'];
            if (!isset($this->rows[$key])) {
                $this->rows[$key] = $row;
                $inserted++;
            }
        }

        return $inserted;
    }

    /**
     * @inheritdoc
     */
    public function update($table, array $bind, $where = '')
    {
        $this->checkTable($table);
        if ($this->beforeUpdate !== null) {
            ($this->beforeUpdate)($bind);
        }
        if (!is_array($where)) {
            throw new \LogicException('The fake reads an array WHERE only.');
        }
        $conditions = [];
        foreach ($where as $condition => $value) {
            $conditions[] = [$condition, $value];
        }
        $changed = 0;
        foreach ($this->rows as $key => $row) {
            if (!$this->matches($row, $conditions)) {
                continue;
            }
            $new = $row;
            foreach ($bind as $column => $value) {
                $this->checkColumn($column);
                $new[$column] = $this->stored($value);
            }
            // MariaDB counts changed rows, not matched rows.
            if ($new !== $row) {
                $this->rows[$key] = $new;
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * @inheritdoc
     */
    public function fetchRow($sql, $bind = [], $fetchMode = null)
    {
        return $this->runSelect($sql)[0] ?? false;
    }

    /**
     * @inheritdoc
     */
    public function fetchAll($sql, $bind = [], $fetchMode = null)
    {
        return $this->runSelect($sql);
    }

    /**
     * @inheritdoc
     */
    public function beginTransaction()
    {
        if ($this->level === 0) {
            $this->snapshot = $this->rows;
        }
        $this->level++;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function commit()
    {
        $this->level--;
        if ($this->level === 0) {
            $this->snapshot = null;
        }

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function rollBack()
    {
        $this->rows = $this->snapshot ?? $this->rows;
        $this->snapshot = null;
        $this->level = 0;

        return $this;
    }

    /**
     * Run a recorded select
     *
     * @param mixed $select
     * @return array<int, array<string, string|null>>
     */
    private function runSelect($select): array
    {
        if (!$select instanceof Select || !property_exists($select, 'conditions')) {
            throw new \LogicException('The fake runs its own selects only.');
        }
        $this->checkTable($select->table);
        $rows = array_values(array_filter(
            $this->rows,
            fn (array $row): bool => $this->matches($row, $select->conditions)
        ));
        if ($select->orderBy !== null) {
            if (!preg_match('/^(\w+) (ASC|DESC)$/', $select->orderBy, $match)) {
                throw new \LogicException('The fake cannot order by ' . $select->orderBy);
            }
            $this->checkColumn($match[1]);
            usort($rows, fn (array $a, array $b): int => $this->compare($a[$match[1]], $b[$match[1]]));
            if ($match[2] === 'DESC') {
                $rows = array_reverse($rows);
            }
        }

        return $select->limitCount === null ? $rows : array_slice($rows, 0, $select->limitCount);
    }

    /**
     * Check a row against `column = ?`, `column < ?`, `column >= ?` and `column <= ?` conditions
     *
     * @param array<string, string|null> $row
     * @param array<int, array{0: string, 1: mixed}> $conditions
     * @return bool
     */
    private function matches(array $row, array $conditions): bool
    {
        foreach ($conditions as [$condition, $value]) {
            if (!preg_match('/^(\w+) (=|<|>=|<=) \?$/', $condition, $match)) {
                throw new \LogicException('The fake cannot read the condition ' . $condition);
            }
            $this->checkColumn($match[1]);
            $stored = $row[$match[1]];
            if ($stored === null || $value === null) {
                return false;
            }
            $order = $this->compare($stored, $this->stored($value));
            $isMatch = [
                '=' => $order === 0,
                '<' => $order < 0,
                '>=' => $order >= 0,
                '<=' => $order <= 0,
            ][$match[2]];
            if (!$isMatch) {
                return false;
            }
        }

        return true;
    }

    /**
     * Compare two stored values: numbers as numbers, as MariaDB does for an integer column
     *
     * @param string|null $a
     * @param string|null $b
     * @return int
     */
    private function compare(?string $a, ?string $b): int
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (int) $a <=> (int) $b;
        }

        return strcmp((string) $a, (string) $b);
    }

    /**
     * Store a value as MariaDB returns it
     *
     * @param mixed $value
     * @return string|null
     */
    private function stored($value): ?string
    {
        if ($value !== null && !is_scalar($value)) {
            throw new \LogicException('The fake stores scalar values only.');
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * @param string|null $table
     * @return void
     */
    private function checkTable(?string $table): void
    {
        if ($table !== self::TABLE) {
            throw new \LogicException('The fake has no table ' . $table);
        }
    }

    /**
     * @param string $column
     * @return void
     */
    private function checkColumn(string $column): void
    {
        if (!in_array($column, self::COLUMNS, true)) {
            throw new \LogicException('The fake has no column ' . $column);
        }
    }
}
