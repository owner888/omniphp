<?php

declare(strict_types=1);

namespace OmniPHP\Database\Postgres;

/**
 * Immutable result set returned by {@see PostgresConnection::query()}.
 */
final readonly class PostgresResult
{
    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $columns
     */
    public function __construct(
        public array $rows = [],
        public int $affectedRows = 0,
        public ?string $lastInsertId = null,
        public array $columns = [],
    ) {}
}
