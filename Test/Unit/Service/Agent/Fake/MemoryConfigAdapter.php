<?php

declare(strict_types=1);

namespace Monei\MoneiPayment\Test\Unit\Service\Agent\Fake;

use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;

/**
 * Committed `core_config_data` rows in memory, keyed "<scope>/<scope id>/<path>", behind a fetchOne of one value.
 *
 * Any query shape it does not model throws.
 */
class MemoryConfigAdapter extends Mysql
{
    /**
     * @var array<string, string>
     */
    public array $rows = [];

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
             * @var array<string, mixed>
             */
            public array $conditions = [];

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
                if ($cols !== ['value']) {
                    throw new \LogicException('The fake selects the value column only.');
                }
                $this->table = $name;

                return $this;
            }

            /**
             * @inheritdoc
             */
            public function where($cond, $value = null, $type = null)
            {
                if (!preg_match('/^(path|scope|scope_id) = \?$/', $cond, $match)) {
                    throw new \LogicException('The fake cannot read the condition ' . $cond);
                }
                $this->conditions[$match[1]] = $value;

                return $this;
            }
        };
    }

    /**
     * @inheritdoc
     */
    public function fetchOne($sql, $bind = [])
    {
        if (!$sql instanceof Select || !property_exists($sql, 'conditions') || $sql->table !== 'core_config_data'
            || count($sql->conditions) !== 3) {
            throw new \LogicException('The fake runs one exact-scope value select only.');
        }
        $key = $sql->conditions['scope'] . '/' . (int) $sql->conditions['scope_id'] . '/' . $sql->conditions['path'];

        return $this->rows[$key] ?? false;
    }
}
