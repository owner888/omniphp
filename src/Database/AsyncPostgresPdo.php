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
        }
        $this->pool->close();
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
        $result = ClientLoop::run(function () use ($txConn, $sql, $params, $paramTypes, $timeout, $signal): PostgresResult {
            if ($txConn !== null) {
                return $txConn->query($sql, $params, $timeout, $signal, $paramTypes);
            }
            return $this->pool->withConnection(
                static fn (PostgresConnection $conn): PostgresResult => $conn->query($sql, $params, $timeout, $signal, $paramTypes),
                $signal,
            );
        });

        if ($result->lastInsertId !== null && $result->lastInsertId !== '') {
            $this->recordInsertId($result->lastInsertId);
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

        $guard = self::makeTxGuard($conn, $this->pool);
        $fiber = Fiber::getCurrent();
        if ($fiber !== null) {
            $this->fiberTransactions[$fiber] = $guard;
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
                    $conn->rollback();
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

    private function currentTxConnection(): ?PostgresConnection
    {
        $fiber = Fiber::getCurrent();
        $guard = $fiber !== null ? ($this->fiberTransactions[$fiber] ?? null) : $this->rootTransaction;
        return $guard?->connection();
    }

    private function takeTxConnection(): ?PostgresConnection
    {
        $fiber = Fiber::getCurrent();
        if ($fiber !== null) {
            $guard = $this->fiberTransactions[$fiber] ?? null;
            unset($this->fiberTransactions[$fiber]);
            return $guard?->detach();
        }
        $guard = $this->rootTransaction;
        $this->rootTransaction = null;
        return $guard?->detach();
    }

    private static function makeTxGuard(PostgresConnection $conn, PostgresPool $pool): object
    {
        return new class($conn, $pool) {
            private ?PostgresConnection $conn;

            public function __construct(PostgresConnection $conn, private readonly PostgresPool $pool)
            {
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
        } else {
            $this->rootInsertId = $id;
        }
    }
}
