<?php

declare(strict_types=1);

/**
 * 查询构建器
 * 
 * 使用示例：
 * DB::table('users')
 *   ->select('id', 'name', 'email')
 *   ->where('age', '>', 18)
 *   ->where('status', 'active')
 *   ->orderBy('created_at', 'desc')
 *   ->limit(10)
 *   ->get();
 */

namespace OmniPHP\Database;

use PDO;
use OmniPHP\Logger;

class QueryBuilder
{
    private PDO $pdo;
    private string $driver;
    private string $table;
    private array $select = ['*'];
    private array $selectBindings = [];
    private array $joins = [];
    private array $where = [];
    private array $bindings = [];
    private array $orderBy = [];
    private array $orderByBindings = [];
    private array $groupBy = [];
    private array $having = [];
    private array $havingBindings = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private bool $distinct = false;
    private ?string $forceIndex = null;
    private ?string $lock = null;
    private ?string $lastExecutedSql = null;
    
    /** @var array<string, array<string, string>> Driver-scoped table expression cache */
    private static array $tableExprCache = [];
    /** @var array<string, array<string, string>> Driver-scoped column expression cache */
    private static array $colExprCache = [];

    public function __construct(PDO $pdo, string $table, ?string $driver = null)
    {
        $this->pdo = $pdo;
        $this->driver = $driver ?? (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->table = self::$tableExprCache[$this->driver][$table] ?? $this->cacheTableExpr($table);
    }

    private function cacheTableExpr(string $expr): string
    {
        $escaped = $this->escapeTableExpr($expr);
        if (count(self::$tableExprCache[$this->driver] ?? []) < 512) {
            self::$tableExprCache[$this->driver][$expr] = $escaped;
        }
        return $escaped;
    }

    private function cacheColumnExpr(string $expr): string
    {
        $escaped = $this->escapeColumnExpr($expr);
        if (count(self::$colExprCache[$this->driver] ?? []) < 512) {
            self::$colExprCache[$this->driver][$expr] = $escaped;
        }
        return $escaped;
    }

    /**
     * 使用当前连接的 PDO 转义标识符（表名、列名）
     *
     * 确保使用正确的数据库驱动（MySQL 用反引号，SQLite 用双引号）
     * 避免非默认连接（如 agccam MySQL）错误使用默认 DB 的驱动格式
     */
    private function escapeId(string $identifier): string
    {
        return DB::escapeIdentifierForDriver($identifier, $this->driver);
    }

    /**
     * 转义"表名表达式"——支持 alias 形式
     *
     *   'users'             → `users`
     *   'users as u'        → `users` AS `u`
     *   'users AS u'        → `users` AS `u`
     *
     * 不支持隐式 alias（`users u`）—— 歧义太大，强制显式写 `as`。
     *
     * 历史踩坑：DB::escapeIdentifier 内部 preg_replace 会把空格和 'as' 当 noise
     * 一起剥掉，'users as u' 变成 'usersasu'。如果想用 alias 必须在 escapeId
     * 调用**之前**拆开两段分别 escape，本方法就是这个拆分入口。
     */
    private function escapeTableExpr(string $expr): string
    {
        if (str_contains($expr, ' ') && preg_match('/^\s*(\S+)\s+as\s+(\S+)\s*$/i', $expr, $m)) {
            return $this->escapeId($m[1]) . ' AS ' . $this->escapeId($m[2]);
        }
        return $this->escapeId($expr);
    }
    
    /**
     * 选择字段（支持 table.column / table.* / col as alias / table.col as alias 全部格式）
     *
     * 用法: ->select('id', 'name')
     *       ->select('users.id', 'users.name', 'books.title')
     *       ->select('orders.*')
     *       ->select('users.id', 'books.title as book_title')   ← alias 形式
     */
    public function select(array|string ...$columns): self
    {
        $escaped = [];
        $driver = $this->driver;
        foreach ($columns as $col) {
            if (is_string($col)) {
                $escaped[] = self::$colExprCache[$driver][$col] ?? $this->cacheColumnExpr($col);
            } else {
                foreach ($col as $c) {
                    $cs = (string) $c;
                    $escaped[] = self::$colExprCache[$driver][$cs] ?? $this->cacheColumnExpr($cs);
                }
            }
        }
        $this->select = $escaped === [] ? ['*'] : $escaped;
        $this->selectBindings = [];
        return $this;
    }

    /**
     * 追加查询列（移植自 Laravel Query\Builder::addSelect）
     */
    public function addSelect(array|string ...$columns): self
    {
        if ($this->select === ['*']) {
            $this->select = [];
        }
        foreach ($columns as $col) {
            if (is_array($col)) {
                foreach ($col as $c) {
                    $this->select[] = $this->escapeColumnExpr((string) $c);
                }
            } else {
                $this->select[] = $this->escapeColumnExpr($col);
            }
        }
        return $this;
    }

    /**
     * 转义"列表达式"——支持 alias 形式
     *
     *   '*'                         → *
     *   'name'                      → `name`
     *   'orders.*'                  → `orders`.*
     *   'users.id'                  → `users`.`id`
     *   'users.id as uid'           → `users`.`id` AS `uid`
     *   'name as user_name'         → `name` AS `user_name`
     *
     * 跟 escapeTableExpr 一样的原因：DB::escapeIdentifier 内部 preg_replace 会把
     * 空格和 'as' 当 noise 剥掉，得在调用前先拆。
     */
    private function escapeColumnExpr(string $expr): string
    {
        if ($expr === '*') return '*';

        // 显式 ' as ' 分隔的 alias 形式（无空格时直接短路跳过正则）
        if (str_contains($expr, ' ') && preg_match('/^\s*(.+?)\s+as\s+(\S+)\s*$/i', $expr, $m)) {
            $left  = trim($m[1]);
            $alias = $m[2];
            return $this->escapeColumn($left) . ' AS ' . $this->escapeId($alias);
        }

        return $this->escapeColumn($expr);
    }
    
    /**
     * DISTINCT 查询
     */
    public function distinct(): self
    {
        $this->distinct = true;
        return $this;
    }

    /**
     * 强制优化器走指定索引（SQL hint）
     *
     * 用法：
     *   DB::table('orders')
     *     ->forceIndex('idx_deleted_attr')
     *     ->where('attr_name', 'LIKE', '%xxx%')
     *     ->whereNull('deleted_at')
     *     ->orderBy(...)
     *     ->get();
     *
     * 何时用：**几乎不用**。优化器一般选得对。**只有 EXPLAIN 实证它选错**
     * 才用 —— 比如它把"避免 filesort"看得太重，选了全索引扫描 ORDER BY 索引，
     * 反而比 ICP 索引慢 10 倍。
     *
     * 已踩坑实例：orders 上 LIKE %x% + ORDER BY config_id 的查询，
     * MySQL 优化器固执选 idx_config_deleted_scope 做全索引扫描（4.27s），而
     * idx_deleted_attr 走 ICP 只要 0.3s。FORCE 之后立刻 10x。
     *
     * Driver 行为：
     *   - MySQL  → 拼成 `FORCE INDEX (idx_name)`
     *   - SQLite → 拼成 `INDEXED BY idx_name`（语义等价）
     *   - PostgreSQL → 没有核心 hint 语法（pg 优化器哲学："应该自己选对"），
     *                  silently 忽略不报错，保持代码可移植
     */
    public function forceIndex(string $indexName): self
    {
        $this->forceIndex = $indexName;
        return $this;
    }

    /**
     * 构造 FROM 之后的索引 hint SQL 片段
     *
     * 各 driver 支持情况：
     *   - MySQL  → `FORCE INDEX (idx_name)`         核心语法
     *   - SQLite → `INDEXED BY idx_name`            核心语法（写法不同但语义等价）
     *   - PostgreSQL → 不支持（优化器哲学："应该自己选对"，需要装 pg_hint_plan
     *                  扩展才行，不是核心 SQL，silently skip）
     */
    private function buildIndexHint(): string
    {
        if (empty($this->forceIndex)) return '';

        $escapedName = $this->escapeId($this->forceIndex);

        return match ($this->driver) {
            'mysql'  => ' FORCE INDEX (' . $escapedName . ')',
            'sqlite' => ' INDEXED BY ' . $escapedName,
            default  => '',   // pgsql 等无原生 hint 的 driver: silently skip
        };
    }
    
    /**
     * INNER JOIN
     * 
     * 用法: DB::table('orders')
     *         ->join('users', 'orders.user_id', '=', 'users.id')
     *         ->select('orders.*', 'users.username')
     *         ->get();
     */
    public function join(string $table, string $first, ?string $operator = null, ?string $second = null, string $type = 'inner', bool $where = false): self
    {
        if ($second === null) {
            $second = $operator ?? '';
            $operator = '=';
        }
        $joinType = match (strtolower($type)) {
            'left'  => 'LEFT JOIN',
            'right' => 'RIGHT JOIN',
            'cross' => 'CROSS JOIN',
            default => 'INNER JOIN',
        };
        return $this->addJoin($joinType, $table, $first, (string) $operator, $second);
    }

    /**
     * LEFT JOIN
     * 
     * 用法: ->leftJoin('books', 'users.id', '=', 'books.user_id')
     */
    public function leftJoin(string $table, string $first, ?string $operator = null, ?string $second = null): self
    {
        return $this->join($table, $first, $operator, $second, 'left');
    }

    /**
     * RIGHT JOIN（SQLite 不支持，自动转为 LEFT JOIN 反转）
     */
    public function rightJoin(string $table, string $first, ?string $operator = null, ?string $second = null): self
    {
        return $this->join($table, $first, $operator, $second, 'right');
    }
    
    /**
     * 添加 JOIN 子句
     */
    private function addJoin(string $type, string $table, string $col1, string $operator, string $col2): self
    {
        $operator = $this->validateOperator($operator);

        $this->joins[] = [
            'type' => $type,
            // 用 escapeTableExpr 支持 'table as alias' 形式（leftJoin('groups as g', ...)）
            'table' => $this->escapeTableExpr($table),
            'col1' => $this->escapeJoinColumn($col1),
            'operator' => $operator,
            'col2' => $this->escapeJoinColumn($col2),
        ];

        return $this;
    }
    
    /**
     * 转义 JOIN 中的 table.column 格式
     */
    private function escapeJoinColumn(string $column): string
    {
        return $this->escapeColumn($column);
    }
    
    /**
     * 转义列名（支持 table.column 格式）
     * 
     * 'created_at'              → "created_at"
     * 'api_usage_logs.created_at' → "api_usage_logs"."created_at"
     * 'orders.*'                 → "orders".*
     */
    private function escapeColumn(string $column): string
    {
        if (str_contains($column, '.')) {
            $parts = explode('.', $column, 2);
            return $this->escapeId($parts[0]) . '.' . ($parts[1] === '*' ? '*' : $this->escapeId($parts[1]));
        }
        return $this->escapeId($column);
    }
    
    /** @var array<string, string> O(1) 安全 WHERE 操作符白名单 */
    private const ALLOWED_OPERATORS = [
        '=' => '=',
        '!=' => '!=',
        '<>' => '<>',
        '>' => '>',
        '>=' => '>=',
        '<' => '<',
        '<=' => '<=',
        'LIKE' => 'LIKE',
        'NOT LIKE' => 'NOT LIKE',
        'IN' => 'IN',
        'NOT IN' => 'NOT IN',
        'IS NULL' => 'IS NULL',
        'IS NOT NULL' => 'IS NOT NULL',
    ];

    /**
     * 验证 WHERE 操作符
     */
    private function validateOperator(string $operator): string
    {
        if (isset(self::ALLOWED_OPERATORS[$operator])) {
            return $operator;
        }
        $normalized = strtoupper(trim($operator));
        return self::ALLOWED_OPERATORS[$normalized] ?? '=';
    }
    
    /**
     * WHERE 条件（支持多种调用方式）
     * 
     * 用法1: ->where('name', 'test')              // name = 'test'
     * 用法2: ->where('age', '>', 18)               // age > 18
     * 用法3: ->where([                             // 批量条件
     *            ['name', 'test'],                  // name = 'test'
     *            ['age', '>', 18],                  // age > 18
     *         ])
     * 用法4: ->where(['name' => 'test', 'status' => 1])  // name = 'test' AND status = 1
     * 用法5: ->where(function($q) {                // 分组条件（括号内 OR/AND）
     *            $q->where('name', 'LIKE', '%test%')
     *              ->orWhere('key', 'LIKE', '%test%');
     *         })                                    // → AND (name LIKE ? OR key LIKE ?)
     */
    public function where(string|array|\Closure $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): self
    {
        $type = ($boolean === 'and' || $boolean === 'AND') ? 'AND' : (strtoupper($boolean) === 'OR' ? 'OR' : 'AND');

        // Fast path: most common string column call (->where('id', $id) or ->where('age', '>', 18))
        if (is_string($column)) {
            $opValidated = false;
            if ($value === null && func_num_args() === 2) {
                $value = $operator;
                $operator = '=';
                $opValidated = true;
            } elseif ($value === null && !isset(self::ALLOWED_OPERATORS[$operator]) && !in_array(strtoupper((string) $operator), ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE', 'ILIKE', 'NOT ILIKE', 'IS', 'IS NOT'], true)) {
                $value = $operator;
                $operator = '=';
                $opValidated = true;
            }

            if ($value === null) {
                return $this->whereNull($column, $boolean, $operator === '!=' || $operator === '<>');
            }

            if (is_object($value) && ($value instanceof QueryBuilder || $value instanceof \Closure)) {
                $sub = $this->resolveSubQuery($value);
                $op = $opValidated ? '=' : $this->validateOperator((string) $operator);
                $col = self::$colExprCache[$this->driver][$column] ?? $this->cacheColumnExpr($column);
                $this->where[] = [
                    'type' => $type,
                    'raw' => true,
                    'expression' => "{$col} {$op} ({$sub['sql']})",
                    'bindings' => $sub['bindings'],
                ];
                return $this;
            }

            $this->where[] = [
                'type' => $type,
                'column' => self::$colExprCache[$this->driver][$column] ?? $this->cacheColumnExpr($column),
                'operator' => $opValidated ? '=' : $this->validateOperator((string) $operator),
                'value' => $value,
            ];
            return $this;
        }

        // 用法5: Closure 分组条件 → AND/OR (...)
        if ($column instanceof \Closure) {
            $sub = new self($this->pdo, trim(str_replace(['`', '"'], '', $this->table)), $this->driver);
            $column($sub);
            if (!empty($sub->where)) {
                $this->where[] = [
                    'type' => $type,
                    'nested' => $sub->where,
                ];
            }
            return $this;
        }

        // 用法3: 二维数组 [['name', 'test'], ['age', '>', 18]]
        if (isset($column[0]) && is_array($column[0])) {
            foreach ($column as $condition) {
                if (count($condition) === 2) {
                    $this->where($condition[0], '=', $condition[1], $boolean);
                } elseif (count($condition) >= 3) {
                    $this->where($condition[0], $condition[1], $condition[2], $boolean);
                }
            }
            return $this;
        }

        // 用法4: 关联数组 ['name' => 'test', 'status' => 1]
        foreach ($column as $key => $val) {
            $this->where((string) $key, '=', $val, $boolean);
        }
        return $this;
    }
    
    /**
     * OR WHERE 条件（对齐 Laravel Query\Builder::orWhere）
     */
    public function orWhere(string|array|\Closure $column, mixed $operator = null, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            return $this->where($column, '=', $operator, 'or');
        }
        return $this->where($column, $operator, $value, 'or');
    }
    
    /**
     * WHERE IN（移植自 Laravel Query\Builder::whereIn，原生支持数组与子查询）
     */
    public function whereIn(string $column, array|callable|QueryBuilder $values, string $boolean = 'and', bool $not = false): self
    {
        $type = strtoupper($boolean) === 'OR' ? 'OR' : 'AND';
        $operator = $not ? 'NOT IN' : 'IN';

        if ($values instanceof QueryBuilder || (is_callable($values) && !is_array($values))) {
            $sub = $this->resolveSubQuery($values);
            $this->where[] = [
                'type' => $type,
                'raw' => true,
                'expression' => $this->escapeColumn($column) . " {$operator} ({$sub['sql']})",
                'bindings' => $sub['bindings'],
            ];
            return $this;
        }

        $this->where[] = [
            'type' => $type,
            'column' => $this->escapeColumn($column),
            'operator' => $operator,
            'value' => array_values($values),
        ];

        return $this;
    }

    /**
     * OR WHERE IN（移植自 Laravel Query\Builder::orWhereIn）
     */
    public function orWhereIn(string $column, array|callable|QueryBuilder $values): self
    {
        return $this->whereIn($column, $values, 'or', false);
    }

    /**
     * WHERE NOT IN（移植自 Laravel Query\Builder::whereNotIn，原生支持数组与子查询）
     */
    public function whereNotIn(string $column, array|callable|QueryBuilder $values, string $boolean = 'and'): self
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    /**
     * OR WHERE NOT IN（移植自 Laravel Query\Builder::orWhereNotIn）
     */
    public function orWhereNotIn(string $column, array|callable|QueryBuilder $values): self
    {
        return $this->whereIn($column, $values, 'or', true);
    }
    
    /**
     * WHERE NULL（对齐 Laravel Query\Builder::whereNull）
     */
    public function whereNull(string|array $columns, string $boolean = 'and', bool $not = false): self
    {
        $type = strtoupper($boolean) === 'OR' ? 'OR' : 'AND';
        foreach ((array) $columns as $column) {
            $this->addNullCondition((string) $column, $type, $not);
        }
        return $this;
    }

    /**
     * OR WHERE NULL（对齐 Laravel Query\Builder::orWhereNull）
     */
    public function orWhereNull(string|array $columns): self
    {
        return $this->whereNull($columns, 'or', false);
    }

    /**
     * WHERE NOT NULL（对齐 Laravel Query\Builder::whereNotNull）
     */
    public function whereNotNull(string|array $columns, string $boolean = 'and'): self
    {
        return $this->whereNull($columns, $boolean, true);
    }

    /**
     * OR WHERE NOT NULL（对齐 Laravel Query\Builder::orWhereNotNull）
     */
    public function orWhereNotNull(string|array $columns): self
    {
        return $this->whereNull($columns, 'or', true);
    }

    private function addNullCondition(string $column, string $type, bool $not): self
    {
        $this->where[] = [
            'type' => $type,
            'column' => $this->escapeColumn($column),
            'operator' => $not ? 'IS NOT NULL' : 'IS NULL',
            'value' => null
        ];

        return $this;
    }
    
    /**
     * 原始 WHERE 表达式
     * 
     * 用法: ->whereRaw('YEAR(created_at) = ?', [2026])
     *       ->whereRaw('balance > price * 1.1')
     */
    public function whereRaw(string $sql, array $bindings = [], string $boolean = 'and'): self
    {
        $this->where[] = [
            'type' => strtoupper($boolean) === 'OR' ? 'OR' : 'AND',
            'raw' => true,
            'expression' => $sql,
            'bindings' => $bindings,
        ];
        
        return $this;
    }

    /**
     * OR 原始 WHERE 表达式（移植自 Laravel Query\Builder::orWhereRaw）
     */
    public function orWhereRaw(string $sql, array $bindings = []): self
    {
        return $this->whereRaw($sql, $bindings, 'or');
    }

    /**
     * 列与列比较（移植自 Laravel Query\Builder::whereColumn）
     *
     * 用法:
     *   ->whereColumn('first_name', 'last_name')
     *   ->whereColumn('updated_at', '>', 'created_at')
     *   ->whereColumn([['first_name', '=', 'last_name'], ['updated_at', '>', 'created_at']])
     */
    public function whereColumn(string|array $first, ?string $operator = null, ?string $second = null, string $boolean = 'and'): self
    {
        if (is_array($first)) {
            foreach ($first as $cond) {
                if (count($cond) === 2) {
                    $this->whereColumn((string) $cond[0], '=', (string) $cond[1], $boolean);
                } elseif (count($cond) >= 3) {
                    $this->whereColumn((string) $cond[0], (string) $cond[1], (string) $cond[2], $boolean);
                }
            }
            return $this;
        }

        if ($second === null) {
            $second = $operator ?? '';
            $operator = '=';
        }

        $type = strtoupper($boolean) === 'OR' ? 'OR' : 'AND';
        $op = $this->validateOperator((string) $operator);
        $col1 = $this->escapeColumn($first);
        $col2 = $this->escapeColumn($second);

        $this->where[] = [
            'type' => $type,
            'raw' => true,
            'expression' => "{$col1} {$op} {$col2}",
            'bindings' => [],
        ];

        return $this;
    }

    /**
     * OR 列与列比较（移植自 Laravel Query\Builder::orWhereColumn）
     */
    public function orWhereColumn(string|array $first, ?string $operator = null, ?string $second = null): self
    {
        return $this->whereColumn($first, $operator, $second, 'or');
    }

    /**
     * JSON 包含查询（移植自 Laravel Query\Builder::whereJsonContains，跨 MySQL / PostgreSQL / SQLite）
     *
     * 用法: ->whereJsonContains('options', 'value')
     */
    public function whereJsonContains(string $column, mixed $value, string $boolean = 'and', bool $not = false): self
    {
        $type = strtoupper($boolean) === 'OR' ? 'OR' : 'AND';
        $col = $this->escapeColumn($column);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'pgsql') {
            $encoded = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $expr = "CAST({$col} AS jsonb) @> CAST(? AS jsonb)";
            $bindings = [$encoded];
        } elseif ($driver === 'sqlite') {
            $expr = "EXISTS (SELECT 1 FROM json_each({$col}) WHERE json_each.value = ?)";
            $bindings = [is_bool($value) ? (int) $value : (is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value)];
        } else {
            $encoded = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $expr = "JSON_CONTAINS({$col}, ?)";
            $bindings = [$encoded];
        }

        $this->where[] = [
            'type' => $type,
            'raw' => true,
            'expression' => $not ? "NOT ({$expr})" : $expr,
            'bindings' => $bindings,
        ];

        return $this;
    }

    /**
     * OR JSON 包含查询（移植自 Laravel Query\Builder::orWhereJsonContains）
     */
    public function orWhereJsonContains(string $column, mixed $value): self
    {
        return $this->whereJsonContains($column, $value, 'or', false);
    }

    /**
     * JSON 不包含查询（移植自 Laravel Query\Builder::whereJsonDoesntContain）
     */
    public function whereJsonDoesntContain(string $column, mixed $value, string $boolean = 'and'): self
    {
        return $this->whereJsonContains($column, $value, $boolean, true);
    }
    
    /**
     * WHERE BETWEEN（对齐 Laravel Query\Builder::whereBetween）
     *
     * 用法: ->whereBetween('created_at', ['2026-01-01', '2026-12-31'])
     */
    public function whereBetween(string $column, iterable $values, string $boolean = 'and', bool $not = false): self
    {
        $pair = array_values(is_array($values) ? $values : iterator_to_array($values));
        if (count($pair) < 2) {
            throw new \InvalidArgumentException('whereBetween requires an iterable with at least 2 values.');
        }

        $this->where[] = [
            'type' => strtoupper($boolean) === 'OR' ? 'OR' : 'AND',
            'column' => $this->escapeColumn($column),
            'operator' => $not ? 'NOT BETWEEN' : 'BETWEEN',
            'value' => [$pair[0], $pair[1]],
        ];

        return $this;
    }

    /**
     * OR WHERE BETWEEN（对齐 Laravel Query\Builder::orWhereBetween）
     */
    public function orWhereBetween(string $column, iterable $values): self
    {
        return $this->whereBetween($column, $values, 'or', false);
    }

    /**
     * WHERE NOT BETWEEN（对齐 Laravel Query\Builder::whereNotBetween）
     */
    public function whereNotBetween(string $column, iterable $values, string $boolean = 'and'): self
    {
        return $this->whereBetween($column, $values, $boolean, true);
    }

    /**
     * OR WHERE NOT BETWEEN（对齐 Laravel Query\Builder::orWhereNotBetween）
     */
    public function orWhereNotBetween(string $column, iterable $values): self
    {
        return $this->whereBetween($column, $values, 'or', true);
    }

    /**
     * WHERE EXISTS (子查询)（对齐 Laravel Query\Builder::whereExists）
     *
     * 用法: DB::table('users')->whereExists(function($query) {
     *           return DB::table('orders')->whereRaw('orders.user_id = users.id');
     *       })->get();
     *
     * 或传入 QueryBuilder:
     *       ->whereExists(DB::table('orders')->whereRaw('orders.user_id = users.id'))
     */
    public function whereExists(callable|QueryBuilder $callback, string $boolean = 'and', bool $not = false): self
    {
        $sub = $this->resolveSubQuery($callback);
        $prefix = $not ? 'NOT EXISTS' : 'EXISTS';

        $this->where[] = [
            'type' => strtoupper($boolean) === 'OR' ? 'OR' : 'AND',
            'raw' => true,
            'expression' => "{$prefix} ({$sub['sql']})",
            'bindings' => $sub['bindings'],
        ];

        return $this;
    }

    /**
     * OR WHERE EXISTS（对齐 Laravel Query\Builder::orWhereExists）
     */
    public function orWhereExists(callable|QueryBuilder $callback, bool $not = false): self
    {
        return $this->whereExists($callback, 'or', $not);
    }

    /**
     * WHERE NOT EXISTS (子查询)（对齐 Laravel Query\Builder::whereNotExists）
     */
    public function whereNotExists(callable|QueryBuilder $callback, string $boolean = 'and'): self
    {
        return $this->whereExists($callback, $boolean, true);
    }

    /**
     * OR WHERE NOT EXISTS（对齐 Laravel Query\Builder::orWhereNotExists）
     */
    public function orWhereNotExists(callable|QueryBuilder $callback): self
    {
        return $this->whereExists($callback, 'or', true);
    }
    
    /**
     * WHERE column IN (子查询)
     * 
     * 用法: DB::table('users')->whereInSub('id', function($q) {
     *           return DB::table('orders')->select('user_id')->where('status', 'paid');
     *       })->get();
     * 
     * 或: ->whereInSub('id', DB::table('orders')->select('user_id')->where('status', 'paid'))
     */
    public function whereInSub(string $column, callable|QueryBuilder $subQuery): self
    {
        $sub = $this->resolveSubQuery($subQuery);
        
        $this->where[] = [
            'type' => 'AND',
            'raw' => true,
            'expression' => $this->escapeId($column) . " IN ({$sub['sql']})",
            'bindings' => $sub['bindings'],
        ];
        
        return $this;
    }
    
    /**
     * WHERE column NOT IN (子查询)
     */
    public function whereNotInSub(string $column, callable|QueryBuilder $subQuery): self
    {
        $sub = $this->resolveSubQuery($subQuery);
        
        $this->where[] = [
            'type' => 'AND',
            'raw' => true,
            'expression' => $this->escapeId($column) . " NOT IN ({$sub['sql']})",
            'bindings' => $sub['bindings'],
        ];
        
        return $this;
    }
    
    /**
     * WHERE column operator (子查询)
     * 
     * 用法: ->whereSub('score', '>', DB::table('users')->selectRaw('AVG(score)'))
     */
    public function whereSub(string $column, string $operator, callable|QueryBuilder $subQuery): self
    {
        $sub = $this->resolveSubQuery($subQuery);
        $operator = $this->validateOperator($operator);
        
        $this->where[] = [
            'type' => 'AND',
            'raw' => true,
            'expression' => $this->escapeId($column) . " {$operator} ({$sub['sql']})",
            'bindings' => $sub['bindings'],
        ];
        
        return $this;
    }
    
    /**
     * SELECT 子查询（作为列）（对齐 Laravel Query\Builder::selectSub）
     * 
     * 用法: DB::table('users')->selectSub(
     *           DB::table('orders')->selectRaw('COUNT(*)')->whereRaw('orders.user_id = users.id'),
     *           'order_count'
     *       )->get();
     * 结果: SELECT *, (SELECT COUNT(*) FROM orders WHERE orders.user_id = users.id) AS order_count FROM users
     */
    public function selectSub(callable|QueryBuilder|string $query, string $as): self
    {
        if (is_string($query)) {
            $sub = ['sql' => $query, 'bindings' => []];
        } else {
            $sub = $this->resolveSubQuery($query);
        }

        // 如果 select 还是默认的 ['*']，保留它；否则追加
        $subSelect = "({$sub['sql']}) AS " . $this->escapeId($as);

        if ($this->select === ['*']) {
            $this->select = ['*', $subSelect];
        } else {
            $this->select[] = $subSelect;
        }

        // 子查询的 bindings 需要在最前面（SELECT 部分先于 WHERE 绑定）
        $this->selectBindings = array_merge($this->selectBindings, $sub['bindings']);

        return $this;
    }
    
    /**
     * 解析子查询（支持闭包和 QueryBuilder）
     * 返回 ['sql' => '...', 'bindings' => [...]]
     */
    private function resolveSubQuery(callable|QueryBuilder $subQuery): array
    {
        if ($subQuery instanceof QueryBuilder) {
            $builder = $subQuery;
        } else {
            $builder = $subQuery();
            if (!$builder instanceof QueryBuilder) {
                throw new \InvalidArgumentException('Subquery callback must return a QueryBuilder instance');
            }
        }
        
        // 构建子查询 SQL 和 bindings
        $sql = $builder->toSql();
        $bindings = $builder->getBindings();
        
        return ['sql' => $sql, 'bindings' => $bindings];
    }
    
    /**
     * GROUP BY（对齐 Laravel Query\Builder::groupBy）
     * 
     * 用法: ->groupBy('status') 或 ->groupBy('year', 'month') 或 ->groupBy(['year', 'month'])
     */
    public function groupBy(array|string ...$groups): self
    {
        foreach ($groups as $group) {
            foreach ((array) $group as $col) {
                $this->groupBy[] = $this->escapeColumn((string) $col);
            }
        }
        return $this;
    }
    
    /**
     * HAVING 条件（对齐 Laravel Query\Builder::having）
     * 
     * 用法: ->having('count', '>', 5) 或 ->having('count', 5)
     */
    public function having(string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): self
    {
        if (func_num_args() === 2 || ($value === null && !in_array(strtoupper((string) $operator), ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE', 'ILIKE', 'NOT ILIKE'], true))) {
            $value = $operator;
            $operator = '=';
        }
        
        $this->having[] = [
            'type' => strtoupper($boolean) === 'OR' ? 'OR' : 'AND',
            'column' => $this->escapeColumn($column),
            'operator' => $this->validateOperator((string) $operator),
            'value' => $value,
        ];
        
        return $this;
    }

    /**
     * OR HAVING 条件（对齐 Laravel Query\Builder::orHaving）
     */
    public function orHaving(string $column, mixed $operator = null, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            return $this->having($column, '=', $operator, 'or');
        }
        return $this->having($column, $operator, $value, 'or');
    }

    /**
     * 原始 HAVING 条件（移植自 Laravel Query\Builder::havingRaw）
     */
    public function havingRaw(string $sql, array $bindings = [], string $boolean = 'and'): self
    {
        $this->having[] = [
            'type' => strtoupper($boolean) === 'OR' ? 'OR' : 'AND',
            'raw' => true,
            'expression' => $sql,
            'bindings' => $bindings,
        ];

        return $this;
    }

    /**
     * OR 原始 HAVING 条件（移植自 Laravel Query\Builder::orHavingRaw）
     */
    public function orHavingRaw(string $sql, array $bindings = []): self
    {
        return $this->havingRaw($sql, $bindings, 'or');
    }
    
    /**
     * 排序（支持 table.column 格式）（对齐 Laravel Query\Builder::orderBy）
     */
    public function orderBy(string $column, string $direction = 'asc'): self
    {
        // 验证排序方向，防止注入
        if ($direction === 'asc' || $direction === 'ASC') {
            $dir = 'ASC';
        } elseif ($direction === 'desc' || $direction === 'DESC') {
            $dir = 'DESC';
        } else {
            $upper = strtoupper($direction);
            $dir = ($upper === 'DESC') ? 'DESC' : 'ASC';
        }

        $this->orderBy[] = [self::$colExprCache[$this->driver][$column] ?? $this->cacheColumnExpr($column), $dir];
        return $this;
    }

    /**
     * 原始 ORDER BY 表达式（对齐 Laravel Query\Builder::orderByRaw）。
     *
     * ⚠️ 表达式直接拼入 SQL **不转义** —— 只传可信常量表达式（如 'RAND()' / 'FIELD(id,?,?)'），
     *    禁止拼接用户输入，动态值请通过 $bindings 绑定。
     */
    public function orderByRaw(string $sql, array $bindings = []): self
    {
        $this->orderBy[] = [$sql, ''];   // 空 direction → buildOrderBySql 只输出表达式本身
        if ($bindings !== []) {
            $this->orderByBindings = array_merge($this->orderByBindings, array_values($bindings));
        }
        return $this;
    }

    /**
     * 随机排序（对齐 Laravel Query\Builder::inRandomOrder）。MySQL→RAND()，SQLite/PostgreSQL→RANDOM()。
     */
    public function inRandomOrder(string|int $seed = ''): self
    {
        if ($this->driver === 'mysql') {
            $expr = ($seed !== '' && is_numeric($seed)) ? 'RAND(' . (int) $seed . ')' : 'RAND()';
            return $this->orderByRaw($expr);
        }
        return $this->orderByRaw('RANDOM()');
    }

    /**
     * 悲观排他锁（FOR UPDATE，SQLite 静默跳过）
     */
    public function lockForUpdate(): self
    {
        $this->lock = 'update';
        return $this;
    }

    /**
     * 共享读锁（PostgreSQL / MySQL 8+: FOR SHARE，SQLite 静默跳过）
     */
    public function sharedLock(): self
    {
        $this->lock = 'share';
        return $this;
    }

    /**
     * 限制数量（对齐 Laravel Query\Builder::limit）
     */
    public function limit(?int $value): self
    {
        $this->limit = $value;
        return $this;
    }

    /**
     * limit 别名（移植自 Laravel Query\Builder::take）
     */
    public function take(int $value): self
    {
        return $this->limit($value);
    }

    /**
     * 偏移量（对齐 Laravel Query\Builder::offset）
     */
    public function offset(int $value): self
    {
        $this->offset = $value;
        return $this;
    }

    /**
     * offset 别名（移植自 Laravel Query\Builder::skip）
     */
    public function skip(int $value): self
    {
        return $this->offset($value);
    }

    /**
     * 按时间倒序（移植自 Laravel Query\Builder::latest）
     */
    public function latest(string $column = 'created_at'): self
    {
        return $this->orderBy($column, 'desc');
    }

    /**
     * 按时间正序（移植自 Laravel Query\Builder::oldest）
     */
    public function oldest(string $column = 'created_at'): self
    {
        return $this->orderBy($column, 'asc');
    }

    /**
     * 清空已有排序并可选重新排序（移植自 Laravel Query\Builder::reorder）
     */
    public function reorder(?string $column = null, string $direction = 'asc'): self
    {
        $this->orderBy = [];
        $this->orderByBindings = [];
        if ($column !== null) {
            return $this->orderBy($column, $direction);
        }
        return $this;
    }

    /**
     * 条件回调（移植自 Laravel Conditionable::when）
     */
    public function when(mixed $value, callable $callback, ?callable $default = null): self
    {
        if ($value) {
            return $callback($this, $value) ?? $this;
        }
        if ($default !== null) {
            return $default($this, $value) ?? $this;
        }
        return $this;
    }
    
    /**
     * 执行查询（自动处理连接丢失 + 查询日志 + 慢查询检测）
     * 
     * 事务中不自动重连（重连会丢失事务状态，必须让上层重试整个事务）
     */
    private function executeQuery(callable $callback): mixed
    {
        $start = microtime(true);
        
        try {
            $result = $callback();
            
            // 记录查询日志
            $time = microtime(true) - $start;
            DB::logQuery($this->lastExecutedSql ?? $this->buildSelectSql(), $this->bindings, $time);
            
            return $result;
        } catch (\PDOException $e) {
            // 事务中不自动重连；非默认连接也跳过（DB::reconnect 只处理默认库）
            $isDefaultDb = DB::isInitialized() && $this->pdo === DB::connection();
            if ($isDefaultDb && !DB::inTransaction() && DB::isConnectionError($e)) {
                Logger::warning("[DB] QueryBuilder: connection lost, reconnecting...");
                DB::reconnect();
                // 更新 PDO 实例
                $this->pdo = DB::connection();
                // 重试查询
                $start = microtime(true);
                $result = $callback();
                
                $time = microtime(true) - $start;
                DB::logQuery($this->lastExecutedSql ?? 'RECONNECT + RETRY', $this->bindings, $time);
                
                return $result;
            }
            // 记录失败查询
            $time = microtime(true) - $start;
            DB::logQuery('FAILED: ' . ($this->lastExecutedSql ?? $e->getMessage()), $this->bindings, $time);
            
            throw $e;
        }
    }
    
    /**
     * 获取所有结果（对齐 Laravel Query\Builder::get）
     */
    public function get(array|string $columns = ['*']): array
    {
        if ($columns !== ['*'] && $this->select === ['*']) {
            $this->select(is_array($columns) ? $columns : [$columns]);
        }

        // Fast path for native async PostgreSQL driver: skip closure, AsyncPostgresStatement, and PostgresResult allocation
        if ($this->pdo instanceof AsyncPostgresPdo) {
            $start = microtime(true);
            $sql = $this->buildSelectSql();
            $this->lastExecutedSql = $sql;
            if ($this->bindings === [] && !str_contains($sql, '??')) {
                $pgSql = $sql;
                $positional = [];
                $positionalTypes = [];
            } else {
                $cachedSql = AsyncPostgresStatement::lookupPositionalSql($sql, $this->bindings);
                if ($cachedSql !== null) {
                    $pgSql = $cachedSql;
                    $positional = $this->bindings;
                    $positionalTypes = [];
                } else {
                    [$pgSql, $positional, $positionalTypes] = AsyncPostgresStatement::translateParameters($sql, $this->bindings);
                }
            }
            try {
                $rows = $this->pdo->runQueryRows($pgSql, $positional, $positionalTypes, null, null, $start);
                DB::logQuery($sql, $this->bindings, microtime(true) - $start);
                return $rows;
            } catch (\PDOException $e) {
                $isDefaultDb = DB::isInitialized() && $this->pdo === DB::connection();
                if ($isDefaultDb && !DB::inTransaction() && DB::isConnectionError($e)) {
                    Logger::warning("[DB] QueryBuilder: connection lost, reconnecting...");
                    DB::reconnect();
                    $this->pdo = DB::connection();
                    $start = microtime(true);
                    $rows = $this->pdo instanceof AsyncPostgresPdo
                        ? $this->pdo->runQueryRows($pgSql, $positional, $positionalTypes, null, null, $start)
                        : (function () use ($sql): array {
                            $stmt = $this->pdo->prepare($sql);
                            $stmt->execute($this->bindings);
                            return $stmt->fetchAll();
                        })();
                    DB::logQuery($sql, $this->bindings, microtime(true) - $start);
                    return $rows;
                }
                DB::logQuery('FAILED: ' . $sql, $this->bindings, microtime(true) - $start);
                throw $e;
            }
        }

        return $this->executeQuery(function() {
            $sql = $this->buildSelectSql();
            $this->lastExecutedSql = $sql;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($this->bindings);
            return $stmt->fetchAll();
        });
    }
    
    /**
     * 获取第一条结果（对齐 Laravel Query\Builder::first）
     */
    public function first(array|string $columns = ['*']): ?array
    {
        $this->limit = 1;
        if ($this->pdo instanceof AsyncPostgresPdo) {
            if ($columns !== ['*'] && $this->select === ['*']) {
                $this->select(is_array($columns) ? $columns : [$columns]);
            }
            $start = microtime(true);
            $sql = $this->buildSelectSql();
            $this->lastExecutedSql = $sql;
            if ($this->bindings === [] && !str_contains($sql, '??')) {
                $pgSql = $sql;
                $positional = [];
                $positionalTypes = [];
            } else {
                $cachedSql = AsyncPostgresStatement::lookupPositionalSql($sql, $this->bindings);
                if ($cachedSql !== null) {
                    $pgSql = $cachedSql;
                    $positional = $this->bindings;
                    $positionalTypes = [];
                } else {
                    [$pgSql, $positional, $positionalTypes] = AsyncPostgresStatement::translateParameters($sql, $this->bindings);
                }
            }
            try {
                $row = $this->pdo->runQueryFirstRow($pgSql, $positional, $positionalTypes, null, null, $start);
                DB::logQuery($sql, $this->bindings, microtime(true) - $start);
                return $row;
            } catch (\PDOException $e) {
                $isDefaultDb = DB::isInitialized() && $this->pdo === DB::connection();
                if ($isDefaultDb && !DB::inTransaction() && DB::isConnectionError($e)) {
                    Logger::warning("[DB] QueryBuilder: connection lost, reconnecting...");
                    DB::reconnect();
                    $this->pdo = DB::connection();
                    $start = microtime(true);
                    $row = $this->pdo instanceof AsyncPostgresPdo
                        ? $this->pdo->runQueryFirstRow($pgSql, $positional, $positionalTypes, null, null, $start)
                        : (function () use ($sql): ?array {
                            $stmt = $this->pdo->prepare($sql);
                            $stmt->execute($this->bindings);
                            $res = $stmt->fetch();
                            return is_array($res) ? $res : null;
                        })();
                    DB::logQuery($sql, $this->bindings, microtime(true) - $start);
                    return $row;
                }
                DB::logQuery('FAILED: ' . $sql, $this->bindings, microtime(true) - $start);
                throw $e;
            }
        }

        $results = $this->get($columns);
        return $results[0] ?? null;
    }
    
    /**
     * 根据 ID 查找（对齐 Laravel Query\Builder::find）
     */
    public function find(int|string $id, array|string $columns = ['*']): ?array
    {
        return $this->where('id', '=', $id)->first($columns);
    }
    
    /**
     * 获取单个值
     */
    public function value(string $column): mixed
    {
        $result = $this->select($column)->first();
        return $result[$column] ?? null;
    }
    
    /**
     * 计数（对齐 Laravel Query\Builder::count）
     * 
     * 支持 DISTINCT：
     *   DB::table('users')->count()                              → SELECT COUNT(*) ...
     *   DB::table('logs')->distinct()->select('user_id')->count() → SELECT COUNT(DISTINCT "user_id") ...
     */
    public function count(string $columns = '*'): int
    {
        return $this->executeQuery(function() use ($columns) {
            // 如果设置了 DISTINCT 且指定了具体列（非 *），使用 COUNT(DISTINCT col)
            if ($this->distinct && $this->select !== ['*'] && count($this->select) === 1) {
                $col = $this->select[0];
                $countExpr = "COUNT(DISTINCT {$col})";
            } elseif ($this->distinct && $this->select !== ['*'] && count($this->select) > 1) {
                // 多列 DISTINCT: COUNT(DISTINCT col1, col2) — SQLite 不支持，用子查询
                $distinct = 'DISTINCT ' . implode(', ', $this->select);
                $innerSql = "SELECT {$distinct} FROM {$this->table}";
                $innerSql .= $this->buildJoinSql();
                $innerSql .= $this->buildWhereSql();
                $innerSql .= $this->buildGroupBySql();
                $innerSql .= $this->buildHavingSql();
                
                $sql = "SELECT COUNT(*) as count FROM ({$innerSql}) AS _distinct_count";
                
                $allBindings = array_merge($this->bindings, $this->havingBindings);
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($allBindings);
                $result = $stmt->fetch();
                return (int) $result['count'];
            } elseif ($columns !== '*') {
                $escaped = $this->escapeColumn($columns);
                $countExpr = $this->distinct ? "COUNT(DISTINCT {$escaped})" : "COUNT({$escaped})";
            } else {
                $countExpr = "COUNT(*)";
            }
            
            $sql = "SELECT {$countExpr} as count FROM {$this->table}";
            $sql .= $this->buildJoinSql();
            $sql .= $this->buildWhereSql();
            $sql .= $this->buildGroupBySql();
            $sql .= $this->buildHavingSql();
            
            $allBindings = array_merge($this->bindings, $this->havingBindings);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($allBindings);
            $result = $stmt->fetch();
            
            return (int) $result['count'];
        });
    }
    
    /**
     * 是否存在
     */
    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /**
     * 是否不存在（移植自 Laravel Query\Builder::doesntExist）
     */
    public function doesntExist(): bool
    {
        return !$this->exists();
    }
    
    /**
     * 求和
     * 
     * 用法: DB::table('orders')->where('status', 'paid')->sum('amount')
     */
    public function sum(string $column): float
    {
        return (float) $this->aggregate('SUM', $column);
    }
    
    /**
     * 最大值
     */
    public function max(string $column): mixed
    {
        return $this->aggregate('MAX', $column);
    }
    
    /**
     * 最小值
     */
    public function min(string $column): mixed
    {
        return $this->aggregate('MIN', $column);
    }
    
    /**
     * 平均值
     */
    public function avg(string $column): float
    {
        return (float) $this->aggregate('AVG', $column);
    }
    
    /**
     * 通用聚合查询
     */
    private function aggregate(string $function, string $column): mixed
    {
        return $this->executeQuery(function() use ($function, $column) {
            $escapedColumn = $this->escapeId($column);
            $sql = "SELECT {$function}({$escapedColumn}) as aggregate FROM {$this->table}";
            $sql .= $this->buildWhereSql();
            $sql .= $this->buildGroupBySql();
            $sql .= $this->buildHavingSql();
            
            $allBindings = array_merge($this->bindings, $this->havingBindings);
            
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($allBindings);
            $result = $stmt->fetch();
            
            return $result['aggregate'] ?? null;
        });
    }
    
    /**
     * 获取某一列的值组成数组
     * 
     * 用法: DB::table('users')->pluck('email')         → ['a@test.com', 'b@test.com']
     *       DB::table('users')->pluck('email', 'id')    → [1 => 'a@test.com', 2 => 'b@test.com']
     */
    public function pluck(string $column, ?string $key = null): array
    {
        if ($key) {
            $this->select = [$this->escapeId($column), $this->escapeId($key)];
        } else {
            $this->select = [$this->escapeId($column)];
        }
        
        $results = $this->get();
        
        if ($key) {
            $plucked = [];
            foreach ($results as $row) {
                $plucked[$row[$key]] = $row[$column];
            }
            return $plucked;
        }
        
        return array_column($results, $column);
    }
    
    /**
     * 分页查询（对齐 Laravel Query\Builder::paginate）
     * 
     * 用法: DB::table('users')->where('status', 1)->paginate(15, ['*'], 'page', 1)
     * 返回: ['data' => [...], 'total' => 100, 'per_page' => 15, 'current_page' => 1, 'last_page' => 7,
     *        'page' => 1, 'page_size' => 15, 'total_pages' => 7]
     */
    public function paginate(?int $perPage = 15, array|string $columns = ['*'], string $pageName = 'page', ?int $page = null): array
    {
        $perPage = max(1, $perPage ?? 15);
        $page = max(1, $page ?? 1);
        
        // 计算总数（需要保留 where 条件，不能被后续 limit/offset 污染）
        $total = $this->count();
        
        // 重置 bindings（count 已经消费了 bindings）
        $this->bindings = [];
        
        $lastPage = max(1, (int) ceil($total / $perPage));
        
        $this->limit($perPage)->offset(($page - 1) * $perPage);
        $data = $this->get($columns);
        
        return [
            'data'         => $data,
            'total'        => $total,
            'per_page'     => $perPage,
            'current_page' => $page,
            'last_page'    => $lastPage,
            'page'         => $page,
            'page_size'    => $perPage,
            'total_pages'  => $lastPage,
        ];
    }
    
    /**
     * 分块处理（对齐 Laravel Query\Builder::chunk）
     * 
     * 用法: DB::table('logs')->where('date', '>', '2026-01-01')->chunk(1000, function($rows, $page) {
     *           foreach ($rows as $row) { // 处理每条记录 }
     *       });
     * 
     * @param int $count 每批数量
     * @param callable $callback 回调函数，接收当前批次数据（及可选页码）。返回 false 停止遍历
     */
    public function chunk(int $count, callable $callback): bool
    {
        $page = 1;
        
        do {
            // 克隆 where 条件（避免 bindings 被消费后为空）
            $clonedWhere = $this->where;
            $clonedJoins = $this->joins;
            
            $this->bindings = [];
            $this->where = $clonedWhere;
            $this->joins = $clonedJoins;
            
            $this->limit($count)->offset(($page - 1) * $count);
            $results = $this->get();
            
            $countResults = count($results);
            
            if ($countResults === 0) {
                break;
            }
            
            if ($callback($results, $page) === false) {
                return false;
            }
            
            $page++;
        } while ($countResults === $count);
        
        return true;
    }
    
    /**
     * 按主键 ID 分块（对齐 Laravel Query\Builder::chunkById）
     * 
     * 用法: DB::table('users')->chunkById(1000, function($rows, $page) {
     *           foreach ($rows as $row) { // 处理每条记录 }
     *       });
     * 
     * 原理: WHERE id > 上一批最后ID LIMIT count（比 OFFSET 快很多）
     */
    public function chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        $column ??= 'id';
        $alias ??= $column;
        $lastId = 0;
        $page = 1;
        
        do {
            // 重置 bindings
            $clonedWhere = $this->where;
            $clonedJoins = $this->joins;
            
            $this->bindings = [];
            $this->where = $clonedWhere;
            $this->joins = $clonedJoins;
            
            // 添加 ID 条件
            $this->where($column, '>', $lastId);
            $this->orderBy($column, 'asc');
            $this->limit($count);
            $this->offset = null;
            
            $results = $this->get();
            $countResults = count($results);
            
            if ($countResults === 0) {
                break;
            }
            
            if ($callback($results, $page) === false) {
                return false;
            }
            
            // 记录最后一条的 ID
            $lastId = $results[$countResults - 1][$alias];
            
            // 移除本轮添加的 where 和 orderBy（保留原始条件）
            array_pop($this->where);
            array_pop($this->orderBy);
            $page++;
        } while ($countResults === $count);
        
        return true;
    }
    
    /**
     * 游标查询（Generator，每次只有一行在内存中，最省内存）
     * 
     * 用法: foreach (DB::table('logs')->cursor() as $row) {
     *           // 一次只有一行在内存中
     *       }
     * 
     * @return \Generator
     */
    public function cursor(): \Generator
    {
        return $this->executeQuery(function() {
            $sql = $this->buildSelectSql();
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($this->bindings);
            
            while ($row = $stmt->fetch()) {
                yield $row;
            }
        });
    }
    
    /**
     * 批量插入（分批执行，避免 SQL 过长或参数过多）
     * 
     * 用法: DB::table('logs')->insertBatch($thousandsOfRows, 500);
     * 
     * @param array $rows 二维数组，每个元素是一行数据
     * @param int $batchSize 每批插入条数，默认 500
     * @return int 插入总行数
     */
    public function insertBatch(array $rows, int $batchSize = 500): int
    {
        if (empty($rows)) {
            return 0;
        }
        
        $totalInserted = 0;
        $batches = array_chunk($rows, $batchSize);
        
        foreach ($batches as $batch) {
            $totalInserted += $this->executeQuery(function() use ($batch) {
                $columns = array_keys($batch[0]);
                $escapedColumns = implode(', ', array_map(fn($col) => $this->escapeId($col), $columns));
                $placeholderRow = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
                $placeholders = implode(', ', array_fill(0, count($batch), $placeholderRow));
                
                $sql = "INSERT INTO {$this->table} ({$escapedColumns}) VALUES {$placeholders}";
                
                $bindings = [];
                foreach ($batch as $row) {
                    foreach ($columns as $col) {
                        $bindings[] = $row[$col] ?? null;
                    }
                }
                
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($bindings);
                return $stmt->rowCount();
            });
        }
        
        return $totalInserted;
    }

    /**
     * 批量插入并忽略唯一键冲突（对齐 Laravel Query\Builder::insertOrIgnore，跨 MySQL / SQLite / PostgreSQL 方言）
     *
     * @param array<int, array<string, mixed>>|array<string, mixed> $values 单行或二维行数组
     * @param string|list<string> $conflictColumns PostgreSQL 可选冲突列（留空则 ON CONFLICT DO NOTHING）
     * @param int $batchSize 每批条数
     * @return int 实际插入行数
     */
    public function insertOrIgnore(array $values, string|array $conflictColumns = [], int $batchSize = 500): int
    {
        if (empty($values)) {
            return 0;
        }
        $rows = array_is_list($values) ? $values : [$values];
        $columns = array_keys($rows[0]);
        $conflictCols = is_array($conflictColumns)
            ? array_values(array_filter($conflictColumns, static fn ($c) => is_string($c) && $c !== ''))
            : ($conflictColumns !== '' ? [$conflictColumns] : []);

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $totalInserted = 0;

        foreach (array_chunk($rows, $batchSize) as $batch) {
            $totalInserted += $this->executeQuery(function () use ($batch, $columns, $conflictCols, $driver): int {
                $escapedColumns = implode(', ', array_map(fn ($col) => $this->escapeId($col), $columns));
                $placeholderRow = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
                $placeholders = implode(', ', array_fill(0, count($batch), $placeholderRow));

                if ($driver === 'mysql') {
                    $sql = "INSERT IGNORE INTO {$this->table} ({$escapedColumns}) VALUES {$placeholders}";
                } elseif ($driver === 'sqlite') {
                    $sql = "INSERT OR IGNORE INTO {$this->table} ({$escapedColumns}) VALUES {$placeholders}";
                } else {
                    $target = $conflictCols !== []
                        ? ' (' . implode(', ', array_map(fn ($c) => $this->escapeId($c), $conflictCols)) . ')'
                        : '';
                    $sql = "INSERT INTO {$this->table} ({$escapedColumns}) VALUES {$placeholders} ON CONFLICT{$target} DO NOTHING";
                }
                $this->lastExecutedSql = $sql;

                $bindings = [];
                foreach ($batch as $row) {
                    foreach ($columns as $col) {
                        $bindings[] = $row[$col] ?? null;
                    }
                }

                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($bindings);
                return $stmt->rowCount();
            });
        }

        return $totalInserted;
    }
    
    /**
     * 批量更新（按主键逐条更新，分批执行）
     * 
     * 用法: DB::table('users')->updateBatch([
     *          ['id' => 1, 'status' => 'vip', 'score' => 100],
     *          ['id' => 2, 'status' => 'normal', 'score' => 50],
     *       ], 'id');
     * 
     * @param array $rows 二维数组，每行必须包含主键
     * @param string $keyColumn 主键列名
     * @param int $batchSize 每批条数
     * @return int 更新总行数
     */
    public function updateBatch(array $rows, string $keyColumn = 'id', int $batchSize = 500): int
    {
        if (empty($rows)) {
            return 0;
        }
        
        $totalUpdated = 0;
        $batches = array_chunk($rows, $batchSize);
        
        foreach ($batches as $batch) {
            // 使用事务包裹每批更新
            DB::beginTransaction();
            try {
                foreach ($batch as $row) {
                    if (!isset($row[$keyColumn])) {
                        continue;
                    }
                    
                    $keyValue = $row[$keyColumn];
                    $updateData = $row;
                    unset($updateData[$keyColumn]);
                    
                    if (empty($updateData)) {
                        continue;
                    }
                    
                    $sets = [];
                    $bindings = [];
                    foreach ($updateData as $col => $val) {
                        $sets[] = $this->escapeId($col) . ' = ?';
                        $bindings[] = $val;
                    }
                    $bindings[] = $keyValue;
                    
                    $sql = "UPDATE {$this->table} SET " . implode(', ', $sets)
                         . " WHERE " . $this->escapeId($keyColumn) . " = ?";
                    
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute($bindings);
                    $totalUpdated += $stmt->rowCount();
                }
                
                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
        }
        
        return $totalUpdated;
    }
    
    /**
     * 批量 Upsert（存在则更新，不存在则插入）
     * 
     * 用法: DB::table('users')->upsertBatch([
     *          ['email' => 'a@test.com', 'name' => 'A', 'score' => 100],
     *          ['email' => 'b@test.com', 'name' => 'B', 'score' => 50],
     *       ], 'email', ['name', 'score']);
     * 
     * @param array $rows 要插入/更新的数据
     * @param string|array $uniqueColumns 唯一键列（用于判断冲突）
     * @param array $updateColumns 冲突时要更新的列（为空则更新所有非唯一列）
     * @param int $batchSize 每批条数
     * @return int 影响行数
     */
    /**
     * 单行或批量 Upsert（对齐 Laravel Query\Builder::upsert，跨 MySQL / SQLite / PostgreSQL 兼容）
     *
     * $update 支持混合写法：
     *   - 整数键列名：`'reason'` → 用本次新值覆盖（`VALUES(reason)` / `excluded.reason`）
     *   - 关联键 + UpsertValue：`['total_count' => DB::upsertIncrement(), 'first_seen_at' => DB::upsertMin()]`
     *   - 关联键 + RawExpression：`['pts' => DB::raw('pts + ?', [1])]`
     *   - 关联键 + 标量常量：`['status' => 'active']`
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        if (empty($values)) {
            return 0;
        }
        $rows = array_is_list($values) ? $values : [$values];
        return $this->upsertBatch($rows, $uniqueBy, $update ?? []);
    }

    public function upsertBatch(array $rows, string|array $uniqueColumns, array $updateColumns = [], int $batchSize = 500): int
    {
        if (empty($rows)) {
            return 0;
        }

        $uniqueColumns = is_array($uniqueColumns) ? $uniqueColumns : [$uniqueColumns];
        $columns = array_keys($rows[0]);

        // 如果没指定更新列，则更新除唯一键外的所有列
        if (empty($updateColumns)) {
            $updateColumns = array_values(array_diff($columns, $uniqueColumns));
        }

        $pdo = $this->pdo;
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        $totalAffected = 0;
        $batches = array_chunk($rows, $batchSize);

        foreach ($batches as $batch) {
            $totalAffected += $this->executeQuery(function() use ($batch, $columns, $uniqueColumns, $updateColumns, $driver) {
                $escapedColumns = implode(', ', array_map(fn($c) => $this->escapeId($c), $columns));
                $placeholderRow = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
                $placeholders = implode(', ', array_fill(0, count($batch), $placeholderRow));

                $setParts = [];
                $updateBindings = [];
                foreach ($updateColumns as $k => $v) {
                    if (is_int($k)) {
                        $col = (string)$v;
                        $escaped = $this->escapeId($col);
                        [$frag, $b] = UpsertValue::overwrite()->compile($driver, $this->table, $escaped);
                        $setParts[] = "{$escaped} = {$frag}";
                        $updateBindings = array_merge($updateBindings, $b);
                    } else {
                        $escaped = $this->escapeId((string)$k);
                        if ($v instanceof UpsertValue) {
                            [$frag, $b] = $v->compile($driver, $this->table, $escaped);
                            $setParts[] = "{$escaped} = {$frag}";
                            $updateBindings = array_merge($updateBindings, $b);
                        } elseif ($v instanceof RawExpression) {
                            $setParts[] = "{$escaped} = {$v->expression}";
                            $updateBindings = array_merge($updateBindings, $v->bindings);
                        } else {
                            $setParts[] = "{$escaped} = ?";
                            $updateBindings[] = $v;
                        }
                    }
                }
                $updateSets = implode(', ', $setParts);

                if ($driver === 'mysql') {
                    $sql = "INSERT INTO {$this->table} ({$escapedColumns}) VALUES {$placeholders}"
                         . " ON DUPLICATE KEY UPDATE {$updateSets}";
                } else {
                    $uniqueEscaped = implode(', ', array_map(fn($c) => $this->escapeId($c), $uniqueColumns));
                    $sql = "INSERT INTO {$this->table} ({$escapedColumns}) VALUES {$placeholders}"
                         . " ON CONFLICT ({$uniqueEscaped}) DO UPDATE SET {$updateSets}";
                }
                $this->lastExecutedSql = $sql;

                $bindings = [];
                foreach ($batch as $row) {
                    foreach ($columns as $col) {
                        $bindings[] = $row[$col] ?? null;
                    }
                }
                $bindings = array_merge($bindings, $updateBindings);

                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($bindings);
                return $stmt->rowCount();
            });
        }

        return $totalAffected;
    }
    
    /**
     * 原始 SELECT 表达式（移植自 Laravel Query\Builder::selectRaw，支持绑定参数）
     * 
     * 用法: ->selectRaw('COUNT(*) as cnt, status')->groupBy('status')
     */
    public function selectRaw(string $expression, array $bindings = []): self
    {
        $this->select = [$expression];
        $this->selectBindings = array_values($bindings);
        return $this;
    }
    
    /**
     * 插入数据（移植自 Laravel Query\Builder::insert，同时支持单行关联数组与多行二维数组）
     */
    public function insert(array $values): int|bool
    {
        if (empty($values)) {
            return true;
        }

        // Laravel 兼容：传入多行列表 [[...], [...]] 自动分批批量写入
        if (array_is_list($values) && is_array($values[0] ?? null)) {
            return $this->insertBatch($values) >= 0;
        }

        return $this->executeQuery(function() use ($values) {
            $columns = implode(', ', array_map(fn($col) => $this->escapeId($col), array_keys($values)));
            $placeholders = implode(', ', array_fill(0, count($values), '?'));
            
            $sql = "INSERT INTO {$this->table} ({$columns}) VALUES ({$placeholders})";
            $this->lastExecutedSql = $sql;
            
            $stmt = $this->pdo->prepare($sql);
            $res = $stmt->execute(array_values($values));
            if (!$res) {
                return false;
            }
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                return true;
            }
            $lastId = $this->pdo->lastInsertId();
            return ($lastId && is_numeric($lastId) && (int)$lastId > 0) ? (int)$lastId : true;
        });
    }

    /**
     * 存在则更新、不存在则插入（移植自 Laravel Query\Builder::updateOrInsert）
     */
    public function updateOrInsert(array $attributes, array $values = []): bool
    {
        $check = new self($this->pdo, trim(str_replace(['`', '"'], '', $this->table)));
        foreach ($attributes as $k => $v) {
            $check->where((string) $k, $v);
        }
        if (!$check->exists()) {
            return (bool) (new self($this->pdo, trim(str_replace(['`', '"'], '', $this->table))))
                ->insert(array_merge($attributes, $values));
        }
        if (empty($values)) {
            return true;
        }
        $upd = new self($this->pdo, trim(str_replace(['`', '"'], '', $this->table)));
        foreach ($attributes as $k => $v) {
            $upd->where((string) $k, $v);
        }
        return $upd->update($values) >= 0;
    }
    
    /**
     * 插入并返回 ID（对齐 Laravel Query\Builder::insertGetId，PostgreSQL 使用原子 RETURNING）
     */
    public function insertGetId(array $values, ?string $sequence = null): string
    {
        $idColumn = $sequence ?? 'id';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            return (string) $this->executeQuery(function() use ($values, $idColumn): string {
                $columns = implode(', ', array_map(fn($col) => $this->escapeId($col), array_keys($values)));
                $placeholders = implode(', ', array_fill(0, count($values), '?'));
                $escapedId = $this->escapeId($idColumn);

                $sql = "INSERT INTO {$this->table} ({$columns}) VALUES ({$placeholders}) RETURNING {$escapedId}";
                $this->lastExecutedSql = $sql;

                $stmt = $this->pdo->prepare($sql);
                $stmt->execute(array_values($values));
                $id = $stmt->fetchColumn();
                return $id !== false && $id !== null ? (string) $id : (string) $this->pdo->lastInsertId();
            });
        }

        $this->insert($values);
        return (string) $this->pdo->lastInsertId();
    }
    
    /**
     * 更新数据（对齐 Laravel Query\Builder::update）
     */
    public function update(array $values): int
    {
        return $this->executeQuery(function() use ($values) {
            $sets = [];
            $bindings = [];
            
            foreach ($values as $column => $value) {
                // 转义列名防止注入；支持 DB::raw(...) 原始原子表达式
                if ($value instanceof RawExpression) {
                    $sets[] = $this->escapeId($column) . ' = ' . $value->expression;
                    $bindings = array_merge($bindings, $value->bindings);
                } else {
                    $sets[] = $this->escapeId($column) . " = ?";
                    $bindings[] = $value;
                }
            }
            
            $sql = "UPDATE {$this->table} SET " . implode(', ', $sets);
            $sql .= $this->buildWhereSql();
            $this->lastExecutedSql = $sql;
            
            $bindings = array_merge($bindings, $this->bindings);
            
            $stmt = $this->pdo->prepare($sql);
            $this->bindValues($stmt, $bindings);
            $stmt->execute();
            
            return $stmt->rowCount();
        });
    }

    /**
     * 按值类型绑定参数（移植自 Laravel Connection::bindValues，避免 PDO SQLite 将 int 绑定为 string 导致 `CASE WHEN ? = 99` 失配）
     *
     * @param array<int|string, mixed> $bindings
     */
    private function bindValues(\PDOStatement $stmt, array $bindings): void
    {
        foreach ($bindings as $key => $value) {
            $stmt->bindValue(
                is_string($key) ? $key : $key + 1,
                $value,
                match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    is_null($value) => PDO::PARAM_NULL,
                    is_resource($value) => PDO::PARAM_LOB,
                    default => PDO::PARAM_STR,
                }
            );
        }
    }
    
    /**
     * 删除数据（对齐 Laravel Query\Builder::delete）
     */
    public function delete(int|string|null $id = null): int
    {
        if ($id !== null) {
            $this->where('id', '=', $id);
        }

        return $this->executeQuery(function() {
            $sql = "DELETE FROM {$this->table}";
            $sql .= $this->buildWhereSql();
            $this->lastExecutedSql = $sql;
            
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($this->bindings);
            
            return $stmt->rowCount();
        });
    }
    
    /**
     * 清空表（TRUNCATE）
     * 
     * 注意：TRUNCATE 会：
     * 1. 清空表中所有数据
     * 2. 重置自增ID
     * 3. 不能使用 WHERE 条件
     * 4. 不能回滚（在某些数据库中）
     */
    public function truncate(): bool
    {
        return $this->executeQuery(function() {
            // SQLite 不支持 TRUNCATE，使用 DELETE + 重置自增序列
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            
            if ($driver === 'sqlite') {
                // SQLite: 删除所有数据并重置自增
                // 注意：$this->table 已在构造函数中转义
                $stmt1 = $this->pdo->prepare("DELETE FROM {$this->table}");
                $stmt1->execute();
                
                // 从 sqlite_sequence 表中删除自增记录
                // 需要去掉引号来匹配 sqlite_sequence 中的表名
                $tableName = trim($this->table, '"');
                $stmt2 = $this->pdo->prepare("DELETE FROM sqlite_sequence WHERE name = ?");
                $stmt2->execute([$tableName]);
                
                return true;
            } elseif ($driver === 'pgsql') {
                // PostgreSQL: TRUNCATE TABLE ... RESTART IDENTITY 重置自增序列
                $stmt = $this->pdo->prepare("TRUNCATE TABLE {$this->table} RESTART IDENTITY");
                return $stmt->execute();
            } else {
                // MySQL: 使用 TRUNCATE
                $stmt = $this->pdo->prepare("TRUNCATE TABLE {$this->table}");
                return $stmt->execute();
            }
        });
    }
    
    /**
     * 自增（移植自 Laravel Query\Builder::increment，支持原子附带更新额外列 $extra）
     *
     * @param array<string, mixed> $extra
     */
    public function increment(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->executeQuery(function () use ($column, $amount, $extra): int {
            $escapedColumn = $this->escapeId($column);
            $sets = ["{$escapedColumn} = {$escapedColumn} + ?"];
            $bindings = [$amount];

            foreach ($extra as $col => $val) {
                if ($val instanceof RawExpression) {
                    $sets[] = $this->escapeId((string) $col) . ' = ' . $val->expression;
                    $bindings = array_merge($bindings, $val->bindings);
                } else {
                    $sets[] = $this->escapeId((string) $col) . ' = ?';
                    $bindings[] = $val;
                }
            }

            $sql = "UPDATE {$this->table} SET " . implode(', ', $sets);
            $sql .= $this->buildWhereSql();
            $this->lastExecutedSql = $sql;

            $bindings = array_merge($bindings, $this->bindings);

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);

            return $stmt->rowCount();
        });
    }

    /**
     * 自减（移植自 Laravel Query\Builder::decrement，支持原子附带更新额外列 $extra）
     *
     * @param array<string, mixed> $extra
     */
    public function decrement(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->increment($column, -$amount, $extra);
    }
    
    /**
     * 构建 SELECT SQL
     */
    private function buildSelectSql(): string
    {
        $sql = ($this->distinct ? 'SELECT DISTINCT ' : 'SELECT ')
            . implode(', ', $this->select)
            . " FROM {$this->table}";

        if ($this->forceIndex !== null && $this->forceIndex !== '') {
            $sql .= $this->buildIndexHint();
        }
        if ($this->joins !== []) {
            $sql .= $this->buildJoinSql();
        }
        if ($this->where !== []) {
            $sql .= $this->buildWhereSql();
        } else {
            $this->bindings = [];
        }
        if ($this->selectBindings !== []) {
            $this->bindings = array_merge($this->selectBindings, $this->bindings);
        }
        if ($this->groupBy !== []) {
            $sql .= $this->buildGroupBySql();
        }
        if ($this->having !== []) {
            $sql .= $this->buildHavingSql();
        }
        if ($this->orderBy !== []) {
            $sql .= $this->buildOrderBySql();
        }
        if ($this->limit !== null || $this->offset !== null) {
            $sql .= $this->buildLimitSql();
        }
        if ($this->lock !== null) {
            $sql .= $this->buildLockSql();
        }

        return $sql;
    }

    private function buildLockSql(): string
    {
        if ($this->lock === null || $this->driver === 'sqlite') {
            return '';
        }
        return match ($this->lock) {
            'update' => ' FOR UPDATE',
            'share'  => ' FOR SHARE',
            default  => '',
        };
    }
    
    /**
     * 构建 JOIN SQL
     */
    private function buildJoinSql(): string
    {
        if (empty($this->joins)) {
            return '';
        }
        
        $sql = '';
        foreach ($this->joins as $join) {
            $sql .= " {$join['type']} {$join['table']} ON {$join['col1']} {$join['operator']} {$join['col2']}";
        }
        
        return $sql;
    }
    
    /**
     * 构建 WHERE SQL
     */
    private function buildWhereSql(): string
    {
        if ($this->where === []) {
            $this->bindings = [];
            return '';
        }

        // Fast path for the 90% single simple predicate (e.g. WHERE "id" = ?)
        if (count($this->where) === 1) {
            $c = $this->where[0];
            if (empty($c['nested']) && empty($c['raw'])) {
                $op = $c['operator'];
                if ($op !== 'IN' && $op !== 'NOT IN' && $op !== 'BETWEEN' && $op !== 'NOT BETWEEN' && $op !== 'IS NULL' && $op !== 'IS NOT NULL') {
                    $this->bindings = [$c['value']];
                    return " WHERE {$c['column']} {$op} ?";
                }
            }
        }

        // 每次构建 WHERE 时重置 bindings，避免重连重试时重复追加
        $this->bindings = [];
        $conditions = [];
        
        foreach ($this->where as $i => $condition) {
            $type = $i === 0 ? 'WHERE' : $condition['type'];
            
            // 嵌套分组条件 → AND/OR (col1 = ? OR col2 = ?)
            if (!empty($condition['nested'])) {
                $subParts = [];
                foreach ($condition['nested'] as $j => $sub) {
                    $subType = $j === 0 ? '' : $sub['type'] . ' ';
                    
                    if (!empty($sub['raw'])) {
                        $subParts[] = $subType . $sub['expression'];
                        $this->bindings = array_merge($this->bindings, $sub['bindings'] ?? []);
                    } elseif ($sub['operator'] === 'IN' || $sub['operator'] === 'NOT IN') {
                        $placeholders = implode(', ', array_fill(0, count($sub['value']), '?'));
                        $subParts[] = "{$subType}{$sub['column']} {$sub['operator']} ({$placeholders})";
                        $this->bindings = array_merge($this->bindings, $sub['value']);
                    } elseif ($sub['operator'] === 'IS NULL' || $sub['operator'] === 'IS NOT NULL') {
                        $subParts[] = "{$subType}{$sub['column']} {$sub['operator']}";
                    } elseif ($sub['operator'] === 'BETWEEN' || $sub['operator'] === 'NOT BETWEEN') {
                        $subParts[] = "{$subType}{$sub['column']} {$sub['operator']} ? AND ?";
                        $this->bindings[] = $sub['value'][0];
                        $this->bindings[] = $sub['value'][1];
                    } else {
                        $subParts[] = "{$subType}{$sub['column']} {$sub['operator']} ?";
                        $this->bindings[] = $sub['value'];
                    }
                }
                $conditions[] = "{$type} (" . implode(' ', $subParts) . ")";
                continue;
            }
            
            // 原始表达式
            if (!empty($condition['raw'])) {
                $conditions[] = "{$type} {$condition['expression']}";
                $this->bindings = array_merge($this->bindings, $condition['bindings'] ?? []);
                continue;
            }
            
            if ($condition['operator'] === 'IN' || $condition['operator'] === 'NOT IN') {
                $placeholders = implode(', ', array_fill(0, count($condition['value']), '?'));
                $conditions[] = "{$type} {$condition['column']} {$condition['operator']} ({$placeholders})";
                $this->bindings = array_merge($this->bindings, $condition['value']);
            } elseif ($condition['operator'] === 'BETWEEN' || $condition['operator'] === 'NOT BETWEEN') {
                $conditions[] = "{$type} {$condition['column']} {$condition['operator']} ? AND ?";
                $this->bindings[] = $condition['value'][0];
                $this->bindings[] = $condition['value'][1];
            } elseif ($condition['operator'] === 'IS NULL' || $condition['operator'] === 'IS NOT NULL') {
                $conditions[] = "{$type} {$condition['column']} {$condition['operator']}";
            } else {
                $conditions[] = "{$type} {$condition['column']} {$condition['operator']} ?";
                $this->bindings[] = $condition['value'];
            }
        }
        
        return ' ' . implode(' ', $conditions);
    }
    
    /**
     * 构建 ORDER BY SQL
     */
    private function buildOrderBySql(): string
    {
        if ($this->orderBy === []) {
            return '';
        }

        if ($this->orderByBindings !== []) {
            $this->bindings = array_merge($this->bindings, $this->orderByBindings);
        }

        if (count($this->orderBy) === 1) {
            $o = $this->orderBy[0];
            $rawDir = (string) $o[1];
            if ($rawDir === 'ASC' || $rawDir === 'DESC') {
                return " ORDER BY {$o[0]} {$rawDir}";
            }
            $dir = trim($rawDir);
            return $dir === '' ? " ORDER BY {$o[0]}" : " ORDER BY {$o[0]} {$dir}";
        }

        // 空 direction（orderByRaw 写入的原始表达式）只输出表达式本身，不补方向
        $orders = [];
        foreach ($this->orderBy as $order) {
            $dir = trim((string) $order[1]);
            $orders[] = $dir === '' ? $order[0] : "{$order[0]} {$dir}";
        }
        return ' ORDER BY ' . implode(', ', $orders);
    }
    
    /**
     * 构建 GROUP BY SQL
     */
    private function buildGroupBySql(): string
    {
        if (empty($this->groupBy)) {
            return '';
        }
        
        return ' GROUP BY ' . implode(', ', $this->groupBy);
    }
    
    /**
     * 构建 HAVING SQL
     */
    private function buildHavingSql(): string
    {
        if (empty($this->having)) {
            return '';
        }
        
        $conditions = [];
        
        foreach ($this->having as $i => $condition) {
            $prefix = $i === 0 ? 'HAVING' : ($condition['type'] ?? 'AND');
            if (!empty($condition['raw'])) {
                $conditions[] = "{$prefix} {$condition['expression']}";
                $this->havingBindings = array_merge($this->havingBindings, $condition['bindings'] ?? []);
            } else {
                $conditions[] = "{$prefix} {$condition['column']} {$condition['operator']} ?";
                $this->havingBindings[] = $condition['value'];
            }
        }
        
        // 将 having bindings 合并到主 bindings 中
        $this->bindings = array_merge($this->bindings, $this->havingBindings);
        $this->havingBindings = [];
        
        return ' ' . implode(' ', $conditions);
    }
    
    /**
     * 构建 LIMIT SQL
     */
    private function buildLimitSql(): string
    {
        $sql = '';
        
        if ($this->limit !== null) {
            $sql .= " LIMIT {$this->limit}";
        }
        
        if ($this->offset !== null) {
            $sql .= " OFFSET {$this->offset}";
        }
        
        return $sql;
    }
    
    /**
     * 获取完整的 SQL（用于调试）
     */
    public function toSql(): string
    {
        return $this->buildSelectSql();
    }
    
    /**
     * 魔术方法：转换为字符串
     * 
     * 使得查询对象可以直接当字符串使用
     */
    public function __toString(): string
    {
        return $this->toSql();
    }
    
    /**
     * 获取绑定参数（用于调试）
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }
}
