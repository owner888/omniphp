<?php

declare(strict_types=1);

namespace OmniPHP\Database;

use Fiber;
use OmniPHP\Http\ClientLoop;
use Owner888\Mysql\Config as MysqlConfig;
use Owner888\Mysql\Connection as MysqlConnection;
use Owner888\Mysql\MysqlClient;
use Owner888\Mysql\MysqlError;
use Owner888\Mysql\Pool as MysqlPool;
use Owner888\Mysql\QueryError;
use Owner888\Mysql\Result;
use PDO;
use PDOException;
use PDOStatement;
use WeakMap;

/**
 * PDO subclass backed by owner888/php-mysql for non-blocking Fiber MySQL I/O.
 *
 * Transactions and lastInsertId() are isolated per Fiber via WeakMap so concurrent
 * coroutines sharing the same DB::connection() never interleave transactions or insert IDs.
 */
class AsyncMysqlPdo extends PDO
{
    private readonly MysqlClient $client;
    private int $defaultFetchMode = PDO::FETCH_ASSOC;
    private ?string $serverVersion = null;

    /** @var WeakMap<Fiber, object> RAII guards ensuring abandoned transactions release their pool slot on Fiber GC */
    private WeakMap $fiberTransactions;
    private ?object $rootTransaction = null;

    /** @var WeakMap<Fiber, int> */
    private WeakMap $fiberInsertIds;
    private int $rootInsertId = 0;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        // Intentionally do not call parent::__construct(): all I/O uses owner888/php-mysql.
        $this->fiberTransactions = new WeakMap();
        $this->fiberInsertIds = new WeakMap();

        $host = (string) ($config['host'] ?? '127.0.0.1');
        if ($host === 'localhost') {
            $host = '127.0.0.1';
        }

        $mysqlConfig = new MysqlConfig(
            host: $host,
            port: (int) ($config['port'] ?? 3306),
            user: (string) ($config['username'] ?? $config['user'] ?? 'root'),
            password: (string) ($config['password'] ?? ''),
            database: (string) ($config['database'] ?? ''),
            charset: (string) ($config['charset'] ?? 'utf8mb4'),
            tls: (bool) ($config['tls'] ?? false),
            connectTimeout: (float) ($config['connect_timeout'] ?? $config['timeout'] ?? 5.0),
            readTimeout: (float) ($config['read_timeout'] ?? 30.0),
            poolSize: max(1, (int) ($config['pool_size'] ?? 16)),
            idleTimeout: (float) ($config['idle_timeout'] ?? 60.0),
        );

        $this->client = new MysqlClient($mysqlConfig);

        // Verify connectivity eagerly to match PDO constructor semantics
        try {
            ClientLoop::run(fn (): bool => $this->client->ping());
        } catch (MysqlError $e) {
            $this->client->close();
            throw self::toPdoException($e);
        }
    }

    public function client(): MysqlClient
    {
        return $this->client;
    }

    public function close(): void
    {
        if ($this->rootTransaction !== null) {
            $conn = $this->rootTransaction->detach();
            $conn?->close();
            $this->rootTransaction = null;
        }
        $this->client->close();
    }

    /**
     * Internal query entry point used by {@see AsyncMysqlStatement}.
     *
     * @param list<mixed> $params
     */
    public function runQuery(string $sql, array $params = []): Result
    {
        try {
            $txConn = $this->currentTxConnection();
            $result = ClientLoop::run(function () use ($txConn, $sql, $params): Result {
                if ($txConn !== null) {
                    return $txConn->query($sql, $params);
                }
                return $this->client->query($sql, $params);
            });
        } catch (MysqlError $e) {
            throw self::toPdoException($e);
        }

        if ($result->lastInsertId > 0) {
            $this->recordInsertId($result->lastInsertId);
        }

        return $result;
    }

    #[\Override]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $stmt = new AsyncMysqlStatement($this, $query);
        $stmt->setFetchMode($this->defaultFetchMode);
        return $stmt;
    }

    #[\Override]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = new AsyncMysqlStatement($this, $query);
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

        try {
            $conn = ClientLoop::run(function (): MysqlConnection {
                $conn = $this->client->pool()->acquire();
                try {
                    $conn->beginTransaction();
                    return $conn;
                } catch (\Throwable $e) {
                    $this->client->pool()->release($conn);
                    throw $e;
                }
            });
        } catch (MysqlError $e) {
            throw self::toPdoException($e);
        }

        $guard = self::makeTxGuard($conn, $this->client->pool());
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

        try {
            ClientLoop::run(function () use ($conn): void {
                try {
                    $conn->commit();
                } finally {
                    $this->client->pool()->release($conn);
                }
            });
        } catch (MysqlError $e) {
            throw self::toPdoException($e);
        }
        return true;
    }

    #[\Override]
    public function rollBack(): bool
    {
        $conn = $this->takeTxConnection();
        if ($conn === null) {
            throw new PDOException('There is no active transaction');
        }

        try {
            ClientLoop::run(function () use ($conn): void {
                try {
                    if ($conn->isAlive()) {
                        $conn->rollback();
                    }
                } finally {
                    $this->client->pool()->release($conn);
                }
            });
        } catch (MysqlError $e) {
            throw self::toPdoException($e);
        }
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
        $fiber = Fiber::getCurrent();
        $id = $fiber !== null ? ($this->fiberInsertIds[$fiber] ?? 0) : $this->rootInsertId;
        return (string) $id;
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
            PDO::ATTR_DRIVER_NAME => 'mysql',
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
        $escaped = strtr($string, [
            '\\' => '\\\\',
            "\0" => '\\0',
            "\n" => '\\n',
            "\r" => '\\r',
            "'" => "\\'",
            '"' => '\\"',
            "\x1a" => '\\Z',
        ]);
        return "'" . $escaped . "'";
    }

    private function checkServerInfo(): string
    {
        try {
            ClientLoop::run(fn (): bool => $this->client->ping());
            return 'async php-mysql';
        } catch (MysqlError $e) {
            throw self::toPdoException($e);
        }
    }

    private function queryServerVersion(): string
    {
        if ($this->serverVersion !== null) {
            return $this->serverVersion;
        }
        $rows = $this->runQuery('SELECT VERSION() AS v')->rows;
        $version = (string) ($rows[0]['v'] ?? '');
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

    private function currentTxConnection(): ?MysqlConnection
    {
        $fiber = Fiber::getCurrent();
        $guard = $fiber !== null ? ($this->fiberTransactions[$fiber] ?? null) : $this->rootTransaction;
        return $guard?->connection();
    }

    private function takeTxConnection(): ?MysqlConnection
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

    private static function makeTxGuard(MysqlConnection $conn, MysqlPool $pool): object
    {
        return new class($conn, $pool) {
            private ?MysqlConnection $conn;

            public function __construct(MysqlConnection $conn, private readonly MysqlPool $pool)
            {
                $this->conn = $conn;
            }

            public function connection(): ?MysqlConnection
            {
                return $this->conn;
            }

            public function detach(): ?MysqlConnection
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
                    // Abandoned transaction: close dirty connection and return the pool slot.
                    $c->close();
                    $this->pool->release($c);
                }
            }
        };
    }

    private function recordInsertId(int $id): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber !== null) {
            $this->fiberInsertIds[$fiber] = $id;
            FiberDatabaseState::track($fiber, $this);
        } else {
            $this->rootInsertId = $id;
        }
    }

    private static function toPdoException(MysqlError $e): PDOException
    {
        $pdoEx = new PDOException($e->getMessage(), $e->getCode(), $e);
        if ($e instanceof QueryError) {
            $pdoEx->errorInfo = [$e->sqlState, $e->errorCode, $e->getMessage()];
        } else {
            $pdoEx->errorInfo = ['HY000', 2006, $e->getMessage()];
        }
        return $pdoEx;
    }
}
