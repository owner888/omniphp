<?php

declare(strict_types=1);

namespace OmniPHP\Database\Postgres;

/**
 * Immutable configuration for non-blocking libpq PostgreSQL connections.
 */
final readonly class PostgresConfig
{
    public function __construct(
        public string $host = '127.0.0.1',
        public int $port = 5432,
        public string $user = 'postgres',
        public string $password = '',
        public string $database = 'postgres',
        public string $schema = 'public',
        public string $sslMode = 'prefer',
        public string $applicationName = 'omniphp',
        public ?string $timezone = null,
        public float $connectTimeout = 5.0,
        public float $queryTimeout = 30.0,
        public int $poolSize = 16,
        public float $idleTimeout = 60.0,
    ) {}

    /** @param array<string, mixed> $config */
    public static function fromArray(array $config): self
    {
        $host = (string) ($config['host'] ?? '127.0.0.1');
        if ($host === 'localhost') {
            $host = '127.0.0.1';
        }

        $defaultUser = function_exists('get_current_user') ? get_current_user() : 'postgres';
        $user = (string) ($config['username'] ?? $config['user'] ?? ($defaultUser !== '' ? $defaultUser : 'postgres'));
        $tz = isset($config['timezone']) && is_string($config['timezone']) && $config['timezone'] !== ''
            ? $config['timezone']
            : null;

        return new self(
            host: $host,
            port: (int) ($config['port'] ?? 5432),
            user: $user,
            password: (string) ($config['password'] ?? ''),
            database: (string) ($config['database'] ?? 'postgres'),
            schema: (string) ($config['schema'] ?? 'public'),
            sslMode: (string) ($config['sslmode'] ?? $config['ssl_mode'] ?? 'prefer'),
            applicationName: (string) ($config['application_name'] ?? 'omniphp'),
            timezone: $tz,
            connectTimeout: max(0.5, (float) ($config['connect_timeout'] ?? $config['timeout'] ?? 5.0)),
            queryTimeout: max(0.5, (float) ($config['query_timeout'] ?? $config['read_timeout'] ?? 30.0)),
            poolSize: max(1, (int) ($config['pool_size'] ?? 16)),
            idleTimeout: max(1.0, (float) ($config['idle_timeout'] ?? 60.0)),
        );
    }

    /**
     * Build a libpq key=value connection string with safely escaped values.
     */
    public function toConnInfo(): string
    {
        $parts = [
            'host=' . self::quoteValue($this->host),
            'port=' . $this->port,
            'dbname=' . self::quoteValue($this->database),
            'user=' . self::quoteValue($this->user),
            'sslmode=' . self::quoteValue($this->sslMode),
            'application_name=' . self::quoteValue($this->applicationName),
            'connect_timeout=' . max(1, (int) ceil($this->connectTimeout)),
        ];

        if ($this->password !== '') {
            $parts[] = 'password=' . self::quoteValue($this->password);
        }

        return implode(' ', $parts);
    }

    private static function quoteValue(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }
}
