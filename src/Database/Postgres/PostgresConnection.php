<?php

declare(strict_types=1);

namespace OmniPHP\Database\Postgres;

use Fiber;
use Owner888\Async\AbortSignal;
use Owner888\Async\AsyncError;
use Owner888\Async\Deferred;
use Owner888\Async\Loop;
use Owner888\Async\Scheduler;
use PDO;
use PDOException;
use PgSql\Connection as PgHandle;
use PgSql\Result as PgResult;

/**
 * Single non-blocking PostgreSQL connection backed by ext-pgsql (libpq async API)
 * and scheduled cooperatively on {@see Loop}.
 *
 * One physical connection runs at most one query at a time; concurrent Fibers share
 * connections via {@see PostgresPool}, while active transactions pin one connection
 * exclusively to the owning Fiber.
 */
final class PostgresConnection
{
    private ?PgHandle $handle;
    /** @var resource|null */
    private mixed $socket;
    private float $lastUsedAt;
    private bool $closed = false;
    private bool $dirty = false;
    private bool $knownIdle = false;
    /** @var array<string, string> Per-connection libpq prepared statement cache (sql => stmtName) */
    private array $preparedStatements = [];
    /** @var array<string, array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>, 4: list<string>, 5: int, 6: int, 7: string, 8: string}> Cached column names, type-split cast lists, field count, cast mode, and unrolled int column names */
    private array $stmtMeta = [];
    private int $stmtSeq = 0;
    private const int MAX_PREPARED_STATEMENTS = 128;

    /** Persistent libpq socket read watcher + reusable timeout timer (zero kevent/timer churn per query) */
    private ?string $readWatcher = null;
    private ?Scheduler $readWatcherLoop = null;
    private bool $readLoopIsNative = false;
    private ?Fiber $readFiber = null;
    private ?string $readTimer = null;
    private float $readTimerAt = 0.0;
    private float $readDeadline = 0.0;

    /**
     * @param resource $socket
     */
    private function __construct(
        PgHandle $handle,
        mixed $socket,
        private readonly PostgresConfig $config,
    ) {
        $this->handle = $handle;
        $this->socket = $socket;
        $this->lastUsedAt = microtime(true);
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Establish a new non-blocking libpq connection cooperatively on the event loop.
     */
    public static function connect(PostgresConfig $config, ?AbortSignal $signal = null): self
    {
        if (!extension_loaded('pgsql')) {
            throw self::makePdoException('08001', 'PHP extension ext-pgsql is required for PostgreSQL driver');
        }

        $connInfo = $config->toConnInfo();
        $handle = @pg_connect($connInfo, PGSQL_CONNECT_ASYNC | PGSQL_CONNECT_FORCE_NEW);
        if (!$handle instanceof PgHandle) {
            throw self::makePdoException('08006', "Failed to initiate PostgreSQL connection to {$config->host}:{$config->port}/{$config->database}");
        }

        $socket = @pg_socket($handle);
        if (!is_resource($socket)) {
            @pg_close($handle);
            throw self::makePdoException('08006', "Failed to obtain libpq socket for {$config->host}:{$config->port}");
        }
        stream_set_blocking($socket, false);

        $deadline = microtime(true) + $config->connectTimeout;
        try {
            $poll = pg_connect_poll($handle);
            while ($poll === PGSQL_POLLING_READING || $poll === PGSQL_POLLING_WRITING) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    throw self::makePdoException('08006', "PostgreSQL connection timed out after {$config->connectTimeout}s");
                }
                self::waitSocket($socket, $poll === PGSQL_POLLING_WRITING, $remaining, $signal);
                $poll = pg_connect_poll($handle);
            }

            if ($poll !== PGSQL_POLLING_OK || pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                $err = @pg_last_error($handle) ?: 'PostgreSQL connection handshake failed';
                throw self::makePdoException('08006', $err);
            }
        } catch (\Throwable $e) {
            @pg_close($handle);
            if ($e instanceof PDOException) {
                throw $e;
            }
            throw self::makePdoException('08006', $e->getMessage(), $e);
        }

        $conn = new self($handle, $socket, $config);

        // Configure session encoding / search_path / timezone cleanly
        try {
            $setupStmts = ["SET client_encoding TO 'UTF8'"];
            if ($config->schema !== '' && $config->schema !== 'public') {
                $schemas = array_filter(array_map('trim', explode(',', $config->schema)), static fn (string $s): bool => $s !== '');
                if ($schemas !== []) {
                    $quoted = implode(', ', array_map(
                        static fn (string $s): string => '"' . str_replace('"', '""', $s) . '"',
                        $schemas,
                    ));
                    $setupStmts[] = "SET search_path TO {$quoted}";
                }
            }
            if ($config->timezone !== null) {
                $tz = str_replace("'", "''", $config->timezone);
                $setupStmts[] = "SET TIME ZONE '{$tz}'";
            }
            $conn->query(implode('; ', $setupStmts), [], $config->connectTimeout, $signal);
        } catch (\Throwable $e) {
            $conn->close();
            if ($e instanceof PDOException) {
                throw $e;
            }
            throw self::makePdoException('08006', $e->getMessage(), $e);
        }

        return $conn;
    }

    /**
     * Ultra-fast single-row SELECT query for QueryBuilder::first() — skips pg_num_rows,
     * skips pg_num_fields on stmtMeta hit, skips PostgresResult and [$row] wrapper allocations.
     *
     * @param list<mixed> $params
     * @param array<int, int> $paramTypes
     * @return ?array<string, mixed>
     */
    public function queryFirstRow(
        string $sql,
        array $params = [],
        ?float $timeout = null,
        ?AbortSignal $signal = null,
        array $paramTypes = [],
        ?float $now = null,
    ): ?array {
        $handle = $this->handle;
        if ($this->closed || !$handle instanceof PgHandle) {
            throw self::makePdoException('08006', 'PostgreSQL connection is closed');
        }
        $socket = $this->socket;
        if (!is_resource($socket)) {
            $this->close();
            throw self::makePdoException('08006', 'PostgreSQL socket is closed');
        }

        $stmtName = $this->preparedStatements[$sql] ?? null;
        if ($stmtName !== null && !$this->dirty) {
            $effectiveTimeout = $timeout ?? $this->config->queryTimeout;
            $now ??= microtime(true);
            $deadline = $now + $effectiveTimeout;
            if ($params === []) {
                $encoded = [];
            } elseif ($paramTypes === [] && count($params) === 1 && (is_int($params[0]) || is_string($params[0]) || is_float($params[0]))) {
                $encoded = [(string) $params[0]];
            } else {
                $encoded = $this->encodeParams($handle, $params, $paramTypes);
            }

            $this->knownIdle = false;
            $this->dirty = true;
            if (!@pg_send_execute($handle, $stmtName, $encoded)) {
                $err = @pg_last_error($handle) ?: 'Failed to execute prepared PostgreSQL statement';
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $this->close();
                }
                throw self::makePdoException('08006', $err);
            }
            $this->waitUntilReady($handle, $socket, $deadline, $effectiveTimeout, $signal, true);
            $res = @pg_get_result($handle);
            while (@pg_get_result($handle) !== false) {
                // drain trailing frames
            }
            $this->dirty = false;
            $this->lastUsedAt = $now;

            if (!$res instanceof PgResult) {
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $err = @pg_last_error($handle) ?: 'Lost connection to PostgreSQL server';
                    $this->close();
                    throw self::makePdoException('08006', $err);
                }
                return null;
            }

            $status = pg_result_status($res);
            if ($status === PGSQL_TUPLES_OK) {
                $this->knownIdle = true;
                return $this->decodeFirstRowOnly($res, $stmtName);
            }
            if ($status === PGSQL_COMMAND_OK) {
                $this->knownIdle = true;
                return null;
            }
            if ($status === PGSQL_FATAL_ERROR || $status === PGSQL_BAD_RESPONSE) {
                $sqlState = (string) (pg_result_error_field($res, PGSQL_DIAG_SQLSTATE) ?: 'HY000');
                if (($sqlState === '0A000' || $sqlState === '26000') && @pg_transaction_status($handle) !== PGSQL_TRANSACTION_INERROR) {
                    unset($this->preparedStatements[$sql], $this->stmtMeta[$stmtName]);
                    $rows = $this->sendUnpreparedQuery($handle, $socket, $sql, $encoded, $deadline, $effectiveTimeout, $signal, false)->rows;
                    return $rows[0] ?? null;
                }
                $primary = (string) (pg_result_error_field($res, PGSQL_DIAG_MESSAGE_PRIMARY) ?: pg_result_error($res) ?: 'PostgreSQL query error');
                $detail = pg_result_error_field($res, PGSQL_DIAG_MESSAGE_DETAIL);
                $fullMsg = "SQLSTATE[{$sqlState}]: {$primary}" . ($detail ? " ({$detail})" : '');
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $this->close();
                }
                throw self::makePdoException($sqlState, $fullMsg);
            }

            return $this->decodeFirstRowOnly($res, $stmtName);
        }

        $rows = $this->query($sql, $params, $timeout, $signal, $paramTypes, false)->rows;
        return $rows[0] ?? null;
    }

    /**
     * Fast-path SELECT query returning decoded associative rows directly without allocating PostgresResult.
     *
     * @param list<mixed> $params
     * @param array<int, int> $paramTypes
     * @return list<array<string, mixed>>
     */
    public function queryRows(
        string $sql,
        array $params = [],
        ?float $timeout = null,
        ?AbortSignal $signal = null,
        array $paramTypes = [],
        ?float $now = null,
    ): array {
        $handle = $this->handle;
        if ($this->closed || !$handle instanceof PgHandle) {
            throw self::makePdoException('08006', 'PostgreSQL connection is closed');
        }
        $socket = $this->socket;
        if (!is_resource($socket)) {
            $this->close();
            throw self::makePdoException('08006', 'PostgreSQL socket is closed');
        }

        // Ultra-fast path: already-prepared statement cache hit
        $stmtName = $this->preparedStatements[$sql] ?? null;
        if ($stmtName !== null && !$this->dirty) {
            $effectiveTimeout = $timeout ?? $this->config->queryTimeout;
            $now ??= microtime(true);
            $deadline = $now + $effectiveTimeout;
            if ($params === []) {
                $encoded = [];
            } elseif ($paramTypes === [] && count($params) === 1 && (is_int($params[0]) || is_string($params[0]) || is_float($params[0]))) {
                $encoded = [(string) $params[0]];
            } else {
                $encoded = $this->encodeParams($handle, $params, $paramTypes);
            }

            $this->knownIdle = false;
            $this->dirty = true;
            if (!@pg_send_execute($handle, $stmtName, $encoded)) {
                $err = @pg_last_error($handle) ?: 'Failed to execute prepared PostgreSQL statement';
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $this->close();
                }
                throw self::makePdoException('08006', $err);
            }
            $this->waitUntilReady($handle, $socket, $deadline, $effectiveTimeout, $signal, true);
            $res = @pg_get_result($handle);
            while (@pg_get_result($handle) !== false) {
                // drain trailing frames
            }
            $this->dirty = false;
            $this->lastUsedAt = $now;

            if (!$res instanceof PgResult) {
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $err = @pg_last_error($handle) ?: 'Lost connection to PostgreSQL server';
                    $this->close();
                    throw self::makePdoException('08006', $err);
                }
                return [];
            }

            $status = pg_result_status($res);
            if ($status === PGSQL_TUPLES_OK) {
                $this->knownIdle = true;
                return $this->decodeRowsOnly($res, $stmtName);
            }
            if ($status === PGSQL_COMMAND_OK) {
                $this->knownIdle = true;
                return [];
            }
            if ($status === PGSQL_FATAL_ERROR || $status === PGSQL_BAD_RESPONSE) {
                $sqlState = (string) (pg_result_error_field($res, PGSQL_DIAG_SQLSTATE) ?: 'HY000');
                if (($sqlState === '0A000' || $sqlState === '26000') && @pg_transaction_status($handle) !== PGSQL_TRANSACTION_INERROR) {
                    unset($this->preparedStatements[$sql], $this->stmtMeta[$stmtName]);
                    return $this->sendUnpreparedQuery($handle, $socket, $sql, $encoded, $deadline, $effectiveTimeout, $signal, false)->rows;
                }
                $primary = (string) (pg_result_error_field($res, PGSQL_DIAG_MESSAGE_PRIMARY) ?: pg_result_error($res) ?: 'PostgreSQL query error');
                $detail = pg_result_error_field($res, PGSQL_DIAG_MESSAGE_DETAIL);
                $fullMsg = "SQLSTATE[{$sqlState}]: {$primary}" . ($detail ? " ({$detail})" : '');
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $this->close();
                }
                throw self::makePdoException($sqlState, $fullMsg);
            }

            return $this->decodeRowsOnly($res, $stmtName);
        }

        return $this->query($sql, $params, $timeout, $signal, $paramTypes, false)->rows;
    }

    /**
     * Execute a query asynchronously using native PostgreSQL parameter binding ($1, $2, ...)
     * when $params is non-empty, or simple query protocol when $params is empty (allowing DDL scripts).
     *
     * @param list<mixed> $params
     * @param array<int, int> $paramTypes optional 0-based PDO::PARAM_* hints
     */
    public function query(
        string $sql,
        array $params = [],
        ?float $timeout = null,
        ?AbortSignal $signal = null,
        array $paramTypes = [],
        bool $captureInsertId = true,
    ): PostgresResult {
        $handle = $this->requireOpenHandle();
        $socket = $this->socket;
        if (!is_resource($socket)) {
            $this->close();
            throw self::makePdoException('08006', 'PostgreSQL socket is closed');
        }

        $this->knownIdle = false;
        $effectiveTimeout = $timeout ?? $this->config->queryTimeout;
        $now = microtime(true);
        $deadline = $now + $effectiveTimeout;

        // Only drain stale results if a previous command exited abnormally
        if ($this->dirty) {
            while (@pg_get_result($handle) !== false) {
                // discard
            }
            $this->dirty = false;
        }

        // Use per-connection libpq prepared statements for single-statement parameterized or SELECT queries
        // so PostgreSQL skips SQL parse/analyze/plan on repeated executions (matching pgx / tokio-postgres).
        $encoded = $params === [] ? [] : $this->encodeParams($handle, $params, $paramTypes);
        $stmtName = $this->preparedStatements[$sql] ?? null;

        if ($stmtName === null) {
            $canPrepare = !str_contains($sql, ';')
                && ($params !== [] || strncasecmp(ltrim($sql), 'SELECT ', 7) === 0);
            if ($canPrepare && count($this->preparedStatements) < self::MAX_PREPARED_STATEMENTS) {
                $candidate = 'omni_s' . (++$this->stmtSeq);
                $this->dirty = true;
                if (!@pg_send_prepare($handle, $candidate, $sql)) {
                    $err = @pg_last_error($handle) ?: 'Failed to prepare PostgreSQL statement';
                    if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                        $this->close();
                    }
                    throw self::makePdoException('08006', $err);
                }
                $prepResults = $this->awaitResults($handle, $socket, $deadline, $effectiveTimeout, $signal);
                $this->dirty = false;
                $this->assertNoResultErrors($handle, $prepResults);
                $this->preparedStatements[$sql] = $candidate;
                $stmtName = $candidate;
            }
        }

        if ($stmtName !== null) {
            $this->dirty = true;
            if (!@pg_send_execute($handle, $stmtName, $encoded)) {
                $err = @pg_last_error($handle) ?: 'Failed to execute prepared PostgreSQL statement';
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $this->close();
                }
                throw self::makePdoException('08006', $err);
            }
            $this->waitUntilReady($handle, $socket, $deadline, $effectiveTimeout, $signal, true);
            $res = @pg_get_result($handle);
            while (@pg_get_result($handle) !== false) {
                // drain any trailing frames
            }
            $this->dirty = false;
            $this->lastUsedAt = $now;

            if (!$res instanceof PgResult) {
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $err = @pg_last_error($handle) ?: 'Lost connection to PostgreSQL server';
                    $this->close();
                    throw self::makePdoException('08006', $err);
                }
                return new PostgresResult();
            }

            $status = pg_result_status($res);
            if ($status === PGSQL_TUPLES_OK || $status === PGSQL_COMMAND_OK) {
                return $this->decodeResult($res, $stmtName, $captureInsertId);
            }

            if ($status === PGSQL_FATAL_ERROR || $status === PGSQL_BAD_RESPONSE) {
                $sqlState = (string) (pg_result_error_field($res, PGSQL_DIAG_SQLSTATE) ?: 'HY000');
                if (($sqlState === '0A000' || $sqlState === '26000') && @pg_transaction_status($handle) !== PGSQL_TRANSACTION_INERROR) {
                    unset($this->preparedStatements[$sql], $this->stmtMeta[$stmtName]);
                    return $this->sendUnpreparedQuery($handle, $socket, $sql, $encoded, $deadline, $effectiveTimeout, $signal, $captureInsertId);
                }
                $primary = (string) (pg_result_error_field($res, PGSQL_DIAG_MESSAGE_PRIMARY) ?: pg_result_error($res) ?: 'PostgreSQL query error');
                $detail = pg_result_error_field($res, PGSQL_DIAG_MESSAGE_DETAIL);
                $fullMsg = "SQLSTATE[{$sqlState}]: {$primary}" . ($detail ? " ({$detail})" : '');
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $this->close();
                }
                throw self::makePdoException($sqlState, $fullMsg);
            }

            return $this->decodeResult($res, $stmtName, $captureInsertId);
        }

        return $this->sendUnpreparedQuery($handle, $socket, $sql, $encoded, $deadline, $effectiveTimeout, $signal, $captureInsertId);
    }

    /**
     * @param resource $socket
     * @param list<string|null> $encoded
     */
    private function sendUnpreparedQuery(
        PgHandle $handle,
        mixed $socket,
        string $sql,
        array $encoded,
        float $deadline,
        float $effectiveTimeout,
        ?AbortSignal $signal,
        bool $captureInsertId = true,
    ): PostgresResult {
        $this->dirty = true;
        $sent = $encoded === []
            ? @pg_send_query($handle, $sql)
            : @pg_send_query_params($handle, $sql, $encoded);

        if (!$sent) {
            $err = @pg_last_error($handle) ?: 'Failed to send PostgreSQL query';
            if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                $this->close();
            }
            throw self::makePdoException('08006', $err);
        }

        $results = $this->awaitResults($handle, $socket, $deadline, $effectiveTimeout, $signal);
        $this->dirty = false;
        $this->lastUsedAt = microtime(true);

        $lastSuccess = $this->assertNoResultErrors($handle, $results);
        return $lastSuccess instanceof PgResult ? $this->decodeResult($lastSuccess, null, $captureInsertId) : new PostgresResult();
    }

    /**
     * Suspend cooperatively until the libpq connection is no longer busy.
     *
     * @param resource $socket
     */
    private function waitUntilReady(
        PgHandle $handle,
        mixed $socket,
        float $deadline,
        float $effectiveTimeout,
        ?AbortSignal $signal,
        bool $knownBusy = false,
    ): void {
        try {
            $firstWait = true;
            if ($knownBusy) {
                do {
                    if ($firstWait) {
                        $firstWait = false;
                        $remaining = $effectiveTimeout;
                    } else {
                        $remaining = $deadline - microtime(true);
                    }
                    if ($remaining <= 0.0) {
                        $this->cancelAndDrain($handle);
                        throw self::makePdoException('57014', "PostgreSQL query timed out after {$effectiveTimeout}s");
                    }

                    if ($signal === null) {
                        $this->awaitReadableFast($remaining, $deadline);
                    } else {
                        self::waitSocket($socket, false, $remaining, $signal);
                    }

                    if (!@pg_consume_input($handle)) {
                        $err = @pg_last_error($handle) ?: 'Lost connection to PostgreSQL server';
                        $this->close();
                        throw self::makePdoException('08006', $err);
                    }
                } while (pg_connection_busy($handle));
                return;
            }

            while (pg_connection_busy($handle)) {
                if ($firstWait) {
                    $firstWait = false;
                    $remaining = $effectiveTimeout;
                } else {
                    $remaining = $deadline - microtime(true);
                }
                if ($remaining <= 0.0) {
                    $this->cancelAndDrain($handle);
                    throw self::makePdoException('57014', "PostgreSQL query timed out after {$effectiveTimeout}s");
                }

                if ($signal === null) {
                    $this->awaitReadableFast($remaining, $deadline);
                } else {
                    self::waitSocket($socket, false, $remaining, $signal);
                }

                if (!@pg_consume_input($handle)) {
                    $err = @pg_last_error($handle) ?: 'Lost connection to PostgreSQL server';
                    $this->close();
                    throw self::makePdoException('08006', $err);
                }
            }
        } catch (PDOException $e) {
            if (($e->errorInfo[0] ?? '') === '57014') {
                $this->cancelAndDrain($handle);
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->cancelAndDrain($handle);
            throw self::makePdoException('57014', 'PostgreSQL query canceled: ' . $e->getMessage(), $e);
        }
    }

    /**
     * @param resource $socket
     * @return list<PgResult>
     */
    private function awaitResults(
        PgHandle $handle,
        mixed $socket,
        float $deadline,
        float $effectiveTimeout,
        ?AbortSignal $signal,
    ): array {
        $this->waitUntilReady($handle, $socket, $deadline, $effectiveTimeout, $signal);

        $results = [];
        while (($res = @pg_get_result($handle)) instanceof PgResult) {
            $results[] = $res;
        }

        if ($results === [] && pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
            $err = @pg_last_error($handle) ?: 'Lost connection to PostgreSQL server';
            $this->close();
            throw self::makePdoException('08006', $err);
        }

        return $results;
    }

    /** @param list<PgResult> $results */
    private function shouldEvictPreparedPlan(PgHandle $handle, array $results): bool
    {
        if (@pg_transaction_status($handle) === PGSQL_TRANSACTION_INERROR) {
            return false;
        }
        foreach ($results as $res) {
            $status = pg_result_status($res);
            if ($status === PGSQL_FATAL_ERROR) {
                $sqlState = (string) pg_result_error_field($res, PGSQL_DIAG_SQLSTATE);
                if ($sqlState === '0A000' || $sqlState === '26000') {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param list<PgResult> $results */
    private function assertNoResultErrors(PgHandle $handle, array $results): ?PgResult
    {
        $lastSuccess = null;
        foreach ($results as $res) {
            $status = pg_result_status($res);
            if ($status === PGSQL_FATAL_ERROR || $status === PGSQL_BAD_RESPONSE) {
                $sqlState = (string) (pg_result_error_field($res, PGSQL_DIAG_SQLSTATE) ?: 'HY000');
                $primary = (string) (pg_result_error_field($res, PGSQL_DIAG_MESSAGE_PRIMARY) ?: pg_result_error($res) ?: 'PostgreSQL query error');
                $detail = pg_result_error_field($res, PGSQL_DIAG_MESSAGE_DETAIL);
                $fullMsg = "SQLSTATE[{$sqlState}]: {$primary}" . ($detail ? " ({$detail})" : '');
                if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                    $this->close();
                }
                throw self::makePdoException($sqlState, $fullMsg);
            }
            $lastSuccess = $res;
        }
        return $lastSuccess;
    }

    public function beginTransaction(): void
    {
        $this->query('BEGIN');
    }

    public function commit(): void
    {
        $this->query('COMMIT');
    }

    public function rollBack(): void
    {
        if (!$this->isAlive()) {
            return;
        }
        $this->query('ROLLBACK');
    }

    public function ping(): bool
    {
        if (!$this->isAlive()) {
            return false;
        }
        $this->query('SELECT 1', [], min(5.0, $this->config->connectTimeout));
        return true;
    }

    public function isClosed(): bool
    {
        return $this->closed || !$this->handle instanceof PgHandle;
    }

    public function isKnownIdle(): bool
    {
        return $this->knownIdle && !$this->closed;
    }

    public function isAlive(): bool
    {
        if ($this->closed || !$this->handle instanceof PgHandle || !is_resource($this->socket)) {
            return false;
        }
        return @pg_connection_status($this->handle) === PGSQL_CONNECTION_OK;
    }

    public function isIdle(): bool
    {
        if ($this->closed || !$this->handle instanceof PgHandle || !is_resource($this->socket)) {
            return false;
        }
        // PQtransactionStatus returns PQTRANS_UNKNOWN when the connection is not PGSQL_CONNECTION_OK
        return @pg_transaction_status($this->handle) === PGSQL_TRANSACTION_IDLE;
    }

    public function lastUsedAt(): float
    {
        return $this->lastUsedAt;
    }

    public function serverVersion(): string
    {
        if ($this->handle instanceof PgHandle && !$this->closed) {
            $ver = @pg_parameter_status($this->handle, 'server_version');
            if (is_string($ver) && $ver !== '') {
                return $ver;
            }
        }
        return '';
    }

    public function escapeLiteral(string $value): string
    {
        if ($this->handle instanceof PgHandle && !$this->closed) {
            $escaped = @pg_escape_literal($this->handle, $value);
            if (is_string($escaped)) {
                return $escaped;
            }
        }
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->knownIdle = false;
        $this->preparedStatements = [];
        $this->stmtMeta = [];
        if ($this->readWatcher !== null && $this->readWatcherLoop !== null) {
            $this->readWatcherLoop->cancel($this->readWatcher);
            $this->readWatcher = null;
        }
        if ($this->readTimer !== null && $this->readWatcherLoop !== null) {
            $this->readWatcherLoop->cancel($this->readTimer);
            $this->readTimer = null;
            $this->readTimerAt = 0.0;
        }
        $this->readWatcherLoop = null;
        $waiter = $this->readFiber;
        $this->readFiber = null;
        $this->readDeadline = 0.0;
        if ($waiter !== null && $waiter->isSuspended()) {
            $waiter->throw(self::makePdoException('08006', 'PostgreSQL connection closed'));
        }
        $handle = $this->handle;
        $this->handle = null;
        $this->socket = null;
        if ($handle instanceof PgHandle) {
            @pg_close($handle);
        }
    }

    private function requireOpenHandle(): PgHandle
    {
        if ($this->closed || !$this->handle instanceof PgHandle) {
            throw self::makePdoException('08006', 'PostgreSQL connection is closed');
        }
        return $this->handle;
    }

    /**
     * @param list<mixed> $params
     * @param array<int, int> $paramTypes
     * @return list<string|null>
     */
    private function encodeParams(PgHandle $handle, array $params, array $paramTypes): array
    {
        $encoded = [];
        if ($paramTypes === []) {
            foreach ($params as $value) {
                if (is_int($value) || is_string($value) || is_float($value)) {
                    $encoded[] = (string) $value;
                } elseif ($value === null) {
                    $encoded[] = null;
                } elseif (is_bool($value)) {
                    $encoded[] = $value ? 't' : 'f';
                } elseif (is_resource($value)) {
                    $bin = stream_get_contents($value);
                    $encoded[] = $bin === false ? null : pg_escape_bytea($handle, $bin);
                } else {
                    $encoded[] = (string) $value;
                }
            }
            return $encoded;
        }

        foreach ($params as $idx => $value) {
            $hint = $paramTypes[$idx] ?? null;

            if ($value === null || $hint === PDO::PARAM_NULL) {
                $encoded[] = null;
                continue;
            }
            if (is_resource($value)) {
                $bin = stream_get_contents($value);
                $encoded[] = $bin === false ? null : pg_escape_bytea($handle, $bin);
                continue;
            }
            if ($hint === PDO::PARAM_LOB) {
                $encoded[] = pg_escape_bytea($handle, (string) $value);
                continue;
            }
            if (is_bool($value) || $hint === PDO::PARAM_BOOL) {
                $encoded[] = $value ? 't' : 'f';
                continue;
            }
            if (is_int($value) || is_float($value)) {
                $encoded[] = (string) $value;
                continue;
            }
            $encoded[] = (string) $value;
        }
        return $encoded;
    }

    /**
     * Build and cache column metadata + precomputed cast mode for a prepared statement.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>, 4: list<string>, 5: int, 6: int, 7: string, 8: string}
     */
    private function buildStmtMeta(PgResult $res, ?string $stmtName, int $numFields): array
    {
        $columns = [];
        $intCols = [];
        $floatCols = [];
        $boolCols = [];
        $byteaCols = [];
        for ($i = 0; $i < $numFields; $i++) {
            $name = (string) pg_field_name($res, $i);
            $type = (string) pg_field_type($res, $i);
            $columns[$i] = $name;
            if ($type === 'int4' || $type === 'int8' || $type === 'int2' || $type === 'oid') {
                $intCols[] = $name;
            } elseif ($type === 'float8' || $type === 'float4') {
                $floatCols[] = $name;
            } elseif ($type === 'bool') {
                $boolCols[] = $name;
            } elseif ($type === 'bytea') {
                $byteaCols[] = $name;
            }
        }
        $intCount = count($intCols);
        if ($floatCols === [] && $boolCols === [] && $byteaCols === []) {
            $castMode = match ($intCount) {
                0 => 0,
                1 => 1,
                2 => 2,
                default => 3,
            };
        } else {
            $castMode = 4;
        }
        $meta = [$columns, $intCols, $floatCols, $boolCols, $byteaCols, $numFields, $castMode, $intCols[0] ?? '', $intCols[1] ?? ''];
        if ($stmtName !== null) {
            $this->stmtMeta[$stmtName] = $meta;
        }
        return $meta;
    }

    /**
     * Decode only the first associative row (skips pg_num_fields on cache hit and the [$row] wrapper).
     *
     * @return ?array<string, mixed>
     */
    private function decodeFirstRowOnly(PgResult $res, string $stmtName): ?array
    {
        // Explicitly seeking row 0 raises a warning on an empty result.
        if (pg_num_rows($res) === 0) {
            return null;
        }
        $row = pg_fetch_assoc($res, 0);
        if (!is_array($row)) {
            return null;
        }

        $meta = $this->stmtMeta[$stmtName] ?? null;
        if ($meta === null || count($row) !== $meta[5]) {
            $numFields = pg_num_fields($res);
            if ($numFields === 0) {
                return null;
            }
            $meta = $this->buildStmtMeta($res, $stmtName, $numFields);
        }

        $castMode = $meta[6];
        if ($castMode === 0) {
            return $row;
        }
        if ($castMode === 1) {
            $c0 = $meta[7];
            if ($row[$c0] !== null) {
                $row[$c0] = (int) $row[$c0];
            }
            return $row;
        }
        if ($castMode === 2) {
            $c0 = $meta[7];
            $c1 = $meta[8];
            if ($row[$c0] !== null) {
                $row[$c0] = (int) $row[$c0];
            }
            if ($row[$c1] !== null) {
                $row[$c1] = (int) $row[$c1];
            }
            return $row;
        }
        if ($castMode === 3) {
            foreach ($meta[1] as $c) {
                if ($row[$c] !== null) {
                    $row[$c] = (int) $row[$c];
                }
            }
            return $row;
        }

        foreach ($meta[1] as $c) {
            if ($row[$c] !== null) {
                $row[$c] = (int) $row[$c];
            }
        }
        foreach ($meta[2] as $c) {
            if ($row[$c] !== null) {
                $row[$c] = (float) $row[$c];
            }
        }
        foreach ($meta[3] as $c) {
            if ($row[$c] !== null) {
                $v = $row[$c];
                $row[$c] = $v === 't' || $v === 'true' || $v === '1';
            }
        }
        foreach ($meta[4] as $c) {
            if ($row[$c] !== null) {
                $row[$c] = pg_unescape_bytea($row[$c]);
            }
        }
        return $row;
    }

    /**
     * Decode SELECT rows directly without allocating a PostgresResult wrapper or calling pg_affected_rows().
     *
     * @return list<array<string, mixed>>
     */
    private function decodeRowsOnly(PgResult $res, string $stmtName): array
    {
        $numRows = pg_num_rows($res);
        if ($numRows === 0) {
            return [];
        }

        $numFields = pg_num_fields($res);
        if ($numFields === 0) {
            return [];
        }

        $meta = $this->stmtMeta[$stmtName] ?? null;
        if ($meta === null || $meta[5] !== $numFields) {
            $meta = $this->buildStmtMeta($res, $stmtName, $numFields);
        }

        $castMode = $meta[6];

        if ($numRows === 1) {
            $row = pg_fetch_assoc($res, 0);
            if (!is_array($row)) {
                return [];
            }
            if ($castMode === 1) {
                $c0 = $meta[7];
                if ($row[$c0] !== null) {
                    $row[$c0] = (int) $row[$c0];
                }
            } elseif ($castMode === 2) {
                $c0 = $meta[7];
                $c1 = $meta[8];
                if ($row[$c0] !== null) {
                    $row[$c0] = (int) $row[$c0];
                }
                if ($row[$c1] !== null) {
                    $row[$c1] = (int) $row[$c1];
                }
            } elseif ($castMode === 3) {
                foreach ($meta[1] as $c) {
                    if ($row[$c] !== null) {
                        $row[$c] = (int) $row[$c];
                    }
                }
            } elseif ($castMode === 4) {
                foreach ($meta[1] as $c) {
                    if ($row[$c] !== null) {
                        $row[$c] = (int) $row[$c];
                    }
                }
                foreach ($meta[2] as $c) {
                    if ($row[$c] !== null) {
                        $row[$c] = (float) $row[$c];
                    }
                }
                foreach ($meta[3] as $c) {
                    if ($row[$c] !== null) {
                        $v = $row[$c];
                        $row[$c] = $v === 't' || $v === 'true' || $v === '1';
                    }
                }
                foreach ($meta[4] as $c) {
                    if ($row[$c] !== null) {
                        $row[$c] = pg_unescape_bytea($row[$c]);
                    }
                }
            }
            return [$row];
        }

        $rows = pg_fetch_all($res, PGSQL_ASSOC);
        if (!is_array($rows)) {
            return [];
        }
        if ($castMode === 0) {
            return $rows;
        }
        if ($castMode === 1) {
            $c0 = $meta[7];
            for ($i = 0; $i < $numRows; $i++) {
                if ($rows[$i][$c0] !== null) {
                    $rows[$i][$c0] = (int) $rows[$i][$c0];
                }
            }
            return $rows;
        }
        if ($castMode === 2) {
            $c0 = $meta[7];
            $c1 = $meta[8];
            for ($i = 0; $i < $numRows; $i++) {
                if ($rows[$i][$c0] !== null) {
                    $rows[$i][$c0] = (int) $rows[$i][$c0];
                }
                if ($rows[$i][$c1] !== null) {
                    $rows[$i][$c1] = (int) $rows[$i][$c1];
                }
            }
            return $rows;
        }
        if ($castMode === 3) {
            $intCols = $meta[1];
            for ($i = 0; $i < $numRows; $i++) {
                foreach ($intCols as $c) {
                    if ($rows[$i][$c] !== null) {
                        $rows[$i][$c] = (int) $rows[$i][$c];
                    }
                }
            }
            return $rows;
        }

        [, $intCols, $floatCols, $boolCols, $byteaCols] = $meta;
        for ($i = 0; $i < $numRows; $i++) {
            foreach ($intCols as $c) {
                if ($rows[$i][$c] !== null) {
                    $rows[$i][$c] = (int) $rows[$i][$c];
                }
            }
            foreach ($floatCols as $c) {
                if ($rows[$i][$c] !== null) {
                    $rows[$i][$c] = (float) $rows[$i][$c];
                }
            }
            foreach ($boolCols as $c) {
                if ($rows[$i][$c] !== null) {
                    $v = $rows[$i][$c];
                    $rows[$i][$c] = $v === 't' || $v === 'true' || $v === '1';
                }
            }
            foreach ($byteaCols as $c) {
                if ($rows[$i][$c] !== null) {
                    $rows[$i][$c] = pg_unescape_bytea($rows[$i][$c]);
                }
            }
        }

        return $rows;
    }

    private function decodeResult(PgResult $res, ?string $stmtName = null, bool $captureInsertId = true): PostgresResult
    {
        $numFields = pg_num_fields($res);
        $affected = pg_affected_rows($res);

        if ($numFields === 0) {
            return new PostgresResult([], $affected, null, []);
        }

        $meta = $stmtName !== null ? ($this->stmtMeta[$stmtName] ?? null) : null;
        if ($meta === null || $meta[5] !== $numFields) {
            $meta = $this->buildStmtMeta($res, $stmtName, $numFields);
        }
        [$columns, $intCols, $floatCols, $boolCols, $byteaCols] = $meta;

        $numRows = pg_num_rows($res);
        if ($numRows === 0) {
            return new PostgresResult([], $affected, null, $columns);
        }

        $hasOnlyInts = $intCols !== [] && $floatCols === [] && $boolCols === [] && $byteaCols === [];
        $hasAnyCast = $intCols !== [] || $floatCols !== [] || $boolCols !== [] || $byteaCols !== [];

        if ($numRows === 1) {
            $row = pg_fetch_assoc($res, 0);
            if (!is_array($row)) {
                $rows = [];
            } else {
                if ($hasOnlyInts) {
                    foreach ($intCols as $c) {
                        if ($row[$c] !== null) {
                            $row[$c] = (int) $row[$c];
                        }
                    }
                } elseif ($hasAnyCast) {
                    foreach ($intCols as $c) {
                        if ($row[$c] !== null) {
                            $row[$c] = (int) $row[$c];
                        }
                    }
                    foreach ($floatCols as $c) {
                        if ($row[$c] !== null) {
                            $row[$c] = (float) $row[$c];
                        }
                    }
                    foreach ($boolCols as $c) {
                        if ($row[$c] !== null) {
                            $v = $row[$c];
                            $row[$c] = $v === 't' || $v === 'true' || $v === '1';
                        }
                    }
                    foreach ($byteaCols as $c) {
                        if ($row[$c] !== null) {
                            $row[$c] = pg_unescape_bytea($row[$c]);
                        }
                    }
                }
                $rows = [$row];
            }
        } else {
            $rows = pg_fetch_all($res, PGSQL_ASSOC);
            if (!is_array($rows)) {
                $rows = [];
            } elseif ($hasOnlyInts) {
                foreach ($rows as &$row) {
                    foreach ($intCols as $c) {
                        if ($row[$c] !== null) {
                            $row[$c] = (int) $row[$c];
                        }
                    }
                }
                unset($row);
            } elseif ($hasAnyCast) {
                foreach ($rows as &$row) {
                    foreach ($intCols as $c) {
                        if ($row[$c] !== null) {
                            $row[$c] = (int) $row[$c];
                        }
                    }
                    foreach ($floatCols as $c) {
                        if ($row[$c] !== null) {
                            $row[$c] = (float) $row[$c];
                        }
                    }
                    foreach ($boolCols as $c) {
                        if ($row[$c] !== null) {
                            $v = $row[$c];
                            $row[$c] = $v === 't' || $v === 'true' || $v === '1';
                        }
                    }
                    foreach ($byteaCols as $c) {
                        if ($row[$c] !== null) {
                            $row[$c] = pg_unescape_bytea($row[$c]);
                        }
                    }
                }
                unset($row);
            }
        }

        // Capture RETURNING id (only needed for INSERT ... RETURNING id or explicit direct queries)
        $lastInsertId = null;
        if ($captureInsertId && $numRows > 0 && $rows !== []) {
            $lastRow = $rows[$numRows - 1];
            if (array_key_exists('id', $lastRow) && $lastRow['id'] !== null && is_scalar($lastRow['id'])) {
                $lastInsertId = (string) $lastRow['id'];
            } elseif ($numFields === 1) {
                $only = reset($lastRow);
                if ($only !== null && is_scalar($only)) {
                    $lastInsertId = (string) $only;
                }
            }
        }

        return new PostgresResult(
            rows: $rows,
            affectedRows: $affected > 0 ? $affected : $numRows,
            lastInsertId: $lastInsertId,
            columns: $columns,
        );
    }

    private static function castPgValue(?string $value, string $pgType): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($pgType) {
            'int2', 'int4', 'int8', 'oid' => (int) $value,
            'float4', 'float8' => (float) $value,
            'bool' => $value === 't' || $value === 'true' || $value === '1',
            'bytea' => pg_unescape_bytea($value),
            default => $value,
        };
    }

    private function cancelAndDrain(PgHandle $handle): void
    {
        @pg_cancel_query($handle);
        // Close the connection rather than risk leaving an unread/aborted protocol frame in the pool
        $this->close();
    }

    /**
     * Zero-allocation persistent-watcher read suspend on the libpq socket.
     * Avoids kevent(EV_ADD/EV_DELETE) + Deferred/Future + timer churn on every query.
     */
    private function awaitReadableFast(float $timeout, float $deadline): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            throw new AsyncError('PostgresConnection::query() must run inside a coroutine');
        }

        $loop = Loop::scheduler();
        if ($this->readWatcherLoop !== $loop) {
            $this->readWatcher = null;
            $this->readTimer = null;
            $this->readTimerAt = 0.0;
            $this->readWatcherLoop = $loop;
            $this->readLoopIsNative = $loop instanceof Loop;
        }

        if ($this->readWatcher === null) {
            $this->readWatcher = $loop->onReadable($this->socket, function () use ($loop): void {
                $waiter = $this->readFiber;
                if ($waiter === null) {
                    if ($this->readWatcher !== null) {
                        $loop->cancel($this->readWatcher);
                        $this->readWatcher = null;
                    }
                    return;
                }
                $this->readFiber = null;
                $this->readDeadline = 0.0;
                if ($waiter->isSuspended()) {
                    $waiter->resume();
                }
            });
        }

        $effectiveDelay = max(0.001, $timeout);
        $this->readDeadline = $deadline;
        if ($this->readTimer === null || $deadline < $this->readTimerAt) {
            if ($this->readTimer !== null) {
                $loop->cancel($this->readTimer);
                $this->readTimer = null;
            }
            $this->armReadTimer($loop, $effectiveDelay, $deadline);
        }

        $this->readFiber = $fiber;
        if (!$this->readLoopIsNative || !$loop->watchingStalls) {
            Fiber::suspend();
            return;
        }
        /** @var Loop $loop */
        $loop->noteSuspend();
        try {
            Fiber::suspend();
        } finally {
            $this->readFiber = null;
            $this->readDeadline = 0.0;
            $loop->noteResume();
        }
    }

    private function armReadTimer(Scheduler $loop, float $delay, float $targetAt): void
    {
        $this->readTimerAt = $targetAt;
        $this->readTimer = $loop->delay($delay, function () use ($loop): void {
            $this->readTimer = null;
            $this->readTimerAt = 0.0;
            $waiter = $this->readFiber;
            if ($waiter === null || $this->readDeadline <= 0.0) {
                return;
            }
            $now = microtime(true);
            $remaining = $this->readDeadline - $now;
            if ($remaining > 0.001) {
                $this->armReadTimer($loop, $remaining, $this->readDeadline);
                return;
            }
            $this->readFiber = null;
            $this->readDeadline = 0.0;
            if ($waiter->isSuspended()) {
                $waiter->throw(self::makePdoException('57014', 'PostgreSQL I/O timed out'));
            }
        });
    }

    /**
     * Cooperatively suspend the current Fiber until $socket is readable/writable, timeout expires, or $signal aborts.
     *
     * @param resource $socket
     */
    private static function waitSocket(mixed $socket, bool $writable, float $timeout, ?AbortSignal $signal): void
    {
        if ($signal?->aborted()) {
            throw new \RuntimeException('Operation aborted');
        }

        $deferred = new Deferred();
        $scheduler = Loop::scheduler();

        $ioWatcher = $writable
            ? $scheduler->onWritable($socket, static function () use ($deferred): void {
                if (!$deferred->isComplete()) {
                    $deferred->complete(null);
                }
            })
            : $scheduler->onReadable($socket, static function () use ($deferred): void {
                if (!$deferred->isComplete()) {
                    $deferred->complete(null);
                }
            });

        $timerWatcher = $scheduler->delay(max(0.001, $timeout), static function () use ($deferred): void {
            if (!$deferred->isComplete()) {
                $deferred->error(self::makePdoException('57014', 'PostgreSQL I/O timed out'));
            }
        });

        $abortOff = null;
        if ($signal !== null) {
            $abortOff = $signal->onAbort(static function () use ($deferred): void {
                if (!$deferred->isComplete()) {
                    $deferred->error(new \RuntimeException('Operation aborted'));
                }
            });
        }

        try {
            $deferred->future->await();
        } finally {
            $scheduler->cancel($ioWatcher);
            $scheduler->cancel($timerWatcher);
            if ($abortOff !== null) {
                $abortOff();
            }
        }
    }

    private static function makePdoException(string $sqlState, string $message, ?\Throwable $previous = null): PDOException
    {
        $e = new PDOException($message, 0, $previous);
        $e->errorInfo = [$sqlState, 7, $message];
        return $e;
    }
}
