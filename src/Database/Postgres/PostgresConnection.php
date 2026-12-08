<?php

declare(strict_types=1);

namespace OmniPHP\Database\Postgres;

use Owner888\Async\AbortSignal;
use Owner888\Async\Deferred;
use Owner888\Async\Loop;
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
    ): PostgresResult {
        $handle = $this->requireOpenHandle();
        $socket = $this->socket;
        if (!is_resource($socket)) {
            $this->close();
            throw self::makePdoException('08006', 'PostgreSQL socket is closed');
        }

        $effectiveTimeout = $timeout ?? $this->config->queryTimeout;
        $deadline = microtime(true) + $effectiveTimeout;

        // Drain any stale results before dispatching a new query
        while (@pg_get_result($handle) !== false) {
            // discard
        }

        if ($params === []) {
            $sent = @pg_send_query($handle, $sql);
        } else {
            $encoded = $this->encodeParams($handle, $params, $paramTypes);
            $sent = @pg_send_query_params($handle, $sql, $encoded);
        }

        if (!$sent) {
            $err = @pg_last_error($handle) ?: 'Failed to send PostgreSQL query';
            if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                $this->close();
            }
            throw self::makePdoException('08006', $err);
        }

        // Wait until the backend finishes sending the full response without blocking the event loop
        try {
            while (pg_connection_busy($handle)) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    $this->cancelAndDrain($handle);
                    throw self::makePdoException('57014', "PostgreSQL query timed out after {$effectiveTimeout}s");
                }

                self::waitSocket($socket, false, $remaining, $signal);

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
            // Cancelled via AbortSignal or loop interruption
            $this->cancelAndDrain($handle);
            throw self::makePdoException('57014', 'PostgreSQL query canceled: ' . $e->getMessage(), $e);
        }

        // Collect all results (libpq requires draining pg_get_result until false)
        $results = [];
        while (($res = @pg_get_result($handle)) instanceof PgResult) {
            $results[] = $res;
        }

        $this->lastUsedAt = microtime(true);

        if ($results === []) {
            if (pg_connection_status($handle) !== PGSQL_CONNECTION_OK) {
                $err = @pg_last_error($handle) ?: 'Lost connection to PostgreSQL server';
                $this->close();
                throw self::makePdoException('08006', $err);
            }
            return new PostgresResult();
        }

        // Inspect errors first across all result frames; keep the last successful frame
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

        if (!$lastSuccess instanceof PgResult) {
            return new PostgresResult();
        }

        return self::decodeResult($lastSuccess);
    }

    public function beginTransaction(): void
    {
        $this->query('BEGIN');
    }

    public function commit(): void
    {
        $this->query('COMMIT');
    }

    public function rollback(): void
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

    public function isAlive(): bool
    {
        if ($this->closed || !$this->handle instanceof PgHandle || !is_resource($this->socket)) {
            return false;
        }
        return @pg_connection_status($this->handle) === PGSQL_CONNECTION_OK;
    }

    public function isIdle(): bool
    {
        if (!$this->isAlive() || !$this->handle instanceof PgHandle) {
            return false;
        }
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

    private static function decodeResult(PgResult $res): PostgresResult
    {
        $numFields = pg_num_fields($res);
        $affected = pg_affected_rows($res);

        if ($numFields === 0) {
            return new PostgresResult([], $affected, null, []);
        }

        $columns = [];
        $types = [];
        for ($i = 0; $i < $numFields; $i++) {
            $columns[$i] = (string) pg_field_name($res, $i);
            $types[$i] = (string) pg_field_type($res, $i);
        }

        $numRows = pg_num_rows($res);
        $rows = [];
        for ($r = 0; $r < $numRows; $r++) {
            $rawRow = pg_fetch_row($res, $r);
            if (!is_array($rawRow)) {
                continue;
            }
            $assoc = [];
            for ($i = 0; $i < $numFields; $i++) {
                $val = $rawRow[$i];
                $assoc[$columns[$i]] = self::castPgValue($val, $types[$i]);
            }
            $rows[] = $assoc;
        }

        // Capture RETURNING id (single-row INSERT ... RETURNING id or single scalar column)
        $lastInsertId = null;
        if ($numRows > 0 && $rows !== []) {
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
