<?php

declare(strict_types=1);

namespace App\Database;

use DateTimeInterface;
use Illuminate\Database\PostgresConnection as BasePostgresConnection;
use PDO;

class PostgresConnection extends BasePostgresConnection
{
    /**
     * Determine whether PDO emulated prepared statements are active for this connection.
     */
    protected function emulatesPrepares(): bool
    {
        $options = $this->getConfig('options');

        if (is_array($options) && array_key_exists(PDO::ATTR_EMULATE_PREPARES, $options)) {
            return (bool) $options[PDO::ATTR_EMULATE_PREPARES];
        }

        return false;
    }

    /**
     * Prepare the query bindings for execution.
     *
     * When PDO emulated prepares are enabled for PgBouncer/Supabase transaction pooling,
     * casting booleans to integers causes PostgreSQL to reject `boolean = integer` comparisons.
     *
     * @param  array<int|string, mixed>  $bindings
     * @return array<int|string, mixed>
     */
    #[\Override]
    public function prepareBindings(array $bindings): array
    {
        if (! $this->emulatesPrepares()) {
            return parent::prepareBindings($bindings);
        }

        $grammar = $this->getQueryGrammar();

        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = $value->format($grammar->getDateFormat());
            }
        }

        return $bindings;
    }

    /**
     * Bind values to their parameters in the given statement.
     *
     * @param  \PDOStatement  $statement
     * @param  array<int|string, mixed>  $bindings
     */
    #[\Override]
    public function bindValues($statement, $bindings): void
    {
        if (! $this->emulatesPrepares()) {
            parent::bindValues($statement, $bindings);

            return;
        }

        foreach ($bindings as $key => $value) {
            $statement->bindValue(
                is_string($key) ? $key : $key + 1,
                $value,
                match (true) {
                    is_bool($value) => PDO::PARAM_BOOL,
                    is_null($value) => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    is_resource($value) => PDO::PARAM_LOB,
                    default => PDO::PARAM_STR,
                },
            );
        }
    }
}
