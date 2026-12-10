<?php

declare(strict_types=1);

namespace OmniPHP\Database;

use Fiber;
use OmniPHP\Database\Postgres\PostgresConfig;
use OmniPHP\Database\Postgres\PostgresConnection;
use OmniPHP\Database\Postgres\PostgresPool;
use OmniPHP\Database\Postgres\PostgresResult;
use OmniPHP\Http\ClientLoop;
use Owner888\Async\AbortSignal;
use PDO;
use PDOException;
use PDOStatement;
use WeakMap;

/**
 * PDO subclass backed by non-blocking ext-pgsql (libpq async API) scheduled on Owner888\Async\Loop.
 *
 * Transactions and lastInsertId() are isolated per Fiber via WeakMap so concurrent
 * coroutines sharing the same DB::connection() never interleave transactions or insert IDs.
 */
class AsyncPostgresPdo extends PDO
{
    private readonly PostgresConfig $config;
    private readonly PostgresPool $pool;
    private int $defaultFetchMode = PDO::FETCH_ASSOC;
    private ?string $serverVersion = null;

    /** @var WeakMap<Fiber, object> RAII guards ensuring abandoned transactions release their pool slot on Fiber GC */
    private WeakMap $fiberTransactions;
    private ?object $rootTransaction = null;
    private int $activeTxCount = 0;

    /** @var WeakMap<Fiber, string> */
    private WeakMap $fiberInsertIds;
    private string $rootInsertId = '0';

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        // Intentionally do not call parent::__construct(): all I/O uses non-blocking libpq.
        $this->fiberTransactions = new WeakMap();
        $this->fiberInsertIds = new WeakMap();

        $this->config = PostgresConfig::fromArray($config);
        $this->pool = new PostgresPool($this->config);

        // Verify connectivity eagerly to match PDO constructor semantics
        try {
            ClientLoop::run(function (): void {
                $this->pool->withConnection(function (PostgresConnection $conn): void {
                    $conn->ping();
                    $ver = $conn->serverVersion();
                    if ($ver !== '') {
                        $this->serverVersion = $ver;
                    }
                });
            });
        } catch (\Throwable $e) {
            $this->pool->close();
            if ($e instanceof PDOException) {
                throw $e;
            }
            $pdoEx = new PDOException($e->getMessage(), 0, $e);
            $pdoEx->errorInfo = ['08006', 7, $e->getMessage()];
            throw $pdoEx;
        }
    }

    public function pool(): PostgresPool
    {
        return $this->pool;
    }

    public function config(): PostgresConfig
    {
        return $this->config;
    }

    public function close(): void
    {
        if ($this->rootTransaction !== null) {
            $conn = $this->rootTransaction->detach();
            $conn?->close();
            $this->rootTransaction = null;
            $this->activeTxCount = max(0, $this->activeTxCount - 1);
        }
        $this->pool->close();
    }

    /**
     * Zero-wrapper-allocation single-row SELECT fast path used by {@see QueryBuilder::first()}.
     *
     * @param list<mixed> $params
     * @param array<int, int> $paramTypes
     * @return ?array<string, mixed>
     */
    public function runQueryFirstRow(
        string $sql,
        array $params = [],
        array $paramTypes = [],
        ?float $timeout = null,
        ?AbortSignal $signal = null,
        ?float $now = null,
    ): ?array {
        if ($this->activeTxCount === 0 && !ClientLoop::isForeignFiber() && Fiber::getCurrent() !== null) {
            $conn = $this->pool->acquire($signal, $now);
            try {
                return $conn->queryFirstRow($sql, $params, $timeout, $signal, $paramTypes, $now);
            } finally {
                $this->pool->release($conn, true);
            }
        }

        $rows = $this->runQuery($sql, $params, $paramTypes, $timeout, $signal)->rows;
        return $rows[0] ?? null;
    }

    /**
     * Zero-object-allocation SELECT fast path used by {@see QueryBuilder::get()}.
     *
     * @param list<mixed> $params
     * @param array<int, int> $paramTypes
     * @return list<array<string, mixed>>
     */
    public function runQueryRows(
        string $sql,
        array $params = [],
        array $paramTypes = [],
        ?float $timeout = null,
        ?AbortSignal $signal = null,
        ?float $now = null,
    ): array {
        if ($this->activeTxCount === 0 && !ClientLoop::isForeignFiber() && Fiber::getCurrent() !== null) {
            $conn = $this->pool->acquire($signal, $now);
            try {
                return $conn->queryRows($sql, $params, $timeout, $signal, $paramTypes, $now);
            } finally {
                $this->pool->release($conn, true);
            }
        }

        return $this->runQuery($sql, $params, $paramTypes, $timeout, $signal)->rows;
    }

    /**
     * Internal query entry point used by {@see AsyncPostgresStatement}.
     *
     * @param list<mixed> $params
     * @param array<int, int> $paramTypes
     */
    public function runQuery(
        string $sql,
        array $params = [],
        array $paramTypes = [],
        ?float $timeout = null,
        ?AbortSignal $signal = null,
    ): PostgresResult {
        $txConn = $this->currentTxConnection();
        $firstChar = $sql !== '' ? $sql[0] : '';
        $isInsert = ($firstChar === 'I' || $firstChar === 'i' || $firstChar <= ' ')
            && preg_match('/^\s*INSERT\s+INTO\b/i', $sql) === 1;
        $capturedInsertId = null;

        // Zero-closure fast path when already executing inside a Fiber
        if (!ClientLoop::isForeignFiber() && Fiber::getCurrent() !== null) {
            if ($txConn !== null) {
                $result = $txConn->query($sql, $params, $timeout, $signal, $paramTypes, $isInsert);
                if ($isInsert) {
                    if ($result->lastInsertId !== null && $result->lastInsertId !== '') {
                        $capturedInsertId = $result->lastInsertId;
                    } elseif ($result->affectedRows > 0) {
                        $capturedInsertId = self::fetchLastVal($txConn, true, $timeout, $signal);
                    }
                }
            } else {
                $conn = $this->pool->acquire($signal);
                try {
                    $result = $conn->query($sql, $params, $timeout, $signal, $paramTypes, $isInsert);
                    if ($isInsert) {
                        if ($result->lastInsertId !== null && $result->lastInsertId !== '') {
                            $capturedInsertId = $result->lastInsertId;
                        } elseif ($result->affectedRows > 0) {
                            $capturedInsertId = self::fetchLastVal($conn, false, $timeout, $signal);
                        }
                    }
                } finally {
                    $this->pool->release($conn);
                }
            }
        } else {
            $result = ClientLoop::run(function () use ($txConn, $sql, $params, $paramTypes, $timeout, $signal, $isInsert, &$capturedInsertId): PostgresResult {
                $exec = static function (PostgresConnection $conn, bool $inTx) use ($sql, $params, $paramTypes, $timeout, $signal, $isInsert, &$capturedInsertId): PostgresResult {
                    $res = $conn->query($sql, $params, $timeout, $signal, $paramTypes, $isInsert);
                    if ($isInsert) {
                        if ($res->lastInsertId !== null && $res->lastInsertId !== '') {
                            $capturedInsertId = $res->lastInsertId;
                        } elseif ($res->affectedRows > 0) {
                            $capturedInsertId = self::fetchLastVal($conn, $inTx, $timeout, $signal);
                        }
                    }
                    return $res;
                };

                if ($txConn !== null) {
                    return $exec($txConn, true);
                }
                return $this->pool->withConnection(
                    static fn (PostgresConnection $conn): PostgresResult => $exec($conn, false),
                    $signal,
                );
            });
        }

        if ($capturedInsertId !== null && $capturedInsertId !== '') {
            $this->recordInsertId($capturedInsertId);
        }

        return $result;
    }

    #[\Override]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $stmt = new AsyncPostgresStatement($this, $query);
        $stmt->setFetchMode($this->defaultFetchMode);
        return $stmt;
    }

    #[\Override]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = new AsyncPostgresStatement($this, $query);
        $stmt->setFetchMode($fetchMode ?? $this->defaultFetchMode);
        $stmt->execute();
        return $stmt;
    }

    #[\Override]
    public function exec(string $statement): int|false
    {
        return $this->runQuery($statement)->affectedRows;
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        if ($this->inTransaction()) {
            throw new PDOException('There is already an active transaction');
        }

        $conn = ClientLoop::run(function (): PostgresConnection {
            $conn = $this->pool->acquire();
            try {
                $conn->beginTransaction();
                return $conn;
            } catch (\Throwable $e) {
                $this->pool->release($conn);
                throw $e;
            }
        });

        $guard = self::makeTxGuard($conn, $this->pool, function (): void {
            $this->activeTxCount = max(0, $this->activeTxCount - 1);
        });
        $this->activeTxCount++;
        $fiber = Fiber::getCurrent();
        if ($fiber !== null) {
            $this->fiberTransactions[$fiber] = $guard;
            FiberDatabaseState::track($fiber, $this);
        } else {
            $this->rootTransaction = $guard;
        }
        return true;
    }

    #[\Override]
    public function commit(): bool
    {
        $conn = $this->takeTxConnection();
        if ($conn === null) {
            throw new PDOException('There is no active transaction');
        }

        ClientLoop::run(function () use ($conn): void {
            try {
                $conn->commit();
            } finally {
                $this->pool->release($conn);
            }
        });
        return true;
    }

    #[\Override]
    public function rollBack(): bool
    {
        $conn = $this->takeTxConnection();
        if ($conn === null) {
            throw new PDOException('There is no active transaction');
        }

        ClientLoop::run(function () use ($conn): void {
            try {
                if ($conn->isAlive()) {
                    $conn->rollBack();
                }
            } finally {
                $this->pool->release($conn);
            }
        });
        return true;
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->currentTxConnection() !== null;
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string|false
    {
        if ($name !== null && $name !== '') {
            $res = $this->runQuery('SELECT currval($1) AS val', [$name]);
            $val = $res->rows[0]['val'] ?? null;
            return $val !== null ? (string) $val : false;
        }

        $fiber = Fiber::getCurrent();
        return $fiber !== null ? ($this->fiberInsertIds[$fiber] ?? '0') : $this->rootInsertId;
    }

    #[\Override]
    public function setAttribute(int $attribute, mixed $value): bool
    {
        if ($attribute === PDO::ATTR_DEFAULT_FETCH_MODE && is_int($value)) {
            $this->defaultFetchMode = $value;
        }
        return true;
    }

    #[\Override]
    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_DRIVER_NAME => 'pgsql',
            PDO::ATTR_DEFAULT_FETCH_MODE => $this->defaultFetchMode,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_SERVER_INFO => $this->checkServerInfo(),
            PDO::ATTR_SERVER_VERSION => $this->queryServerVersion(),
            default => null,
        };
    }

    #[\Override]
    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return "'" . str_replace("'", "''", $string) . "'";
    }

    private function checkServerInfo(): string
    {
        ClientLoop::run(function (): void {
            $this->pool->withConnection(static fn (PostgresConnection $conn): bool => $conn->ping());
        });
        return 'async ext-pgsql';
    }

    private function queryServerVersion(): string
    {
        if ($this->serverVersion !== null) {
            return $this->serverVersion;
        }
        $rows = $this->runQuery('SHOW server_version')->rows;
        $version = (string) ($rows[0]['server_version'] ?? '');
        if ($version !== '') {
            $this->serverVersion = $version;
        }
        return $version;
    }

    /** @internal Drop an abandoned transaction guard (closes the dirty connection) and insert ID. */
    public function clearFiberState(Fiber $fiber): void
    {
        unset($this->fiberInsertIds[$fiber], $this->fiberTransactions[$fiber]);
    }

    private function currentTxConnection(): ?PostgresConnection
    {
        if ($this->activeTxCount === 0) {
            return null;
        }
        $fiber = Fiber::getCurrent();
        $guard = $fiber !== null ? ($this->fiberTransactions[$fiber] ?? null) : $this->rootTransaction;
        return $guard?->connection();
    }

    private function takeTxConnection(): ?PostgresConnection
    {
        if ($this->activeTxCount === 0) {
            return null;
        }
        $fiber = Fiber::getCurrent();
        if ($fiber !== null) {
            $guard = $this->fiberTransactions[$fiber] ?? null;
            unset($this->fiberTransactions[$fiber]);
            $conn = $guard?->detach();
            if ($conn !== null) {
                $this->activeTxCount = max(0, $this->activeTxCount - 1);
            }
            return $conn;
        }
        $guard = $this->rootTransaction;
        $this->rootTransaction = null;
        $conn = $guard?->detach();
        if ($conn !== null) {
            $this->activeTxCount = max(0, $this->activeTxCount - 1);
        }
        return $conn;
    }

    private static function makeTxGuard(PostgresConnection $conn, PostgresPool $pool, \Closure $onRelease): object
    {
        return new class($conn, $pool, $onRelease) {
            private ?PostgresConnection $conn;

            public function __construct(
                PostgresConnection $conn,
                private readonly PostgresPool $pool,
                private readonly \Closure $onRelease,
            ) {
                $this->conn = $conn;
            }

            public function connection(): ?PostgresConnection
            {
                return $this->conn;
            }

            public function detach(): ?PostgresConnection
            {
                $c = $this->conn;
                $this->conn = null;
                return $c;
            }

            public function __destruct()
            {
                if ($this->conn !== null) {
                    $c = $this->conn;
                    $this->conn = null;
                    ($this->onRelease)();
                    // Abandoned transaction: close dirty connection and free pool slot (no I/O in destructor).
                    $c->close();
                    $this->pool->release($c);
                }
            }
        };
    }

    private function recordInsertId(string $id): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber !== null) {
            $this->fiberInsertIds[$fiber] = $id;
            FiberDatabaseState::track($fiber, $this);
        } else {
            $this->rootInsertId = $id;
        }
    }

    /**
     * Safely query PostgreSQL's session-scoped lastval() on the exact connection that ran INSERT.
     * Inside a transaction, uses a savepoint so sequence-less tables (SQLSTATE 55000) never abort the tx.
     */
    private static function fetchLastVal(
        PostgresConnection $conn,
        bool $inTx,
        ?float $timeout,
        ?AbortSignal $signal,
    ): ?string {
        try {
            if ($inTx) {
                $conn->query('SAVEPOINT _omniphp_lastval', [], $timeout, $signal);
            }
            $lv = $conn->query('SELECT lastval() AS val', [], $timeout, $signal);
            if ($inTx) {
                $conn->query('RELEASE SAVEPOINT _omniphp_lastval', [], $timeout, $signal);
            }
            $val = $lv->rows[0]['val'] ?? null;
            return $val !== null ? (string) $val : null;
        } catch (PDOException $e) {
            $state = (string) ($e->errorInfo[0] ?? '');
            if ($inTx) {
                try {
                    $conn->query('ROLLBACK TO SAVEPOINT _omniphp_lastval', [], $timeout, $signal);
                    $conn->query('RELEASE SAVEPOINT _omniphp_lastval', [], $timeout, $signal);
                } catch (\Throwable) {
                    // Best-effort cleanup
                }
            }
            // 55000: lastval is not yet defined in this session (table without identity/sequence)
            if ($state === '55000') {
                return null;
            }
            return null;
        }
    }
}
