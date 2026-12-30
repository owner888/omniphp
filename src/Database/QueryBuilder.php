<?php

declare(strict_types=1);

namespace OmniPHP\Database;

use OmniPHP\Logger;

/** Keep connection recovery, logging and the async PostgreSQL fast path in the framework. */
class QueryBuilder extends \OmniPHP\Query\QueryBuilder
{
    protected function escapeId(string $identifier): string
    {
        return DB::escapeIdentifierForDriver($identifier, $this->driver);
    }

    /** Legacy framework API: string projections must be trusted SQL. */
    // PHP 8.4 does not infer that callable covers the parent's explicit Closure type.
    public function selectSub(\Closure|callable|\OmniPHP\Query\QueryBuilder|string $query, string $as): self
    {
        $sub = is_string($query) ? ['sql' => $query, 'bindings' => []] : $this->resolveSubQuery($query);
        return $this->addSubquery($sub, $as);
    }

    protected function resolveSubQuery(callable|\OmniPHP\Query\QueryBuilder $subQuery): array
    {
        if (is_string($subQuery) || is_array($subQuery)) {
            $subQuery = \Closure::fromCallable($subQuery);
        }
        return parent::resolveSubQuery($subQuery);
    }

    protected function batchTransaction(string $operation): void
    {
        DB::$operation();
    }

    protected function executeQuery(callable $callback): mixed
    {
        $start = microtime(true);

        try {
            $result = $callback();

            $time = microtime(true) - $start;
            DB::logQuery($this->lastExecutedSql ?? $this->buildSelectSql(), $this->bindings, $time);

            return $result;
        } catch (\PDOException $e) {

            $isDefaultDb = DB::isInitialized() && $this->pdo === DB::connection();
            if ($isDefaultDb && !DB::inTransaction() && DB::isConnectionError($e)) {
                Logger::warning("[DB] QueryBuilder: connection lost, reconnecting...");
                DB::reconnect();

                $this->pdo = DB::connection();

                $start = microtime(true);
                $result = $callback();

                $time = microtime(true) - $start;
                DB::logQuery($this->lastExecutedSql ?? 'RECONNECT + RETRY', $this->bindings, $time);

                return $result;
            }

            $time = microtime(true) - $start;
            DB::logQuery('FAILED: ' . ($this->lastExecutedSql ?? $e->getMessage()), $this->bindings, $time);

            throw $e;
        }
    }

    public function get(array|string $columns = ['*']): array
    {
        if ($columns !== ['*'] && $this->select === ['*']) {
            $this->select(is_array($columns) ? $columns : [$columns]);
        }

        // Fast path for native async PostgreSQL driver: skip closure, AsyncPostgresStatement, and PostgresResult allocation
        if ($this->pdo instanceof AsyncPostgresPdo) {
            $start = microtime(true);
            $sql = $this->buildSelectSql();
            $this->lastExecutedSql = $sql;
            if ($this->bindings === [] && !str_contains($sql, '??')) {
                $pgSql = $sql;
                $positional = [];
                $positionalTypes = [];
            } else {
                $cachedSql = AsyncPostgresStatement::lookupPositionalSql($sql, $this->bindings);
                if ($cachedSql !== null) {
                    $pgSql = $cachedSql;
                    $positional = $this->bindings;
                    $positionalTypes = [];
                } else {
                    [$pgSql, $positional, $positionalTypes] = AsyncPostgresStatement::translateParameters($sql, $this->bindings);
                }
            }
            try {
                $rows = $this->pdo->runQueryRows($pgSql, $positional, $positionalTypes, null, null, $start);
                DB::logQuery($sql, $this->bindings, microtime(true) - $start);
                return $rows;
            } catch (\PDOException $e) {
                $isDefaultDb = DB::isInitialized() && $this->pdo === DB::connection();
                if ($isDefaultDb && !DB::inTransaction() && DB::isConnectionError($e)) {
                    Logger::warning("[DB] QueryBuilder: connection lost, reconnecting...");
                    DB::reconnect();
                    $this->pdo = DB::connection();
                    $start = microtime(true);
                    $rows = $this->pdo instanceof AsyncPostgresPdo
                        ? $this->pdo->runQueryRows($pgSql, $positional, $positionalTypes, null, null, $start)
                        : (function () use ($sql): array {
                            $stmt = $this->pdo->prepare($sql);
                            $stmt->execute($this->bindings);
                            return $stmt->fetchAll();
                        })();
                    DB::logQuery($sql, $this->bindings, microtime(true) - $start);
                    return $rows;
                }
                DB::logQuery('FAILED: ' . $sql, $this->bindings, microtime(true) - $start);
                throw $e;
            }
        }

        return parent::get();
    }

    public function first(array|string $columns = ['*']): ?array
    {
        $this->limit = 1;
        if ($this->pdo instanceof AsyncPostgresPdo) {
            if ($columns !== ['*'] && $this->select === ['*']) {
                $this->select(is_array($columns) ? $columns : [$columns]);
            }
            $start = microtime(true);
            $sql = $this->buildSelectSql();
            $this->lastExecutedSql = $sql;
            if ($this->bindings === [] && !str_contains($sql, '??')) {
                $pgSql = $sql;
                $positional = [];
                $positionalTypes = [];
            } else {
                $cachedSql = AsyncPostgresStatement::lookupPositionalSql($sql, $this->bindings);
                if ($cachedSql !== null) {
                    $pgSql = $cachedSql;
                    $positional = $this->bindings;
                    $positionalTypes = [];
                } else {
                    [$pgSql, $positional, $positionalTypes] = AsyncPostgresStatement::translateParameters($sql, $this->bindings);
                }
            }
            try {
                $row = $this->pdo->runQueryFirstRow($pgSql, $positional, $positionalTypes, null, null, $start);
                DB::logQuery($sql, $this->bindings, microtime(true) - $start);
                return $row;
            } catch (\PDOException $e) {
                $isDefaultDb = DB::isInitialized() && $this->pdo === DB::connection();
                if ($isDefaultDb && !DB::inTransaction() && DB::isConnectionError($e)) {
                    Logger::warning("[DB] QueryBuilder: connection lost, reconnecting...");
                    DB::reconnect();
                    $this->pdo = DB::connection();
                    $start = microtime(true);
                    $row = $this->pdo instanceof AsyncPostgresPdo
                        ? $this->pdo->runQueryFirstRow($pgSql, $positional, $positionalTypes, null, null, $start)
                        : (function () use ($sql): ?array {
                            $stmt = $this->pdo->prepare($sql);
                            $stmt->execute($this->bindings);
                            $res = $stmt->fetch();
                            return is_array($res) ? $res : null;
                        })();
                    DB::logQuery($sql, $this->bindings, microtime(true) - $start);
                    return $row;
                }
                DB::logQuery('FAILED: ' . $sql, $this->bindings, microtime(true) - $start);
                throw $e;
            }
        }

        return parent::first($columns);
    }
}
