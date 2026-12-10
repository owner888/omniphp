<?php

declare(strict_types=1);

namespace OmniPHP\Database;

use OmniPHP\Database\Postgres\PostgresResult;
use PDO;
use PDOStatement;

/**
 * PDOStatement subclass backed by {@see AsyncPostgresPdo}.
 *
 * Converts PDO positional (`?`) and named (`:foo`) placeholders into native PostgreSQL
 * `$1, $2, ...` parameters while strictly preserving:
 * - Single-quoted strings (`'...'`, `''` escapes, `E'...'` backslash escapes)
 * - Double-quoted identifiers (`"..."`, `""` escapes)
 * - Dollar-quoted strings (`$$...$$`, `$tag$...$tag$`)
 * - Line (`--`) and nested block (`/* ... *\/`) SQL comments
 * - PostgreSQL casts (`::type`) and JSONB operators (`?|`, `?&`, escaped `??` -> `?`)
 */
class AsyncPostgresStatement extends PDOStatement
{
    /** @var array<int|string, mixed> */
    private array $boundParams = [];
    /** @var array<int|string, int> */
    private array $boundTypes = [];
    private ?PostgresResult $result = null;
    private int $cursor = 0;
    private int $defaultFetchMode = PDO::FETCH_ASSOC;

    /**
     * Zero-allocation O(1) cache lookup for positional `?` SQL already translated to `$1, $2, ...`.
     * Returns null on cache miss or placeholder count mismatch.
     *
     * @param array<int|string, mixed> $params
     */
    public static function lookupPositionalSql(string $sql, array $params): ?string
    {
        $cached = self::$positionalSqlCache[$sql] ?? null;
        if ($cached !== null && count($params) === $cached[1] && array_is_list($params)) {
            return $cached[0];
        }
        return null;
    }

    /** @var array<string, array{0: string, 1: int}> Bounded cache for positional `?` SQL translation */
    private static array $positionalSqlCache = [];

    public function __construct(
        private readonly AsyncPostgresPdo $pdo,
        private readonly string $sql,
    ) {}

    #[\Override]
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->boundParams[$param] = $value;
        $this->boundTypes[$param] = $type;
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
        $this->boundTypes[$param] = $type;
        return true;
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        $input = $params ?? $this->boundParams;
        $types = $params === null ? $this->boundTypes : [];
        [$pgSql, $positional, $positionalTypes] = self::translateParameters($this->sql, $input, $types);

        $this->result = $this->pdo->runQuery($pgSql, $positional, $positionalTypes);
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

        $effectiveMode = $mode === PDO::FETCH_DEFAULT ? $this->defaultFetchMode : $mode;

        // Zero-copy fast path for the 99% FETCH_ASSOC case
        if ($effectiveMode === PDO::FETCH_ASSOC && $this->cursor === 0) {
            $this->cursor = count($this->result->rows);
            return $this->result->rows;
        }

        $rows = array_slice($this->result->rows, $this->cursor);
        $this->cursor = count($this->result->rows);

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

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::formatRow($row, $effectiveMode);
        }
        return $out;
    }

    #[\Override]
    public function fetchColumn(int $column = 0): mixed
    {
        if ($this->result === null || !isset($this->result->rows[$this->cursor])) {
            return false;
        }
        $row = $this->result->rows[$this->cursor++];
        $vals = array_values($row);
        return $vals[$column] ?? false;
    }

    #[\Override]
    public function fetchObject(?string $class = 'stdClass', array $constructorArgs = []): object|false
    {
        $row = $this->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        if ($class === null || $class === 'stdClass') {
            return (object) $row;
        }
        $obj = new $class(...$constructorArgs);
        foreach ($row as $k => $v) {
            $obj->{$k} = $v;
        }
        return $obj;
    }

    #[\Override]
    public function rowCount(): int
    {
        return $this->result?->affectedRows ?? 0;
    }

    #[\Override]
    public function columnCount(): int
    {
        return count($this->result?->columns ?? []);
    }

    #[\Override]
    public function closeCursor(): bool
    {
        $this->cursor = count($this->result?->rows ?? []);
        return true;
    }

    /**
     * Tokenize SQL and translate PDO `?` or `:name` placeholders into native PostgreSQL `$1, $2, ...`.
     *
     * Exposed as public static so unit tests can thoroughly verify edge cases directly.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, int> $types
     * @return array{0: string, 1: list<mixed>, 2: array<int, int>}
     */
    public static function translateParameters(string $sql, array $params, array $types = []): array
    {
        if ($params === []) {
            // Still unescape PDO `??` -> `?` outside literals/comments if present
            if (!str_contains($sql, '??')) {
                return [$sql, [], []];
            }
        } elseif ($types === [] && array_is_list($params) && isset(self::$positionalSqlCache[$sql])) {
            [$cachedSql, $expectedCount] = self::$positionalSqlCache[$sql];
            if (count($params) === $expectedCount) {
                return [$cachedSql, $params, []];
            }
        }

        // Determine whether named parameters are supplied
        $namedMap = [];
        $namedTypes = [];
        $hasNamed = false;
        foreach ($params as $k => $v) {
            if (is_string($k)) {
                $hasNamed = true;
                $clean = ltrim($k, ':');
                $namedMap[$clean] = $v;
                if (isset($types[$k])) {
                    $namedTypes[$clean] = $types[$k];
                }
            }
        }

        // Fast cache lookup for repeated positional `?` queries (avoids per-char SQL scanning)
        if (!$hasNamed && $types === [] && isset(self::$positionalSqlCache[$sql])) {
            [$cachedSql, $expectedCount] = self::$positionalSqlCache[$sql];
            $values = array_is_list($params) ? $params : array_values($params);
            if (count($values) === $expectedCount) {
                return [$cachedSql, $values, []];
            }
        }

        // Prepare positional list (respects 1-based PDO bindValue/bindParam or 0-based execute($array))
        $posSource = [];
        $posTypeSource = [];
        if (!$hasNamed) {
            ksort($params);
            $idx = 0;
            foreach ($params as $k => $v) {
                $posSource[$idx] = $v;
                if (isset($types[$k])) {
                    $posTypeSource[$idx] = $types[$k];
                }
                $idx++;
            }
        } else {
            // Fallback positional values if SQL only contains `?` (e.g. associative array passed to execute)
            $idx = 0;
            foreach ($params as $k => $v) {
                $posSource[$idx] = $v;
                if (isset($types[$k])) {
                    $posTypeSource[$idx] = $types[$k];
                }
                $idx++;
            }
        }

        $out = '';
        $outParams = [];
        $outTypes = [];
        $posCursor = 0;
        $namedIndexCache = [];

        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            // 1. Line comment: -- ... \n
            if ($ch === '-' && $next === '-') {
                $nl = strpos($sql, "\n", $i + 2);
                if ($nl === false) {
                    $out .= substr($sql, $i);
                    break;
                }
                $out .= substr($sql, $i, $nl - $i + 1);
                $i = $nl + 1;
                continue;
            }

            // 2. Block comment (PostgreSQL supports nested /* ... */)
            if ($ch === '/' && $next === '*') {
                $depth = 1;
                $start = $i;
                $i += 2;
                while ($i < $len && $depth > 0) {
                    if ($sql[$i] === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                        $depth++;
                        $i += 2;
                    } elseif ($sql[$i] === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                        $depth--;
                        $i += 2;
                    } else {
                        $i++;
                    }
                }
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            // 3. E'...' C-style escaped string literal
            if (($ch === 'E' || $ch === 'e') && $next === "'") {
                $start = $i;
                $i += 2;
                while ($i < $len) {
                    if ($sql[$i] === '\\' && $i + 1 < $len) {
                        $i += 2;
                    } elseif ($sql[$i] === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $i += 2;
                        } else {
                            $i++;
                            break;
                        }
                    } else {
                        $i++;
                    }
                }
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            // 4. Standard SQL single-quoted string literal ('...' with '' escapes)
            if ($ch === "'") {
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($sql[$i] === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $i += 2;
                        } else {
                            $i++;
                            break;
                        }
                    } else {
                        $i++;
                    }
                }
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            // 5. Double-quoted identifier ("..." with "" escapes)
            if ($ch === '"') {
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($sql[$i] === '"') {
                        if ($i + 1 < $len && $sql[$i + 1] === '"') {
                            $i += 2;
                        } else {
                            $i++;
                            break;
                        }
                    } else {
                        $i++;
                    }
                }
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            // 6. Dollar-quoted string ($tag$...$tag$ or $$...$$)
            if ($ch === '$' && preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)?\$/', substr($sql, $i), $m) === 1) {
                $tag = $m[0];
                $tagLen = strlen($tag);
                $end = strpos($sql, $tag, $i + $tagLen);
                if ($end !== false) {
                    $out .= substr($sql, $i, ($end + $tagLen) - $i);
                    $i = $end + $tagLen;
                    continue;
                }
            }

            // 7. PostgreSQL type cast `::` (never treat as named parameter)
            if ($ch === ':' && $next === ':') {
                $out .= '::';
                $i += 2;
                continue;
            }

            // 8. Named parameter `:name`
            if ($hasNamed && $ch === ':' && $i + 1 < $len && preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', substr($sql, $i + 1), $m) === 1) {
                $name = $m[0];
                if (array_key_exists($name, $namedMap)) {
                    if (!isset($namedIndexCache[$name])) {
                        $pgIdx = count($outParams) + 1;
                        $namedIndexCache[$name] = $pgIdx;
                        $outParams[] = $namedMap[$name];
                        if (isset($namedTypes[$name])) {
                            $outTypes[$pgIdx - 1] = $namedTypes[$name];
                        }
                    }
                    $out .= '$' . $namedIndexCache[$name];
                    $i += 1 + strlen($name);
                    continue;
                }
            }

            // 9. Question mark handling:
            //    - `??` (PDO PG escape) -> literal `?` (JSONB key-exists operator)
            //    - `?|` and `?&` -> literal JSONB operators
            //    - single `?` when positional params remain -> `$N`
            if ($ch === '?') {
                if ($next === '?') {
                    $out .= '?';
                    $i += 2;
                    continue;
                }
                if ($next === '|' || $next === '&') {
                    $out .= $ch . $next;
                    $i += 2;
                    continue;
                }
                if (array_key_exists($posCursor, $posSource)) {
                    $pgIdx = count($outParams) + 1;
                    $outParams[] = $posSource[$posCursor];
                    if (isset($posTypeSource[$posCursor])) {
                        $outTypes[$pgIdx - 1] = $posTypeSource[$posCursor];
                    }
                    $posCursor++;
                    $out .= '$' . $pgIdx;
                    $i++;
                    continue;
                }
            }

            $out .= $ch;
            $i++;
        }

        if (!$hasNamed && $types === [] && $posCursor === count($posSource) && count(self::$positionalSqlCache) < 512) {
            self::$positionalSqlCache[$sql] = [$out, $posCursor];
        }

        return [$out, $outParams, $outTypes];
    }

    /** @param array<string, mixed> $row */
    private static function formatRow(array $row, int $mode): mixed
    {
        return match ($mode) {
            PDO::FETCH_NUM => array_values($row),
            PDO::FETCH_BOTH => array_merge($row, array_values($row)),
            PDO::FETCH_OBJ => (object) $row,
            default => $row,
        };
    }
}
