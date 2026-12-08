<?php

declare(strict_types=1);

/**
 * Schema 构建器
 * 
 * 用于创建和修改数据库表结构
 */

namespace OmniPHP\Database;

use PDO;

class Schema
{
    /**
     * 创建表
     */
    public static function create(string $table, callable $callback): void
    {
        $blueprint = new Blueprint($table);
        $callback($blueprint);
        
        $sql = $blueprint->toSql();
        DB::statement($sql);
        
        // 创建索引（复用 createIndex 自带 hasIndex 幂等判断，重复执行不报错）
        foreach ($blueprint->getIndexes() as $idx) {
            self::createIndex($table, $idx['columns'], $idx['name'], (bool)$idx['unique']);
        }
    }
    
    /**
     * 修改表（自动跳过已存在的列和索引，不会报错或丢数据）
     */
    public static function table(string $table, callable $callback): void
    {
        $blueprint = new Blueprint($table, 'alter');
        $callback($blueprint);
        
        $operations = $blueprint->getAlterOperations();
        
        foreach ($operations as $op) {
            switch ($op['type']) {
                case 'add_column':
                    if (!self::hasColumn($table, $op['column'])) {   // 已存在跳过（幂等）
                        DB::statement($op['sql']);
                    }
                    break;
                case 'add_index':
                    if (!self::hasIndex($table, $op['index'])) {     // 已存在跳过（幂等）
                        DB::statement($op['sql']);
                    }
                    break;
                // drop / rename 委托给健壮的静态实现：含 SQLite 老版本重建表兜底 + 内部存在性 guard，
                // 比裸 ALTER 稳。Blueprint 实例方法只负责"记录意图"，执行落到 Schema:: 静态版。
                case 'drop_column':
                    self::dropColumn($table, $op['column']);
                    break;
                case 'drop_index':
                    self::dropIndex($table, $op['index']);
                    break;
                case 'rename_column':
                    self::renameColumn($table, $op['from'], $op['to']);
                    break;
                default:
                    DB::statement($op['sql']);
            }
        }
    }
    
    /**
     * 删除表
     */
    public static function drop(string $table): void
    {
        $escapedTable = DB::escapeIdentifier($table);
        DB::statement("DROP TABLE IF EXISTS {$escapedTable}");
    }
    
    /**
     * 删除表（如果存在）
     */
    public static function dropIfExists(string $table): void
    {
        self::drop($table);
    }
    
    /**
     * 删除列（对齐 Laravel Schema::dropColumns()，兼容旧版 SQLite）
     */
    public static function dropColumns(string $table, string|array $columns): void
    {
        $columns = is_array($columns) ? $columns : [$columns];
        
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        
        if ($driver === 'mysql' || $driver === 'pgsql') {
            foreach ($columns as $col) {
                if (self::hasColumn($table, $col)) {
                    $escapedTable = DB::escapeIdentifier($table);
                    $escapedCol = DB::escapeIdentifier($col);
                    $ifExists = $driver === 'pgsql' ? 'IF EXISTS ' : '';
                    DB::statement("ALTER TABLE {$escapedTable} DROP COLUMN {$ifExists}{$escapedCol}");
                }
            }
            return;
        }
        
        // SQLite: 通过重建表来删除列
        $cleanTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        
        // 1. 获取当前表的所有列信息
        $stmt = $pdo->prepare("PRAGMA table_info({$cleanTable})");
        $stmt->execute();
        $allColumns = $stmt->fetchAll();
        
        // 2. 过滤掉要删除的列
        $keepColumns = [];
        $columnDefs = [];
        foreach ($allColumns as $col) {
            if (in_array($col['name'], $columns)) {
                continue; // 跳过要删除的列
            }
            $keepColumns[] = $col['name'];
            
            // 重建列定义
            $def = DB::escapeIdentifier($col['name']) . ' ' . $col['type'];
            if ($col['notnull']) {
                $def .= ' NOT NULL';
            }
            if ($col['dflt_value'] !== null) {
                $def .= ' DEFAULT ' . $col['dflt_value'];
            }
            if ($col['pk']) {
                $def .= ' PRIMARY KEY AUTOINCREMENT';
            }
            $columnDefs[] = $def;
        }
        
        if (empty($keepColumns)) {
            return; // 不能删除所有列
        }
        
        $escapedTable = DB::escapeIdentifier($table);
        $tempTable = DB::escapeIdentifier($cleanTable . '_backup_' . time());
        $keepColumnsEscaped = implode(', ', array_map(fn($c) => DB::escapeIdentifier($c), $keepColumns));
        $columnDefsStr = implode(', ', $columnDefs);
        
        // 3. 创建临时表 → 复制数据 → 删除旧表 → 重命名
        // 必须在事务中执行，防止中途失败导致数据丢失（如 DROP 后 RENAME 前崩溃）
        DB::transaction(function() use ($tempTable, $columnDefsStr, $keepColumnsEscaped, $escapedTable) {
            DB::statement("CREATE TABLE {$tempTable} ({$columnDefsStr})");
            DB::statement("INSERT INTO {$tempTable} ({$keepColumnsEscaped}) SELECT {$keepColumnsEscaped} FROM {$escapedTable}");
            DB::statement("DROP TABLE {$escapedTable}");
            DB::statement("ALTER TABLE {$tempTable} RENAME TO {$escapedTable}");
        });
    }
    
    /**
     * @deprecated 请使用对齐 Laravel 的 Schema::dropColumns()
     */
    public static function dropColumn(string $table, string|array $columns): void
    {
        self::dropColumns($table, $columns);
    }

    /**
     * 重命名表（对齐 Laravel Schema::rename()）
     */
    public static function rename(string $from, string $to): void
    {
        $escapedFrom = DB::escapeIdentifier($from);
        $escapedTo = DB::escapeIdentifier($to);
        DB::statement("ALTER TABLE {$escapedFrom} RENAME TO {$escapedTo}");
    }

    /**
     * 检查表是否同时存在全部指定列（对齐 Laravel Schema::hasColumns()）
     *
     * @param list<string> $columns
     */
    public static function hasColumns(string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            if (!self::hasColumn($table, $column)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 重命名列（兼容旧版 SQLite）
     * 
     * SQLite 3.25.0+ 支持 ALTER TABLE RENAME COLUMN
     * 旧版 SQLite 通过重建表实现
     */
    public static function renameColumn(string $table, string $from, string $to): void
    {
        if (!self::hasColumn($table, $from)) {
            return; // 原列不存在，跳过
        }
        
        if (self::hasColumn($table, $to)) {
            return; // 目标列已存在，跳过
        }
        
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $escapedTable = DB::escapeIdentifier($table);
        $escapedFrom = DB::escapeIdentifier($from);
        $escapedTo = DB::escapeIdentifier($to);
        
        if ($driver === 'pgsql') {
            DB::statement("ALTER TABLE {$escapedTable} RENAME COLUMN {$escapedFrom} TO {$escapedTo}");
            return;
        }

        if ($driver === 'mysql') {
            // MySQL: 需要获取列类型来 CHANGE COLUMN
            $cleanTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
            $cleanFrom = preg_replace('/[^a-zA-Z0-9_]/', '', $from);
            
            $stmt = $pdo->prepare(
                "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
            );
            $stmt->execute([$cleanTable, $cleanFrom]);
            $colInfo = $stmt->fetch();
            
            if ($colInfo) {
                $colType = $colInfo['COLUMN_TYPE'];
                $nullable = $colInfo['IS_NULLABLE'] === 'YES' ? 'NULL' : 'NOT NULL';
                $default = $colInfo['COLUMN_DEFAULT'] !== null ? "DEFAULT " . $pdo->quote($colInfo['COLUMN_DEFAULT']) : '';
                
                DB::statement("ALTER TABLE {$escapedTable} CHANGE COLUMN {$escapedFrom} {$escapedTo} {$colType} {$nullable} {$default}");
            }
        } else {
            // SQLite: 尝试 RENAME COLUMN（3.25.0+），失败则重建表
            try {
                DB::statement("ALTER TABLE {$escapedTable} RENAME COLUMN {$escapedFrom} TO {$escapedTo}");
            } catch (\Exception $e) {
                // 旧版 SQLite: 重建表
                $cleanTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
                
                $stmt = $pdo->prepare("PRAGMA table_info({$cleanTable})");
                $stmt->execute();
                $allColumns = $stmt->fetchAll();
                
                $oldColumns = [];
                $newColumnDefs = [];
                $newColumns = [];
                
                foreach ($allColumns as $col) {
                    $oldColumns[] = DB::escapeIdentifier($col['name']);
                    
                    $newName = $col['name'] === $from ? $to : $col['name'];
                    $newColumns[] = DB::escapeIdentifier($newName);
                    
                    $def = DB::escapeIdentifier($newName) . ' ' . $col['type'];
                    if ($col['notnull']) $def .= ' NOT NULL';
                    if ($col['dflt_value'] !== null) $def .= ' DEFAULT ' . $col['dflt_value'];
                    if ($col['pk']) $def .= ' PRIMARY KEY AUTOINCREMENT';
                    $newColumnDefs[] = $def;
                }
                
                $tempTable = DB::escapeIdentifier($cleanTable . '_rename_' . time());
                $oldColStr = implode(', ', $oldColumns);
                $newColStr = implode(', ', $newColumns);
                $defStr = implode(', ', $newColumnDefs);
                
                DB::statement("CREATE TABLE {$tempTable} ({$defStr})");
                DB::statement("INSERT INTO {$tempTable} ({$newColStr}) SELECT {$oldColStr} FROM {$escapedTable}");
                DB::statement("DROP TABLE {$escapedTable}");
                DB::statement("ALTER TABLE {$tempTable} RENAME TO {$escapedTable}");
            }
        }
    }
    
    /**
     * 拆分 schema.table（如 core.users -> ['core', 'users']；users -> [null, 'users']）
     *
     * @return array{0: ?string, 1: string}
     */
    private static function splitSchemaTable(string $table): array
    {
        if (str_contains($table, '.')) {
            [$schema, $tbl] = explode('.', $table, 2);
            return [
                (string) preg_replace('/[^a-zA-Z0-9_]/', '', $schema),
                (string) preg_replace('/[^a-zA-Z0-9_]/', '', $tbl),
            ];
        }
        return [null, (string) preg_replace('/[^a-zA-Z0-9_]/', '', $table)];
    }

    /**
     * 检查表是否存在
     */
    public static function hasTable(string $table): bool
    {
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        
        // 过滤表名防止注入
        [$schema, $cleanTable] = self::splitSchemaTable($table);
        
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute([$cleanTable]);
            return count($stmt->fetchAll()) > 0;
        } elseif ($driver === 'mysql') {
            $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
            $stmt->execute([$cleanTable]);
            return count($stmt->fetchAll()) > 0;
        } elseif ($driver === 'pgsql') {
            if ($schema !== null && $schema !== '') {
                $stmt = $pdo->prepare(
                    "SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name = ? LIMIT 1"
                );
                $stmt->execute([$schema, $cleanTable]);
            } else {
                $stmt = $pdo->prepare(
                    "SELECT table_name FROM information_schema.tables WHERE table_schema = ANY(current_schemas(false)) AND table_name = ? LIMIT 1"
                );
                $stmt->execute([$cleanTable]);
            }
            return count($stmt->fetchAll()) > 0;
        }
        
        return false;
    }
    
    /**
     * 检查列是否存在
     */
    public static function hasColumn(string $table, string $column): bool
    {
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        
        [$schema, $cleanTable] = self::splitSchemaTable($table);
        $cleanColumn = (string) preg_replace('/[^a-zA-Z0-9_]/', '', $column);
        
        try {
            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare("PRAGMA table_info({$cleanTable})");
                $stmt->execute();
                $columns = $stmt->fetchAll();
                foreach ($columns as $col) {
                    if ($col['name'] === $cleanColumn) {
                        return true;
                    }
                }
                return false;
            } elseif ($driver === 'mysql') {
                $stmt = $pdo->prepare(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
                );
                $stmt->execute([$cleanTable, $cleanColumn]);
                return count($stmt->fetchAll()) > 0;
            } elseif ($driver === 'pgsql') {
                if ($schema !== null && $schema !== '') {
                    $stmt = $pdo->prepare(
                        "SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ? LIMIT 1"
                    );
                    $stmt->execute([$schema, $cleanTable, $cleanColumn]);
                } else {
                    $stmt = $pdo->prepare(
                        "SELECT column_name FROM information_schema.columns WHERE table_schema = ANY(current_schemas(false)) AND table_name = ? AND column_name = ? LIMIT 1"
                    );
                    $stmt->execute([$cleanTable, $cleanColumn]);
                }
                return count($stmt->fetchAll()) > 0;
            }
        } catch (\Exception $e) {
            return false;
        }
        
        return false;
    }
    
    /**
     * 创建索引（跨数据库兼容）
     * 
     * 用法: Schema::createIndex('users', 'device_id', 'idx_users_device_id')
     *       Schema::createIndex('users', ['status', 'created_at'], 'idx_users_status_time')
     */
    public static function createIndex(string $table, string|array $columns, string $indexName, bool $unique = false): void
    {
        if (self::hasIndex($table, $indexName)) {
            return; // 已存在则跳过
        }
        
        $columns = is_array($columns) ? $columns : [$columns];
        $escapedTable = DB::escapeIdentifier($table);
        $escapedIndex = DB::escapeIdentifier($indexName);
        $escapedColumns = implode(', ', array_map(fn($c) => DB::escapeIdentifier($c), $columns));
        $type = $unique ? 'UNIQUE INDEX' : 'INDEX';
        
        DB::statement("CREATE {$type} {$escapedIndex} ON {$escapedTable} ({$escapedColumns})");
    }
    
    /**
     * 创建唯一索引（跨数据库兼容）
     */
    public static function createUniqueIndex(string $table, string|array $columns, string $indexName): void
    {
        self::createIndex($table, $columns, $indexName, true);
    }
    
    /**
     * 删除索引（跨数据库兼容）
     * 
     * SQLite: DROP INDEX IF EXISTS idx_name
     * MySQL:  ALTER TABLE table_name DROP INDEX idx_name (先检查存在性)
     */
    public static function dropIndex(string $table, string $indexName): void
    {
        if (!self::hasIndex($table, $indexName)) {
            return;
        }
        
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        
        $escapedTable = DB::escapeIdentifier($table);
        $escapedIndex = DB::escapeIdentifier($indexName);
        
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE {$escapedTable} DROP INDEX {$escapedIndex}");
        } else {
            DB::statement("DROP INDEX IF EXISTS {$escapedIndex}");
        }
    }
    
    /**
     * 按唯一键去重历史重复数据（加唯一索引前的标准幂等清理助手，兼容 MySQL / SQLite）
     *
     * - 遵循 SQL UNIQUE 语义：若唯一列包含 NULL 行（如可空 email），NULL 行不视为重复、予以保留；
     * - 支持在删除重复行前将指定列按 SUM / MIN / MAX 聚合合并到保留行上（如 crash_groups 的计数与首末时间）。
     *
     * @param string       $table           表名
     * @param string|array $uniqueColumns   唯一键列名（单列或组合列）
     * @param array        $mergeAggregates 需合并到保留行的聚合规则，如 ['total_count' => 'SUM', 'first_seen_at' => 'MIN']
     * @param string       $keep            保留哪一行：'max'（默认，保留最新 id）或 'min'（保留最早 id）
     * @param string       $idColumn        主键列名（默认 'id'）
     * @return int 删除的重复行数
     */
    public static function deduplicate(
        string $table,
        string|array $uniqueColumns,
        array $mergeAggregates = [],
        string $keep = 'max',
        string $idColumn = 'id'
    ): int {
        if (!self::hasTable($table)) {
            return 0;
        }

        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $cols = array_values(is_array($uniqueColumns) ? $uniqueColumns : [$uniqueColumns]);
        if (empty($cols)) {
            return 0;
        }

        $keepFn = strtolower($keep) === 'min' ? 'MIN' : 'MAX';
        $delOp  = $keepFn === 'MIN' ? '>' : '<';

        $escapedTable = DB::escapeIdentifier($table);
        $escapedId    = DB::escapeIdentifier($idColumn);
        $escapedCols  = array_map(fn($c) => DB::escapeIdentifier($c), $cols);
        $groupList    = implode(', ', $escapedCols);
        $notNullWhere = implode(' AND ', array_map(fn($ec) => "{$ec} IS NOT NULL", $escapedCols));

        // 1. 可选：将重复组的聚合值（SUM / MIN / MAX）合并写回保留行
        $allowedAggs = ['SUM', 'MIN', 'MAX'];
        $validAggs = [];
        foreach ($mergeAggregates as $aggCol => $fn) {
            $fnUpper = strtoupper((string)$fn);
            if (in_array($fnUpper, $allowedAggs, true)) {
                $validAggs[(string)$aggCol] = $fnUpper;
            }
        }

        if (!empty($validAggs)) {
            if ($driver === 'mysql') {
                $selectAggs = ["{$keepFn}({$escapedId}) AS _keep_id"];
                $setClauses = [];
                $aliasIdx = 0;
                foreach ($validAggs as $aggCol => $fnUpper) {
                    $ec = DB::escapeIdentifier($aggCol);
                    $alias = "_agg_{$aliasIdx}";
                    $selectAggs[] = "{$fnUpper}({$ec}) AS {$alias}";
                    $setClauses[] = "t.{$ec} = agg.{$alias}";
                    $aliasIdx++;
                }
                $selectAggSql = implode(', ', $selectAggs);
                $setSql = implode(', ', $setClauses);
                DB::statement(
                    "UPDATE {$escapedTable} t
                     INNER JOIN (
                         SELECT {$groupList}, {$selectAggSql}
                         FROM {$escapedTable}
                         WHERE {$notNullWhere}
                         GROUP BY {$groupList}
                         HAVING COUNT(*) > 1
                     ) agg ON t.{$escapedId} = agg._keep_id
                     SET {$setSql}"
                );
            } else {
                $matchCond = implode(' AND ', array_map(
                    fn($ec) => "g2.{$ec} = {$escapedTable}.{$ec}",
                    $escapedCols
                ));
                $setClauses = [];
                foreach ($validAggs as $aggCol => $fnUpper) {
                    $ec = DB::escapeIdentifier($aggCol);
                    $setClauses[] = "{$ec} = (SELECT {$fnUpper}(g2.{$ec}) FROM {$escapedTable} g2 WHERE {$matchCond})";
                }
                $setSql = implode(', ', $setClauses);
                DB::statement(
                    "UPDATE {$escapedTable}
                     SET {$setSql}
                     WHERE {$notNullWhere}
                       AND {$escapedId} IN (
                           SELECT _keep_id FROM (
                               SELECT {$keepFn}({$escapedId}) AS _keep_id
                               FROM {$escapedTable}
                               WHERE {$notNullWhere}
                               GROUP BY {$groupList}
                               HAVING COUNT(*) > 1
                           ) AS _dup_keepers
                       )"
                );
            }
        }

        // 2. 删除非保留行的重复记录（MySQL 用派生表 JOIN 规避 1093 同表更新限制）
        if ($driver === 'mysql') {
            $joinConds = array_map(fn($ec) => "t1.{$ec} = agg.{$ec}", $escapedCols);
            $joinConds[] = "t1.{$escapedId} {$delOp} agg._keep_id";
            $joinSql = implode(' AND ', $joinConds);
            return DB::affectingStatement(
                "DELETE t1 FROM {$escapedTable} t1
                 INNER JOIN (
                     SELECT {$groupList}, {$keepFn}({$escapedId}) AS _keep_id
                     FROM {$escapedTable}
                     WHERE {$notNullWhere}
                     GROUP BY {$groupList}
                     HAVING COUNT(*) > 1
                 ) agg ON {$joinSql}"
            );
        }

        return DB::affectingStatement(
            "DELETE FROM {$escapedTable}
             WHERE {$notNullWhere}
               AND {$escapedId} NOT IN (
                   SELECT _keep_id FROM (
                       SELECT {$keepFn}({$escapedId}) AS _keep_id
                       FROM {$escapedTable}
                       WHERE {$notNullWhere}
                       GROUP BY {$groupList}
                   ) AS _keepers
               )"
        );
    }

    /**
     * 检查索引是否存在
     */
    public static function hasIndex(string $table, string $indexName): bool
    {
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        
        [$schema, $cleanTable] = self::splitSchemaTable($table);
        $cleanIndex = (string) preg_replace('/[^a-zA-Z0-9_]/', '', $indexName);
        
        try {
            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='index' AND tbl_name=? AND name=?");
                $stmt->execute([$cleanTable, $cleanIndex]);
                return count($stmt->fetchAll()) > 0;
            } elseif ($driver === 'mysql') {
                $stmt = $pdo->prepare(
                    "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1"
                );
                $stmt->execute([$cleanTable, $cleanIndex]);
                return count($stmt->fetchAll()) > 0;
            } elseif ($driver === 'pgsql') {
                if ($schema !== null && $schema !== '') {
                    $stmt = $pdo->prepare(
                        "SELECT indexname FROM pg_indexes WHERE schemaname = ? AND tablename = ? AND indexname = ? LIMIT 1"
                    );
                    $stmt->execute([$schema, $cleanTable, $cleanIndex]);
                } else {
                    $stmt = $pdo->prepare(
                        "SELECT indexname FROM pg_indexes WHERE schemaname = ANY(current_schemas(false)) AND tablename = ? AND indexname = ? LIMIT 1"
                    );
                    $stmt->execute([$cleanTable, $cleanIndex]);
                }
                return count($stmt->fetchAll()) > 0;
            }
        } catch (\Exception $e) {
            return false;
        }
        
        return false;
    }

    /**
     * 检查约束是否存在（唯一约束 / 外键 / CHECK 约束，PostgreSQL / MySQL 兼容）
     */
    public static function hasConstraint(string $table, string $constraintName): bool
    {
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        [$schema, $cleanTable] = self::splitSchemaTable($table);
        $cleanConstraint = (string) preg_replace('/[^a-zA-Z0-9_]/', '', $constraintName);

        try {
            if ($driver === 'pgsql') {
                if ($schema !== null && $schema !== '') {
                    $stmt = $pdo->prepare(
                        "SELECT constraint_name FROM information_schema.table_constraints WHERE table_schema = ? AND table_name = ? AND constraint_name = ? LIMIT 1"
                    );
                    $stmt->execute([$schema, $cleanTable, $cleanConstraint]);
                } else {
                    $stmt = $pdo->prepare(
                        "SELECT constraint_name FROM information_schema.table_constraints WHERE table_schema = ANY(current_schemas(false)) AND table_name = ? AND constraint_name = ? LIMIT 1"
                    );
                    $stmt->execute([$cleanTable, $cleanConstraint]);
                }
                return count($stmt->fetchAll()) > 0;
            } elseif ($driver === 'mysql') {
                $stmt = $pdo->prepare(
                    "SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1"
                );
                $stmt->execute([$cleanTable, $cleanConstraint]);
                return count($stmt->fetchAll()) > 0;
            }
        } catch (\Exception $e) {
            return false;
        }

        return false;
    }
}

/**
 * Blueprint - 表结构构建器
 */
class Blueprint
{
    private string $table;
    private string $mode; // 'create' or 'alter'
    private array $columns = [];
    private array $indexes = [];
    private array $dropColumns = [];   // alter 模式：要删的列名
    private array $dropIndexes = [];   // alter 模式：要删的索引名
    private array $renameColumns = []; // alter 模式：[['from'=>.., 'to'=>..], ...]
    private ?string $primaryKey = null;
    
    public function __construct(string $table, string $mode = 'create')
    {
        // 转义表名防止 SQL 注入
        $this->table = DB::escapeIdentifier($table);
        $this->mode = $mode;
    }
    
    /**
     * 自增主键（对齐 Laravel Blueprint::id）
     */
    public function id(string $column = 'id'): self
    {
        $this->primaryKey = $column;
        // 对齐 Laravel id()(=bigIncrements)：MySQL BIGINT UNSIGNED。
        // ⚠️ SQLite 必须 INTEGER —— 只有 INTEGER PRIMARY KEY 才是 rowid 别名，AUTOINCREMENT 才生效。
        $driver = DB::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $this->columns[] = [
            'name' => DB::escapeIdentifier($column),
            'type' => ($driver === 'mysql' || $driver === 'pgsql') ? 'BIGINT' : 'INTEGER',
            'unsigned' => $driver === 'mysql',
            'nullable' => false,
            'primary' => true,
            'autoIncrement' => true,
        ];
        return $this;
    }
    
    /**
     * 整数字段（对齐 Laravel Blueprint::integer）
     */
    public function integer(string $column, bool $autoIncrement = false, bool $unsigned = false): Column
    {
        $col = $this->addColumn($column, 'INTEGER');
        if ($autoIncrement) {
            $col->definition['autoIncrement'] = true;
            $col->definition['primary'] = true;
        }
        if ($unsigned) {
            $col->unsigned();
        }
        return $col;
    }
    
    /**
     * 小整数字段（对齐 Laravel Blueprint::tinyInteger）
     */
    public function tinyInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): Column
    {
        $col = $this->addColumn($column, 'TINYINT');
        if ($autoIncrement) {
            $col->definition['autoIncrement'] = true;
            $col->definition['primary'] = true;
        }
        if ($unsigned) {
            $col->unsigned();
        }
        return $col;
    }
    
    /**
     * 大整数字段（对齐 Laravel Blueprint::bigInteger）
     */
    public function bigInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): Column
    {
        $col = $this->addColumn($column, 'BIGINT');
        if ($autoIncrement) {
            $col->definition['autoIncrement'] = true;
            $col->definition['primary'] = true;
        }
        if ($unsigned) {
            $col->unsigned();
        }
        return $col;
    }
    
    /**
     * 浮点字段（对齐 Laravel Blueprint::float）
     */
    public function float(string $column, int $precision = 53): Column
    {
        return $this->addColumn($column, 'FLOAT');
    }
    
    /**
     * 双精度浮点字段（对齐 Laravel Blueprint::double）
     */
    public function double(string $column): Column
    {
        return $this->addColumn($column, 'DOUBLE');
    }
    
    /**
     * 精确小数字段（对齐 Laravel Blueprint::decimal）
     * 
     * 用法: $table->decimal('price', 10, 2)  → DECIMAL(10,2)
     */
    public function decimal(string $column, int $total = 8, int $places = 2): Column
    {
        return $this->addColumn($column, "DECIMAL({$total},{$places})");
    }
    
    /**
     * JSON 字段（MySQL 5.7+ 原生 JSON，PostgreSQL JSONB，SQLite TEXT）
     */
    public function json(string $column): Column
    {
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $type = match ($driver) {
            'mysql' => 'JSON',
            'pgsql' => 'JSONB',
            default => 'TEXT',
        };
        return $this->addColumn($column, $type);
    }
    
    /**
     * 字符串字段（对齐 Laravel Blueprint::string）
     */
    public function string(string $column, ?int $length = null): Column
    {
        $len = $length ?? 255;
        return $this->addColumn($column, "VARCHAR({$len})");
    }
    
    /**
     * 文本字段
     */
    public function text(string $column): Column
    {
        return $this->addColumn($column, 'TEXT');
    }
    
    /**
     * 布尔字段
     */
    public function boolean(string $column): Column
    {
        return $this->addColumn($column, 'BOOLEAN');
    }
    
    /**
     * 日期字段（纯日期，无时间）。对齐 Laravel Blueprint::date()。
     */
    public function date(string $column): Column
    {
        return $this->addColumn($column, 'DATE');
    }

    /**
     * 日期时间字段。声明名对齐 Laravel Blueprint::dateTime()。
     */
    public function dateTime(string $column, ?int $precision = 0): Column
    {
        return $this->addColumn($column, 'DATETIME');
    }

    /**
     * 带时区日期时间字段（对齐 Laravel Blueprint::dateTimeTz()）
     */
    public function dateTimeTz(string $column, ?int $precision = 0): Column
    {
        return $this->addColumn($column, 'DATETIME');
    }

    /**
     * 时间戳字段（对齐 Laravel Blueprint::timestamp()）
     */
    public function timestamp(string $column, ?int $precision = 0): Column
    {
        return $this->addColumn($column, 'TIMESTAMP');
    }

    /**
     * 带时区时间戳字段（对齐 Laravel Blueprint::timestampTz()）
     */
    public function timestampTz(string $column, ?int $precision = 0): Column
    {
        return $this->addColumn($column, 'TIMESTAMP');
    }

    // ════════════════════════════════════════════════════════════════════════
    //  Laravel Blueprint 列类型补齐（对齐 Illuminate\Database\Schema\Blueprint）
    //  —— 凭 Laravel 记忆写 migration 不再撞 undefined method。
    //  未补（用别的方式）：increments/bigIncrements（用 id()）、morphs/foreignId（本项目不走
    //  Laravel FK 约定）、spatial 类型（geometry/point... 极少用）。需要再问 user 单独加。
    // ════════════════════════════════════════════════════════════════════════

    /** 时间字段（无日期）（对齐 Laravel Blueprint::time） */
    public function time(string $column, ?int $precision = 0): Column
    {
        return $this->addColumn($column, 'TIME');
    }

    /** 年份字段 */
    public function year(string $column): Column
    {
        return $this->addColumn($column, 'YEAR');
    }

    /** 小整数 SMALLINT（对齐 Laravel Blueprint::smallInteger） */
    public function smallInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): Column
    {
        $col = $this->addColumn($column, 'SMALLINT');
        if ($autoIncrement) {
            $col->definition['autoIncrement'] = true;
            $col->definition['primary'] = true;
        }
        if ($unsigned) {
            $col->unsigned();
        }
        return $col;
    }

    /** 中整数 MEDIUMINT（对齐 Laravel Blueprint::mediumInteger） */
    public function mediumInteger(string $column, bool $autoIncrement = false, bool $unsigned = false): Column
    {
        $col = $this->addColumn($column, 'MEDIUMINT');
        if ($autoIncrement) {
            $col->definition['autoIncrement'] = true;
            $col->definition['primary'] = true;
        }
        if ($unsigned) {
            $col->unsigned();
        }
        return $col;
    }

    /** 无符号整数族（对齐 Laravel Blueprint::unsigned*Integer） */
    public function unsignedInteger(string $column, bool $autoIncrement = false): Column       { return $this->integer($column, $autoIncrement, true); }
    public function unsignedBigInteger(string $column, bool $autoIncrement = false): Column    { return $this->bigInteger($column, $autoIncrement, true); }
    public function unsignedTinyInteger(string $column, bool $autoIncrement = false): Column   { return $this->tinyInteger($column, $autoIncrement, true); }
    public function unsignedSmallInteger(string $column, bool $autoIncrement = false): Column  { return $this->smallInteger($column, $autoIncrement, true); }
    public function unsignedMediumInteger(string $column, bool $autoIncrement = false): Column { return $this->mediumInteger($column, $autoIncrement, true); }

    /** 无符号精确小数（对齐 Laravel Blueprint::unsignedDecimal） */
    public function unsignedDecimal(string $column, int $total = 8, int $places = 2): Column
    {
        return $this->decimal($column, $total, $places)->unsigned();
    }

    /** 定长字符串 CHAR（对齐 Laravel Blueprint::char） */
    public function char(string $column, ?int $length = null): Column
    {
        $len = $length ?? 255;
        return $this->addColumn($column, "CHAR({$len})");
    }

    /** 文本族 */
    public function tinyText(string $column): Column   { return $this->addColumn($column, 'TINYTEXT'); }
    public function mediumText(string $column): Column { return $this->addColumn($column, 'MEDIUMTEXT'); }
    public function longText(string $column): Column   { return $this->addColumn($column, 'LONGTEXT'); }

    /** ENUM('a','b',...)；SQLite/PG 退化成 VARCHAR */
    public function enum(string $column, array $allowed): Column
    {
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $quoted = implode(',', array_map(fn($v) => "'" . addslashes((string)$v) . "'", $allowed));
        $type = $driver === 'mysql' ? "ENUM({$quoted})" : 'VARCHAR(255)';
        return $this->addColumn($column, $type);
    }

    /** SET('a','b',...)；SQLite/PG 退化成 VARCHAR */
    public function set(string $column, array $allowed): Column
    {
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $quoted = implode(',', array_map(fn($v) => "'" . addslashes((string)$v) . "'", $allowed));
        $type = $driver === 'mysql' ? "SET({$quoted})" : 'VARCHAR(255)';
        return $this->addColumn($column, $type);
    }

    /** jsonb —— MySQL 无 jsonb，映射 JSON（SQLite TEXT） */
    public function jsonb(string $column): Column
    {
        return $this->json($column);
    }

    /** UUID（CHAR(36)） / ULID（CHAR(26)） */
    public function uuid(string $column = 'uuid'): Column { return $this->addColumn($column, 'CHAR(36)'); }
    public function ulid(string $column = 'ulid'): Column { return $this->addColumn($column, 'CHAR(26)'); }

    /** IP 地址（VARCHAR(45)，容纳 IPv6） */
    public function ipAddress(string $column = 'ip_address'): Column
    {
        return $this->addColumn($column, 'VARCHAR(45)');
    }

    /** MAC 地址（VARCHAR(17)） */
    public function macAddress(string $column = 'mac_address'): Column
    {
        return $this->addColumn($column, 'VARCHAR(17)');
    }

    /** 二进制 BLOB */
    public function binary(string $column): Column
    {
        return $this->addColumn($column, 'BLOB');
    }

    /** Laravel auth 的 remember_token：VARCHAR(100) nullable */
    public function rememberToken(): Column
    {
        return $this->addColumn('remember_token', 'VARCHAR(100)')->nullable();
    }

    // ════════════════════════════════════════════════════════════════════════

    /**
     * 自动添加 created_at 和 updated_at（对齐 Laravel Blueprint::timestamps）
     * 数据库自动管理时间戳
     */
    public function timestamps(?int $precision = 0): self
    {
        // created_at - 插入时自动设置
        $col = $this->addColumn('created_at', 'DATETIME');
        $col->definition['default'] = 'CURRENT_TIMESTAMP';
        $col->definition['nullable'] = false;
        
        // updated_at - 更新时自动更新
        $col = $this->addColumn('updated_at', 'DATETIME');
        $col->definition['default'] = 'CURRENT_TIMESTAMP';
        $col->definition['onUpdate'] = 'CURRENT_TIMESTAMP';
        $col->definition['nullable'] = false;
        
        return $this;
    }

    /**
     * 带时区 created_at / updated_at（对齐 Laravel Blueprint::timestampsTz()）
     */
    public function timestampsTz(?int $precision = 0): self
    {
        return $this->timestamps($precision);
    }
    
    /**
     * 软删除字段（对齐 Laravel Blueprint::softDeletes()）
     */
    public function softDeletes(string $column = 'deleted_at', ?int $precision = 0): self
    {
        $this->dateTime($column, $precision)->nullable();
        return $this;
    }

    /**
     * 带时区软删除字段（对齐 Laravel Blueprint::softDeletesTz()）
     */
    public function softDeletesTz(string $column = 'deleted_at', ?int $precision = 0): self
    {
        $this->dateTimeTz($column, $precision)->nullable();
        return $this;
    }
    
    /**
     * 添加索引（对齐 Laravel Blueprint::index）
     */
    public function index(string|array $columns, ?string $name = null, ?string $algorithm = null): self
    {
        $columns = is_array($columns) ? $columns : [$columns];
        // 若相同列集合已声明过索引（如 ->unique()->index() 连写），跳过冗余普通索引
        foreach ($this->indexes as $existing) {
            if ($existing['columns'] === $columns) {
                return $this;
            }
        }
        $name = $name ?? 'idx_' . implode('_', $columns);

        $this->indexes[] = [
            'name' => $name,
            'columns' => $columns,
            'unique' => false,
        ];

        return $this;
    }

    /**
     * 添加唯一索引（对齐 Laravel Blueprint::unique）
     */
    public function unique(string|array $columns, ?string $name = null, ?string $algorithm = null): self
    {
        $columns = is_array($columns) ? $columns : [$columns];
        $name = $name ?? 'uniq_' . implode('_', $columns);

        // 若相同列集合已有普通索引（如 ->index()->unique()），直接原地升级为唯一索引
        foreach ($this->indexes as &$existing) {
            if ($existing['columns'] === $columns) {
                $existing['unique'] = true;
                $existing['name'] = $name;
                return $this;
            }
        }
        unset($existing);

        $this->indexes[] = [
            'name' => $name,
            'columns' => $columns,
            'unique' => true,
        ];

        return $this;
    }

    /** 删除列（alter 模式）。对齐 Laravel $table->dropColumn($columns)（支持单个、数组或可变参数）。 */
    public function dropColumn(array|string ...$columns): self
    {
        foreach ($columns as $col) {
            foreach ((array) $col as $c) {
                $this->dropColumns[] = (string) $c;
            }
        }
        return $this;
    }

    /** 删除索引（alter 模式）。对齐 Laravel $table->dropIndex($index)（支持索引名或列名数组）。 */
    public function dropIndex(string|array $index): self
    {
        $indexName = is_array($index)
            ? 'idx_' . implode('_', $index)
            : $index;
        $this->dropIndexes[] = $indexName;
        return $this;
    }

    /** 重命名列（alter 模式，MySQL 8 / SQLite 3.25+ 的 RENAME COLUMN）。对齐 Laravel $table->renameColumn()。 */
    public function renameColumn(string $from, string $to): self
    {
        $this->renameColumns[] = ['from' => $from, 'to' => $to];
        return $this;
    }

    /**
     * 添加列
     */
    private function addColumn(string $name, string $type): Column
    {
        $column = new Column($name, $type, $this);
        // 转义列名用于 SQL
        $column->definition['name'] = DB::escapeIdentifier($name);
        $this->columns[] = &$column->definition;
        return $column;
    }
    
    /**
     * 生成创建表的 SQL
     */
    public function toSql(): string
    {
        $lines = [];
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        
        foreach ($this->columns as $col) {
            $type = $driver === 'pgsql' ? self::mapPgType($col['type']) : $col['type'];
            
            // MySQL UNSIGNED 支持
            if ($driver === 'mysql' && !empty($col['unsigned'])) {
                $type .= ' UNSIGNED';
            }
            
            $line = "{$col['name']} {$type}";
            
            if (!empty($col['primary'])) {
                if (!empty($col['autoIncrement']) && $driver === 'pgsql') {
                    $line .= ' GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY';
                } else {
                    $line .= ' PRIMARY KEY';
                    if (!empty($col['autoIncrement'])) {
                        $line .= ($driver === 'mysql') ? ' AUTO_INCREMENT' : ' AUTOINCREMENT';
                    }
                }
            }
            
            if (empty($col['nullable']) && !($driver === 'pgsql' && !empty($col['primary']))) {
                $line .= ' NOT NULL';
            }
            
            if (isset($col['default'])) {
                $line .= ' DEFAULT ' . self::formatDefaultForDriver((string) $col['default'], $type, $driver);
            }
            
            // MySQL 支持 ON UPDATE
            if ($driver === 'mysql' && isset($col['onUpdate'])) {
                $line .= " ON UPDATE {$col['onUpdate']}";
            }
            
            $lines[] = $line;
        }
        
        $sql = "CREATE TABLE IF NOT EXISTS {$this->table} (\n  " . implode(",\n  ", $lines) . "\n)";
        
        // SQLite 需要用触发器实现 ON UPDATE
        if ($driver === 'sqlite') {
            foreach ($this->columns as $col) {
                if (isset($col['onUpdate'])) {
                    // 触发器名称：去掉引号即可（引号只是用于 SQL 语句中）
                    // 表名/列名在 SQL 中带引号是完全合法且安全的
                    $triggerName = 'update_' . trim($this->table, '"` ') . '_' . trim($col['name'], '"` ');
                    
                    $sql .= ";\n\n";
                    $sql .= "CREATE TRIGGER IF NOT EXISTS {$triggerName}\n";
                    $sql .= "AFTER UPDATE ON {$this->table}\n";
                    $sql .= "FOR EACH ROW\n";
                    $sql .= "BEGIN\n";
                    $sql .= "  UPDATE {$this->table} SET {$col['name']} = CURRENT_TIMESTAMP WHERE id = NEW.id;\n";
                    $sql .= "END";
                }
            }
        } elseif ($driver === 'pgsql') {
            foreach ($this->columns as $col) {
                if (isset($col['onUpdate'])) {
                    $rawCol = trim((string) $col['name'], '"` ');
                    $rawTbl = str_replace(['"', '.', ' '], ['', '_', ''], $this->table);
                    $fnName = 'omniphp_set_' . $rawCol;
                    $trigName = 'trg_' . $rawTbl . '_' . $rawCol;
                    $sql .= ";\n\n"
                        . "CREATE OR REPLACE FUNCTION {$fnName}() RETURNS TRIGGER AS \$\$\n"
                        . "BEGIN\n"
                        . "  NEW.{$col['name']} = CURRENT_TIMESTAMP;\n"
                        . "  RETURN NEW;\n"
                        . "END;\n"
                        . "\$\$ LANGUAGE plpgsql;\n"
                        . "DROP TRIGGER IF EXISTS {$trigName} ON {$this->table};\n"
                        . "CREATE TRIGGER {$trigName} BEFORE UPDATE ON {$this->table} FOR EACH ROW EXECUTE FUNCTION {$fnName}()";
                }
            }
        }
        
        return $sql;
    }
    
    /**
     * 获取索引定义（供 Schema::create() 在建表后创建索引）
     */
    public function getIndexes(): array
    {
        return $this->indexes;
    }
    
    /**
     * 获取原始表名（去掉转义引号）
     */
    public function getRawTableName(): string
    {
        return trim($this->table, '"`\' ');
    }
    
    /**
     * 获取 ALTER 操作列表（包含类型信息，供 Schema::table() 做存在性检查）
     */
    public function getAlterOperations(): array
    {
        $operations = [];
        $pdo = DB::connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        
        foreach ($this->columns as $col) {
            $type = $driver === 'pgsql' ? self::mapPgType($col['type']) : $col['type'];
            
            // MySQL UNSIGNED 支持
            if ($driver === 'mysql' && !empty($col['unsigned'])) {
                $type .= ' UNSIGNED';
            }
            
            $line = "{$col['name']} {$type}";
            
            if (empty($col['nullable'])) {
                $line .= ' NOT NULL';
            }
            
            if (isset($col['default'])) {
                $line .= ' DEFAULT ' . self::formatDefaultForDriver((string) $col['default'], $type, $driver);
            }
            
            $sql = "ALTER TABLE {$this->table} ADD COLUMN {$line}";
            
            // MySQL AFTER 支持（指定列顺序）
            if ($driver === 'mysql' && isset($col['after'])) {
                $sql .= ' AFTER ' . DB::escapeIdentifier($col['after']);
            }
            
            // 获取原始列名（去掉转义引号）
            $rawColumn = trim($col['name'], '"`\' ');
            
            $operations[] = [
                'type' => 'add_column',
                'column' => $rawColumn,
                'sql' => $sql,
            ];
        }
        
        foreach ($this->indexes as $idx) {
            $type = $idx['unique'] ? 'UNIQUE INDEX' : 'INDEX';
            $escapedIndexName = DB::escapeIdentifier($idx['name']);
            $escapedColumns = implode(', ', array_map(fn($col) => DB::escapeIdentifier($col), $idx['columns']));
            
            $operations[] = [
                'type' => 'add_index',
                'index' => $idx['name'],
                'sql' => "CREATE {$type} {$escapedIndexName} ON {$this->table} ({$escapedColumns})",
            ];
        }

        // 删列 / 删索引 / 重命名 —— 下面这些 op 的 'sql' 仅为 toAlterSqls() 兼容保留；
        // Schema::table() 实际执行时委托给 Schema::dropColumn/dropIndex/renameColumn 静态版（更稳）。
        foreach ($this->dropColumns as $c) {
            $operations[] = [
                'type' => 'drop_column',
                'column' => $c,
                'sql' => "ALTER TABLE {$this->table} DROP COLUMN " . DB::escapeIdentifier($c),
            ];
        }

        // 删索引（MySQL 走 ALTER TABLE DROP INDEX；SQLite / PostgreSQL 是独立 DROP INDEX）
        foreach ($this->dropIndexes as $idxName) {
            $escapedIndexName = DB::escapeIdentifier($idxName);
            $operations[] = [
                'type' => 'drop_index',
                'index' => $idxName,
                'sql' => $driver === 'mysql'
                    ? "ALTER TABLE {$this->table} DROP INDEX {$escapedIndexName}"
                    : "DROP INDEX IF EXISTS {$escapedIndexName}",
            ];
        }

        // 重命名列（MySQL 8.0+ / SQLite 3.25+ 原生 RENAME COLUMN）
        foreach ($this->renameColumns as $rn) {
            $operations[] = [
                'type' => 'rename_column',
                'from' => $rn['from'],
                'to' => $rn['to'],
                'sql' => "ALTER TABLE {$this->table} RENAME COLUMN "
                    . DB::escapeIdentifier($rn['from']) . " TO " . DB::escapeIdentifier($rn['to']),
            ];
        }

        return $operations;
    }
    
    /**
     * 生成修改表的 SQL 数组（兼容旧调用方式）
     */
    public function toAlterSqls(): array
    {
        return array_column($this->getAlterOperations(), 'sql');
    }

    private static function mapPgType(string $type): string
    {
        return match (strtoupper($type)) {
            'TINYINT', 'YEAR' => 'SMALLINT',
            'MEDIUMINT' => 'INTEGER',
            'DOUBLE' => 'DOUBLE PRECISION',
            'FLOAT' => 'REAL',
            'DATETIME', 'TIMESTAMP' => 'TIMESTAMPTZ',
            'TINYTEXT', 'MEDIUMTEXT', 'LONGTEXT' => 'TEXT',
            'BLOB' => 'BYTEA',
            'JSON' => 'JSONB',
            default => $type,
        };
    }

    private static function formatDefaultForDriver(string $default, string $type, string $driver): string
    {
        if ($driver === 'pgsql' && strtoupper($type) === 'BOOLEAN') {
            if ($default === '0' || $default === "'0'") {
                return 'FALSE';
            }
            if ($default === '1' || $default === "'1'") {
                return 'TRUE';
            }
        }
        return $default;
    }
}

/**
 * Column - 列定义构建器
 */
class Column
{
    public array $definition;
    private ?Blueprint $blueprint;
    private string $rawName;
    
    public function __construct(string $name, string $type, ?Blueprint $blueprint = null)
    {
        $this->rawName = $name;
        $this->blueprint = $blueprint;
        $this->definition = [
            'name' => $name,
            'type' => $type,
            'nullable' => false,
        ];
    }
    
    /**
     * 允许为空（对齐 Laravel ColumnDefinition::nullable）
     */
    public function nullable(bool $value = true): self
    {
        $this->definition['nullable'] = $value;
        return $this;
    }
    
    /**
     * 设置默认值
     */
    public function default($value): self
    {
        if (is_string($value)) {
            // 转义单引号防止 SQL 注入
            $escapedValue = str_replace("'", "''", $value);
            $this->definition['default'] = "'{$escapedValue}'";
        } elseif (is_null($value)) {
            $this->definition['default'] = 'NULL';
        } elseif (is_bool($value)) {
            $this->definition['default'] = $value ? '1' : '0';
        } else {
            $this->definition['default'] = $value;
        }
        return $this;
    }
    
    /**
     * 无符号（MySQL 专用，SQLite 忽略）
     * 
     * 用法: $table->integer('age')->unsigned()
     */
    public function unsigned(): self
    {
        $this->definition['unsigned'] = true;
        return $this;
    }
    
    /**
     * 指定列顺序（MySQL 专用，SQLite 忽略）
     * 
     * 用法: $table->string('nickname')->after('username')
     */
    public function after(string $column): self
    {
        $this->definition['after'] = $column;
        return $this;
    }
    
    /**
     * 唯一约束（对齐 Laravel ColumnDefinition::unique）
     *
     * 用法: $table->string('email', 100)->unique()
     *       $table->char('fingerprint', 32)->unique('uniq_crash_groups_fingerprint')
     */
    public function unique(bool|string|null $indexName = true): self
    {
        if ($indexName === false) {
            $this->definition['unique'] = false;
            return $this;
        }
        $this->definition['unique'] = true;
        if ($this->blueprint) {
            $this->blueprint->unique($this->rawName, is_string($indexName) ? $indexName : null);
        }
        return $this;
    }
    
    /**
     * 注释
     */
    public function comment(string $comment): self
    {
        $this->definition['comment'] = $comment;
        return $this;
    }
    
    /**
     * 添加索引（对齐 Laravel ColumnDefinition::index）
     * 
     * 用法: $table->string('user_id')->index()
     *       $table->string('user_id')->index('idx_custom_name')
     */
    public function index(bool|string|null $indexName = true): self
    {
        if ($indexName === false) {
            return $this;
        }
        if ($this->blueprint) {
            $this->blueprint->index($this->rawName, is_string($indexName) ? $indexName : null);
        }
        return $this;
    }
}
