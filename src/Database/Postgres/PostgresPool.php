<?php

declare(strict_types=1);

namespace OmniPHP\Database\Postgres;

use Owner888\Async\AbortSignal;
use Owner888\Async\Deferred;
use PDOException;

/**
 * Bounded, Fiber-cooperative PostgreSQL connection pool.
 *
 * Mirrors owner888/php-mysql's Pool semantics:
 * - Lazy connection creation up to $config->poolSize
 * - FIFO Deferred waiter queue when all slots are checked out
 * - Automatic eviction of dead, dirty (in-transaction), or idle-expired connections
 */
final class PostgresPool
{
    /** @var list<PostgresConnection> */
    private array $idle = [];
    /** @var list<Deferred<PostgresConnection|null>> */
    private array $waiters = [];
    private int $activeCount = 0;
    private bool $closed = false;

    public function __construct(
        private readonly PostgresConfig $config,
    ) {}

    public function config(): PostgresConfig
    {
        return $this->config;
    }

    public function acquire(?AbortSignal $signal = null, ?float $now = null): PostgresConnection
    {
        while (true) {
            if ($this->closed) {
                $e = new PDOException('PostgreSQL connection pool is closed');
                $e->errorInfo = ['08006', 7, $e->getMessage()];
                throw $e;
            }

            if ($this->idle !== []) {
                $checkNow = $now ?? microtime(true);
                while ($this->idle !== []) {
                    $conn = array_pop($this->idle);
                    if ($conn->isClosed()) {
                        $this->activeCount = max(0, $this->activeCount - 1);
                        continue;
                    }
                    $idleSeconds = $checkNow - $conn->lastUsedAt();
                    // Recently released (<1s) connections were already verified idle by release();
                    // skip redundant pg_connection_status + pg_transaction_status C calls on hot paths.
                    if ($idleSeconds < 1.0) {
                        return $conn;
                    }
                    if ($idleSeconds > $this->config->idleTimeout || !$conn->isIdle()) {
                        $conn->close();
                        $this->activeCount = max(0, $this->activeCount - 1);
                        continue;
                    }
                    return $conn;
                }
            }

            if ($this->activeCount < $this->config->poolSize) {
                $this->activeCount++;
                try {
                    return PostgresConnection::connect($this->config, $signal);
                } catch (\Throwable $e) {
                    $this->activeCount = max(0, $this->activeCount - 1);
                    $this->wakeNextWaiter();
                    throw $e;
                }
            }

            // Wait cooperatively for either a handed-off idle connection or a freed slot (null)
            $deferred = new Deferred();
            $this->waiters[] = $deferred;

            $abortOff = null;
            if ($signal !== null) {
                $abortOff = $signal->onAbort(static function () use ($deferred): void {
                    if (!$deferred->isComplete()) {
                        $e = new PDOException('Aborted while waiting for PostgreSQL pool slot');
                        $e->errorInfo = ['57014', 7, $e->getMessage()];
                        $deferred->error($e);
                    }
                });
            }

            try {
                $handedOff = $deferred->future->await();
            } finally {
                if ($abortOff !== null) {
                    $abortOff();
                }
            }

            if ($handedOff instanceof PostgresConnection) {
                if ($handedOff->isIdle()) {
                    return $handedOff;
                }
                $handedOff->close();
                $this->activeCount = max(0, $this->activeCount - 1);
            }
        }
    }

    public function release(PostgresConnection $conn, bool $trustKnownIdle = false): void
    {
        if ($this->closed || (!($trustKnownIdle && $conn->isKnownIdle()) && !$conn->isIdle())) {
            $conn->close();
            $this->activeCount = max(0, $this->activeCount - 1);
            $this->wakeNextWaiter();
            return;
        }

        while ($this->waiters !== []) {
            $waiter = array_shift($this->waiters);
            if (!$waiter->isComplete()) {
                $waiter->complete($conn);
                return;
            }
        }

        $this->idle[] = $conn;
    }

    /**
     * Execute $fn with a checked-out connection and always release it afterward.
     *
     * @template T
     * @param callable(PostgresConnection): T $fn
     * @return T
     */
    public function withConnection(callable $fn, ?AbortSignal $signal = null): mixed
    {
        $conn = $this->acquire($signal);
        try {
            return $fn($conn);
        } finally {
            $this->release($conn);
        }
    }

    public function activeCount(): int
    {
        return $this->activeCount;
    }

    public function idleCount(): int
    {
        return count($this->idle);
    }

    public function close(): void
    {
        $this->closed = true;
        foreach ($this->idle as $conn) {
            $conn->close();
        }
        $this->idle = [];
        $this->activeCount = 0;

        while ($this->waiters !== []) {
            $waiter = array_shift($this->waiters);
            if (!$waiter->isComplete()) {
                $e = new PDOException('PostgreSQL connection pool closed');
                $e->errorInfo = ['08006', 7, $e->getMessage()];
                $waiter->error($e);
            }
        }
    }

    private function wakeNextWaiter(): void
    {
        if ($this->closed) {
            return;
        }
        while ($this->waiters !== []) {
            $waiter = array_shift($this->waiters);
            if (!$waiter->isComplete()) {
                $waiter->complete(null);
                return;
            }
        }
    }
}
