<?php

declare(strict_types=1);

namespace OmniPHP\Database;

use Owner888\Mysql\Result;
use PDO;
use PDOStatement;

/**
 * PDOStatement subclass backed by an asynchronous owner888/php-mysql Result.
 *
 * Supports positional (`?`) and named (`:param`) parameters, bindValue/bindParam,
 * and standard PDO fetch modes (ASSOC, NUM, BOTH, COLUMN, OBJ, KEY_PAIR).
 */
class AsyncMysqlStatement extends PDOStatement
{
    private ?Result $result = null;
    private int $cursor = 0;
    private int $defaultFetchMode = PDO::FETCH_ASSOC;
    /** @var array<int|string, mixed> */
    private array $boundParams = [];

    public function __construct(
        private readonly AsyncMysqlPdo $pdo,
        private readonly string $sql,
    ) {
    }

    #[\Override]
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->boundParams[$param] = match ($type) {
            PDO::PARAM_NULL => null,
            PDO::PARAM_INT => $value === null ? null : (int) $value,
            PDO::PARAM_BOOL => $value === null ? null : (bool) $value,
            default => $value,
        };
        return true;
    }

    #[\Override]
    public function bindParam(
        string|int $param,
        mixed &$var,
        int $type = PDO::PARAM_STR,
        ?int $maxLength = null,
        mixed $driverOptions = null,
    ): bool {
        $this->boundParams[$param] = &$var;
        return true;
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        $input = $params ?? $this->boundParams;
        [$sql, $positional] = self::normalizeParameters($this->sql, $input);

        if ($positional !== [] && self::requiresEmulatedPrepare($sql)) {
            $sql = $this->interpolateParameters($sql, $positional);
            $positional = [];
        }

        $this->result = $this->pdo->runQuery($sql, $positional);
        $this->cursor = 0;
        return true;
    }

    #[\Override]
    public function setFetchMode(int $mode, mixed ...$args): true
    {
        $this->defaultFetchMode = $mode;
        return true;
    }

    #[\Override]
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($this->result === null) {
            return false;
        }
        $rows = $this->result->rows;
        if (!isset($rows[$this->cursor])) {
            return false;
        }
        $row = $rows[$this->cursor++];
        $effectiveMode = $mode === PDO::FETCH_DEFAULT ? $this->defaultFetchMode : $mode;

        return self::formatRow($row, $effectiveMode);
    }

    #[\Override]
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($this->result === null) {
            return [];
        }
        $rows = array_slice($this->result->rows, $this->cursor);
        $this->cursor = count($this->result->rows);

        $effectiveMode = $mode === PDO::FETCH_DEFAULT ? $this->defaultFetchMode : $mode;

        if ($effectiveMode === PDO::FETCH_COLUMN) {
            $colIndex = isset($args[0]) ? (int) $args[0] : 0;
            $out = [];
            foreach ($rows as $row) {
                $vals = array_values($row);
                $out[] = $vals[$colIndex] ?? null;
            }
            return $out;
        }

        if ($effectiveMode === PDO::FETCH_KEY_PAIR) {
            $out = [];
            foreach ($rows as $row) {
                $vals = array_values($row);
                $out[$vals[0] ?? ''] = $vals[1] ?? null;
            }
            return $out;
        }

        return array_map(static fn (array $r): mixed => self::formatRow($r, $effectiveMode), $rows);
    }

    #[\Override]
    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch(PDO::FETCH_NUM);
        if (!is_array($row)) {
            return false;
        }
        return array_key_exists($column, $row) ? $row[$column] : false;
    }

    #[\Override]
    public function rowCount(): int
    {
        return $this->result?->affectedRows ?? 0;
    }

    #[\Override]
    public function columnCount(): int
    {
        return $this->result !== null ? count($this->result->columnNames) : 0;
    }

    #[\Override]
    public function closeCursor(): bool
    {
        $this->cursor = $this->result !== null ? count($this->result->rows) : 0;
        return true;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function formatRow(array $row, int $mode): mixed
    {
        return match ($mode) {
            PDO::FETCH_NUM => array_values($row),
            PDO::FETCH_BOTH => array_merge($row, array_values($row)),
            PDO::FETCH_OBJ => (object) $row,
            PDO::FETCH_COLUMN => array_values($row)[0] ?? null,
            default => $row, // PDO::FETCH_ASSOC
        };
    }

    /**
     * Convert PDO positional (1-based or 0-based) or named (`:foo`) parameters into MySQL
     * `?` placeholders + 0-based positional list while respecting SQL string literals.
     *
     * @param array<int|string, mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    private static function normalizeParameters(string $sql, array $params): array
    {
        if ($params === []) {
            return [$sql, []];
        }

        $isNamed = false;
        foreach (array_keys($params) as $k) {
            if (is_string($k)) {
                $isNamed = true;
                break;
            }
        }

        if (!$isNamed) {
            ksort($params);
            return [$sql, array_values($params)];
        }

        $map = [];
        foreach ($params as $k => $v) {
            $name = ltrim((string) $k, ':');
            $map[$name] = $v;
        }

        $positional = [];
        $out = '';
        $len = strlen($sql);
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($inQuote !== null) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[++$i];
                } elseif ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $inQuote = $ch;
                $out .= $ch;
                continue;
            }

            if ($ch === ':' && $i + 1 < $len && preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', substr($sql, $i + 1), $m) === 1) {
                $name = $m[0];
                if (array_key_exists($name, $map)) {
                    $out .= '?';
                    $positional[] = $map[$name];
                    $i += strlen($name);
                    continue;
                }
            }

            $out .= $ch;
        }

        if ($positional === [] && str_contains($sql, '?')) {
            return [$sql, array_values($params)];
        }

        return [$out, $positional];
    }

    /**
     * MySQL server-side prepared statements (COM_STMT_PREPARE) reject `?` placeholders in
     * SHOW / DDL / session statements (e.g. `SHOW TABLES LIKE ?`), which pdo_mysql allows
     * via client-side emulated prepares.
     */
    private static function requiresEmulatedPrepare(string $sql): bool
    {
        return preg_match('/^\s*(SHOW|USE|SET|CREATE|ALTER|DROP|TRUNCATE|RENAME|DESCRIBE|DESC)\b/i', $sql) === 1;
    }

    /**
     * Safely interpolate positional `?` placeholders outside SQL string literals.
     *
     * @param list<mixed> $params
     */
    private function interpolateParameters(string $sql, array $params): string
    {
        $out = '';
        $len = strlen($sql);
        $inQuote = null;
        $paramIdx = 0;
        $paramCount = count($params);

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($inQuote !== null) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[++$i];
                } elseif ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $inQuote = $ch;
                $out .= $ch;
                continue;
            }

            if ($ch === '?' && $paramIdx < $paramCount) {
                $val = $params[$paramIdx++];
                $out .= match (true) {
                    $val === null => 'NULL',
                    is_bool($val) => $val ? '1' : '0',
                    is_int($val), is_float($val) => (string) $val,
                    default => (string) $this->pdo->quote((string) $val),
                };
                continue;
            }

            $out .= $ch;
        }

        return $out;
    }
}
