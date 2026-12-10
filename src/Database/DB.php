<?php

declare(strict_types=1);

/**
 * 数据库连接管理器
 * 
 * 使用示例：
 * DB::init($pdo);
 * $users = DB::table('users')->where('age', '>', 18)->get();
 */

namespace OmniPHP\Database;

use PDO;
use OmniPHP\Logger;

class DB
{
    protected static ?PDO $pdo = null;
    protected static ?string $defaultDriver = null;
    protected static array $config = [];
    
    /** @var bool 是否在事务中 */
    protected static bool $inTransaction = false;
    
    /** @var bool 是否启用查询日志 */
    protected static bool $logging = false;
    
    /** @var array 查询日志 */
    protected static array $queryLog = [];
    
    /** @var float 慢查询阈值（秒），超过则记录警告日志。默认 1 秒 */
    protected static float $slowThreshold = 1.0;
    
    /** @var array<string, array<string, string>> 按驱动缓存已转义标识符（有界 512 项） */
    protected static array $escapedIdentifierCache = [];

    /** @var int 查询日志最大条数（防止内存泄漏） */
    protected static int $maxLogSize = 1000;
    
    /**
     * 初始化数据库连接 (支持直接传入 PDO 实例或配置数组)
     */
    public static function init(PDO|array $pdoOrConfig, array $config = []): void
    {
        if ($pdoOrConfig instanceof PDO) {
            self::$pdo = $pdoOrConfig;
            self::$config = $config;
        } else {
            self::$config = $pdoOrConfig;
            $driver = self::$config['driver'] ?? 'mysql';

            if ($driver === 'sqlite') {
                $dsn = 'sqlite:' . (self::$config['database'] ?? ':memory:');
                $pdo = new PDO($dsn, null, null, self::$config['options'] ?? []);
            } elseif ($driver === 'mysql') {
                $pdo = new AsyncMysqlPdo(self::$config);
            } elseif (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
                $pdo = new AsyncPostgresPdo(self::$config);
            } else {
                $dsn = sprintf(
                    '%s:host=%s;port=%d;dbname=%s;charset=%s',
                    $driver,
                    self::$config['host'] ?? '127.0.0.1',
                    self::$config['port'] ?? 3306,
                    self::$config['database'] ?? '',
                    self::$config['charset'] ?? 'utf8mb4'
                );
                $pdo = new PDO(
                    $dsn,
                    self::$config['username'] ?? 'root',
                    self::$config['password'] ?? '',
                    self::$config['options'] ?? []
                );
            }
            self::$pdo = $pdo;
        }

        self::$inTransaction = false;
        self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        self::$defaultDriver = (string) self::$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }
    
    /**
     * 检查默认数据库是否已初始化
     */
    public static function isInitialized(): bool
    {
        return self::$pdo !== null;
    }
    
    /**
     * 获取 PDO 实例
     */
    public static function connection(): PDO
    {
        if (!self::$pdo) {
            throw new \Exception('Database not initialized. Call DB::init($pdo) first.');
        }
        
        return self::$pdo;
    }
    
    /**
     * 关闭数据库连接
     * 
     * 重要：在 Workerman fork 之前必须关闭主进程的数据库连接！
     * 
     * SQLite 使用文件锁来管理并发，锁是绑定在 文件描述符(fd) 上的。
     * fork() 后子进程会继承父进程的 fd，导致多个进程共享同一个 fd。
     * 当多个进程通过同一个 fd 写入 SQLite 时：
     * - SQLite 的锁机制被绕过（锁是 per-fd 的，不是 per-process 的）
     * - WAL 文件可能被多个进程同时修改，导致数据损坏
     * - 已提交的数据可能在 checkpoint 时丢失
     * 
     * 正确做法：
     * 1. 主进程：init() → 执行迁移等初始化 → close() → fork
     * 2. 子进程：在 onWorkerStart 中调用 initWorker() 创建独立连接
     */
    /**
     * 断开并关闭数据库连接（对齐 Laravel DB::disconnect()）
     */
    public static function disconnect(): void
    {
        if (self::$pdo instanceof AsyncMysqlPdo || self::$pdo instanceof AsyncPostgresPdo) {
            self::$pdo->close();
        }
        self::$pdo = null;
        self::$inTransaction = false;
    }

    /**
     * @deprecated 请使用对齐 Laravel 的 DB::disconnect()
     */
    public static function close(): void
    {
        self::disconnect();
    }
    
    /**
     * 检查是否是连接丢失错误
     * 
     * 同时检查错误码和错误消息，确保在各种 PDO 驱动下都能正确识别
     */
    public static function isConnectionError(\PDOException $e): bool
    {
        $errorInfo = $e->errorInfo ?? [];
        $sqlState = (string) ($errorInfo[0] ?? '');
        $errorCode = $errorInfo[1] ?? 0;

        // PostgreSQL 连接丢失/服务重启 SQLSTATE（08xxx 连接异常, 57P01/02/03 管理员关闭/崩溃）
        if (in_array($sqlState, ['08000', '08001', '08003', '08004', '08006', '08007', '57P01', '57P02', '57P03'], true)) {
            return true;
        }
        
        // MySQL 连接丢失的错误码
        // 2006 - MySQL server has gone away
        // 2013 - Lost connection to MySQL server during query
        // 2055 - Lost connection to MySQL server at 'reading initial communication packet'
        // 1927 - Connection was killed
        if (in_array($errorCode, [2006, 2013, 2055, 1927])) {
            return true;
        }
        
        // 某些驱动不正确填充 errorInfo，需要检查错误消息
        $message = strtolower($e->getMessage());
        $connectionErrors = [
            'server has gone away',
            'lost connection',
            'connection was killed',
            'broken pipe',
            'connection reset by peer',
            'no connection to the server',
            'server closed the connection unexpectedly',
            'terminating connection due to administrator command',
            'connection is closed',
            'decryption failed or bad record mac',
            'ssl connection has been closed unexpectedly',
        ];
        
        foreach ($connectionErrors as $error) {
            if (str_contains($message, $error)) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * 当前事务层级（对齐 Laravel Connection::transactionLevel()）
     */
    public static function transactionLevel(): int
    {
        return self::inTransaction() ? 1 : 0;
    }

    /**
     * 是否在事务中
     */
    public static function inTransaction(): bool
    {
        if (self::$pdo instanceof AsyncMysqlPdo || self::$pdo instanceof AsyncPostgresPdo) {
            return self::$pdo->inTransaction();
        }
        if (self::$pdo !== null) {
            try {
                return self::$pdo->inTransaction();
            } catch (\Throwable) {
                return self::$inTransaction;
            }
        }
        return self::$inTransaction;
    }
    
    /**
     * 重新连接数据库
     */
    public static function reconnect(): void
    {
        if (empty(self::$config)) {
            throw new \Exception('Cannot reconnect: No database config provided to init()');
        }
        
        try {
            $config = self::$config;
            $driver = $config['driver'] ?? 'mysql';
            
            if ($driver === 'mysql') {
                if (self::$pdo instanceof AsyncMysqlPdo) {
                    self::$pdo->close();
                }
                self::$pdo = new AsyncMysqlPdo($config);
            } elseif (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
                if (self::$pdo instanceof AsyncPostgresPdo) {
                    self::$pdo->close();
                }
                self::$pdo = new AsyncPostgresPdo($config);
            } else {
                // 根据驱动构建 DSN
                $dsn = self::buildDsn($config);
                
                self::$pdo = new PDO(
                    $dsn,
                    $config['username'] ?? '',
                    $config['password'] ?? '',
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        // 禁用持久连接（在 Workerman 中不需要）
                        PDO::ATTR_PERSISTENT => false,
                    ]
                );
                
                // SQLite 特定配置
                if ($driver === 'sqlite') {
                    self::$pdo->exec('PRAGMA foreign_keys = ON');
                    self::$pdo->exec('PRAGMA journal_mode = WAL');
                    self::$pdo->exec('PRAGMA synchronous = FULL');
                    self::$pdo->exec('PRAGMA busy_timeout = 5000');
                }
            }
            
            Logger::debug("[DB] reconnected successfully");
            self::$defaultDriver = (string) self::$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (\PDOException $e) {
            Logger::error("[DB] Reconnect failed: " . $e->getMessage());
            throw $e;
        }
    }
    
    /**
     * 构建 DSN 字符串
     */
    private static function buildDsn(array $config): string
    {
        $driver = $config['driver'] ?? 'mysql';
        
        switch ($driver) {
            case 'sqlite':
                // SQLite: sqlite:/path/to/database.db
                $path = $config['database'] ?? ':memory:';
                return "sqlite:{$path}";
                
            case 'mysql':
                // MySQL: mysql:host=localhost;port=3306;dbname=test;charset=utf8mb4
                return sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                    $config['host'] ?? 'localhost',
                    $config['port'] ?? 3306,
                    $config['database'] ?? '',
                    $config['charset'] ?? 'utf8mb4'
                );
                
            default:
                throw new \Exception("Unsupported database driver: {$driver}");
        }
    }
    
    /**
     * 转义标识符（表名、列名）
     * 
     * 防止 SQL 注入，表名和列名不能使用预处理语句的占位符
     * 需要根据数据库类型使用不同的引号
     * 
     * @param string $identifier 标识符（表名或列名）
     * @return string 转义后的标识符
     */
    public static function escapeIdentifier(string $identifier, ?PDO $pdo = null): string
    {
        $driver = ($pdo ?? self::connection())->getAttribute(PDO::ATTR_DRIVER_NAME);
        return self::escapeIdentifierForDriver($identifier, (string) $driver);
    }

    public static function escapeIdentifierForDriver(string $identifier, string $driver): string
    {
        if (isset(self::$escapedIdentifierCache[$driver][$identifier])) {
            return self::$escapedIdentifierCache[$driver][$identifier];
        }

        $quote = static fn (string $part): string => match ($driver) {
            'mysql' => "`{$part}`",           // MySQL 使用反引号
            'pgsql' => "\"{$part}\"",         // PostgreSQL 使用双引号
            'sqlite' => "\"{$part}\"",        // SQLite 使用双引号
            default => $part,
        };

        // 支持 schema.table 形式的点分限定标识符（如 core.users -> "core"."users"）
        if (str_contains($identifier, '.')) {
            $parts = array_filter(
                array_map(static fn (string $p): string => (string) preg_replace('/[^a-zA-Z0-9_]/', '', $p), explode('.', $identifier)),
                static fn (string $p): bool => $p !== '',
            );
            $escaped = implode('.', array_map($quote, $parts));
        } else {
            // 移除危险字符，只允许字母、数字、下划线
            $clean = (string) preg_replace('/[^a-zA-Z0-9_]/', '', $identifier);
            $escaped = $quote($clean);
        }

        if (count(self::$escapedIdentifierCache[$driver] ?? []) < 512) {
            self::$escapedIdentifierCache[$driver][$identifier] = $escaped;
        }
        return $escaped;
    }
    
    /**
     * 创建查询构建器 (自动附加表前缀)
     */
    public static function table(string $table): QueryBuilder
    {
        $prefix = self::$config['prefix'] ?? '';
        $fullTable = ($prefix !== '' && !str_starts_with($table, $prefix)) ? $prefix . $table : $table;
        return new QueryBuilder(self::connection(), $fullTable, self::$defaultDriver);
    }
    
    /**
     * 执行 SELECT 查询（对齐 Laravel DB::select()，带自动重连，事务中不重连）
     */
    public static function select(string $query, array $bindings = []): array
    {
        try {
            $stmt = self::connection()->prepare($query);
            $stmt->execute($bindings);
            return $stmt->fetchAll();
        } catch (\PDOException $e) {
            // 事务中不自动重连（重连后事务状态会丢失，必须让上层重试整个事务）
            if (!self::inTransaction() && self::isConnectionError($e)) {
                Logger::warning("[DB] Connection lost, reconnecting for select...");
                self::reconnect();
                $stmt = self::connection()->prepare($query);
                $stmt->execute($bindings);
                return $stmt->fetchAll();
            }
            throw $e;
        }
    }

    /**
     * 执行 SELECT 查询并返回首行（对齐 Laravel DB::selectOne()）
     */
    public static function selectOne(string $query, array $bindings = []): ?array
    {
        $rows = self::select($query, $bindings);
        return $rows[0] ?? null;
    }

    /**
     * 执行 SELECT 查询并返回首行首列标量值（对齐 Laravel DB::scalar()）
     */
    public static function scalar(string $query, array $bindings = []): mixed
    {
        $row = self::selectOne($query, $bindings);
        if ($row === null || $row === []) {
            return null;
        }
        return array_values($row)[0] ?? null;
    }

    /**
     * 执行通用 SQL 语句并返回布尔值（对齐 Laravel DB::statement()）
     */
    public static function statement(string $query, array $bindings = []): bool
    {
        try {
            $stmt = self::connection()->prepare($query);
            return $stmt->execute($bindings);
        } catch (\PDOException $e) {
            if (!self::inTransaction() && self::isConnectionError($e)) {
                Logger::warning("[DB] Connection lost, reconnecting for statement...");
                self::reconnect();
                $stmt = self::connection()->prepare($query);
                return $stmt->execute($bindings);
            }
            throw $e;
        }
    }

    /**
     * 执行写操作并返回受影响行数（对齐 Laravel DB::affectingStatement()）
     */
    public static function affectingStatement(string $query, array $bindings = []): int
    {
        try {
            $stmt = self::connection()->prepare($query);
            $stmt->execute($bindings);
            return $stmt->rowCount();
        } catch (\PDOException $e) {
            if (!self::inTransaction() && self::isConnectionError($e)) {
                Logger::warning("[DB] Connection lost, reconnecting for affectingStatement...");
                self::reconnect();
                $stmt = self::connection()->prepare($query);
                $stmt->execute($bindings);
                return $stmt->rowCount();
            }
            throw $e;
        }
    }

    /**
     * 执行原始 INSERT（对齐 Laravel DB::insert()）
     */
    public static function insert(string $query, array $bindings = []): bool
    {
        return self::statement($query, $bindings);
    }

    /**
     * 执行原始 UPDATE 并返回受影响行数（对齐 Laravel DB::update()）
     */
    public static function update(string $query, array $bindings = []): int
    {
        return self::affectingStatement($query, $bindings);
    }

    /**
     * 执行原始 DELETE 并返回受影响行数（对齐 Laravel DB::delete()）
     */
    public static function delete(string $query, array $bindings = []): int
    {
        return self::affectingStatement($query, $bindings);
    }

    /**
     * 执行无预处理原始 DDL/多语句 SQL（对齐 Laravel DB::unprepared()）
     */
    public static function unprepared(string $query): bool
    {
        return self::connection()->exec($query) !== false;
    }

    /**
     * @deprecated 请使用对齐 Laravel 的 DB::select()
     */
    public static function query(string $sql, array $bindings = []): array
    {
        return self::select($sql, $bindings);
    }

    /**
     * @deprecated 请使用对齐 Laravel 的 DB::statement() / DB::affectingStatement()
     */
    public static function execute(string $sql, array $bindings = []): int
    {
        return self::affectingStatement($sql, $bindings);
    }
    
    /**
     * 闭包式事务（自动 commit/rollback，连接断开自动重连重试）
     * 
     * 用法: DB::transaction(function() {
     *          DB::table('users')->where('id', 1)->update(['balance' => 100]);
     *          DB::table('logs')->insert(['action' => 'update_balance']);
     *       });
     * 
     * @param callable $callback 事务闭包
     * @param int $retries 连接丢失时的最大重试次数
     * @return mixed 闭包的返回值
     */
    public static function transaction(callable $callback, int $attempts = 1): mixed
    {
        // Laravel 兼容：外层已在事务中时使用 SQL SAVEPOINT 实现嵌套事务（PG / MySQL / SQLite 通用）
        if (self::inTransaction()) {
            $pdo = self::connection();
            $savepoint = 'omniphp_sp_' . bin2hex(random_bytes(4));
            $pdo->exec("SAVEPOINT {$savepoint}");
            try {
                $result = $callback();
                $pdo->exec("RELEASE SAVEPOINT {$savepoint}");
                return $result;
            } catch (\Throwable $e) {
                try {
                    $pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
                } catch (\Throwable) {
                    // 连接已断开时无需回滚 savepoint
                }
                throw $e;
            }
        }

        for ($attempt = 0; $attempt <= $attempts; $attempt++) {
            self::beginTransaction();
            
            try {
                $result = $callback();
                self::commit();
                return $result;
            } catch (\PDOException $e) {
                self::rollBack();
                
                // 连接丢失且还有重试次数 → 重连后重试整个事务
                if ($attempt < $attempts && self::isConnectionError($e)) {
                    Logger::warning("[DB] Transaction failed due to connection loss, retrying (attempt " . ($attempt + 1) . ")...");
                    self::reconnect();
                    continue;
                }
                
                throw $e;
            } catch (\Throwable $e) {
                self::rollBack();
                throw $e;
            }
        }
        
        throw new \Exception('Transaction failed after all retries');
    }
    
    /**
     * 开始事务
     */
    public static function beginTransaction(): bool
    {
        $pdo = self::connection();
        $started = $pdo->beginTransaction();
        if (!$pdo instanceof AsyncMysqlPdo && !$pdo instanceof AsyncPostgresPdo) {
            self::$inTransaction = $started;
        }
        return $started;
    }
    
    /**
     * 提交事务
     */
    public static function commit(): bool
    {
        self::$inTransaction = false;
        return self::connection()->commit();
    }
    
    /**
     * 回滚事务
     */
    public static function rollBack(): bool
    {
        self::$inTransaction = false;
        try {
            return self::connection()->rollBack();
        } catch (\PDOException $e) {
            // 连接已断开，无法回滚（没关系，MySQL 连接断开会自动回滚未提交的事务）
            Logger::warning("[DB] RollBack failed (connection may be lost): " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * 获取最后插入的 ID
     */
    public static function lastInsertId(): string
    {
        return (string) self::connection()->lastInsertId();
    }
    
    // ==================== 查询日志 & 慢查询检测 ====================
    
    /**
     * 启用查询日志
     * 
     * 用法: DB::enableQueryLog();
     *       // ... 执行查询 ...
     *       $logs = DB::getQueryLog();
     */
    public static function enableQueryLog(): void
    {
        self::$logging = true;
    }
    
    /**
     * 关闭查询日志
     */
    public static function disableQueryLog(): void
    {
        self::$logging = false;
    }
    
    /**
     * 设置慢查询阈值（秒）
     * 
     * 用法: DB::setSlowThreshold(0.5);  // 超过 500ms 记录警告
     */
    public static function setSlowThreshold(float $seconds): void
    {
        self::$slowThreshold = $seconds;
    }
    
    /**
     * 设置日志最大条数
     */
    public static function setMaxLogSize(int $size): void
    {
        self::$maxLogSize = $size;
    }
    
    /**
     * 记录查询日志（由 QueryBuilder 调用）
     * 
     * @param string $sql SQL 语句
     * @param array $bindings 绑定参数
     * @param float $time 执行耗时（秒）
     */
    public static function logQuery(string $sql, array $bindings, float $time): void
    {
        // 慢查询检测（始终开启，不依赖 logging 开关）
        if ($time >= self::$slowThreshold) {
            $timeMs = round($time * 1000, 2);
            $bindStr = empty($bindings) ? '' : ' | Bindings: ' . json_encode($bindings, JSON_UNESCAPED_UNICODE);
            Logger::warning("[DB SLOW] {$timeMs}ms | {$sql}{$bindStr}");
        }
        
        // 查询日志记录（需要开启 logging）
        if (self::$logging) {
            // 防止内存泄漏
            if (count(self::$queryLog) >= self::$maxLogSize) {
                array_shift(self::$queryLog);
            }
            
            self::$queryLog[] = [
                'sql'      => $sql,
                'bindings' => $bindings,
                'time'     => round($time * 1000, 2), // 毫秒
                'slow'     => $time >= self::$slowThreshold,
            ];
        }
    }
    
    /**
     * 获取查询日志
     * 
     * 返回: [
     *   ['sql' => 'SELECT ...', 'bindings' => [...], 'time' => 12.5, 'slow' => false],
     *   ...
     * ]
     */
    public static function getQueryLog(): array
    {
        return self::$queryLog;
    }
    
    /**
     * 获取慢查询日志
     */
    public static function getSlowQueries(): array
    {
        return array_filter(self::$queryLog, fn($log) => $log['slow']);
    }
    
    /**
     * 获取查询统计
     * 
     * 返回: ['total_queries' => 42, 'total_time' => 156.7, 'slow_queries' => 2, 'avg_time' => 3.7]
     */
    public static function getQueryStats(): array
    {
        $total = count(self::$queryLog);
        $totalTime = array_sum(array_column(self::$queryLog, 'time'));
        $slowCount = count(array_filter(self::$queryLog, fn($log) => $log['slow']));
        
        return [
            'total_queries' => $total,
            'total_time'    => round($totalTime, 2),     // 总耗时(ms)
            'slow_queries'  => $slowCount,
            'avg_time'      => $total > 0 ? round($totalTime / $total, 2) : 0,  // 平均耗时(ms)
        ];
    }
    
    /**
     * 清空查询日志
     */
    public static function flushQueryLog(): void
    {
        self::$queryLog = [];
    }
    
    /**
     * 是否已启用查询日志
     */
    public static function isLogging(): bool
    {
        return self::$logging;
    }

    /**
     * 构造原始 SQL 表达式（用于 update / upsert 等原子运算）
     */
    public static function raw(string $expression, array $bindings = []): RawExpression
    {
        return new RawExpression($expression, $bindings);
    }

    /** Upsert 冲突更新策略：原子累加（col = col + $amount） */
    public static function upsertIncrement(int|float $amount = 1): UpsertValue
    {
        return UpsertValue::increment($amount);
    }

    /** Upsert 冲突更新策略：原子递减（col = col - $amount） */
    public static function upsertDecrement(int|float $amount = 1): UpsertValue
    {
        return UpsertValue::decrement($amount);
    }

    /** Upsert 冲突更新策略：保留较小值（如 first_seen_at 只往前推） */
    public static function upsertMin(): UpsertValue
    {
        return UpsertValue::min();
    }

    /** Upsert 冲突更新策略：保留较大值（如 last_seen_at 只往后推） */
    public static function upsertMax(): UpsertValue
    {
        return UpsertValue::max();
    }
}
