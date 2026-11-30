<?php

declare(strict_types=1);

namespace OmniPHP\Queue;

use Exception;
use OmniPHP\Config;
use Owner888\Async\AbortController;
use Owner888\Async\AbortError;
use Workerman\Timer;
use Workerman\Worker;

/**
 * 消费者类 - 用于处理队列中的任务
 */
class Consumer
{
    private RedisQueue $queue;
    private array $handlers;
    private bool $running = false;
    private bool $started = false;
    private ?int $timerId = null;
    private ?AbortController $abort = null;
    private array $claimedTasks = [];
    private float $nextClaimAt = 0.0;
    private int $processedCount = 0;
    private int $failedCount = 0;

    public function __construct(string $queueType = 'default', ?RedisQueue $queue = null)
    {
        $this->queue = $queue ?? new RedisQueue($queueType);
        $this->loadHandlers();

        // 启动时清理僵尸 consumer + 把 idle pending 拉回本 consumer
        // 不清理会累积成百上千个，最终拖垮 Redis Stream 调度
        try {
            $cleanup = $this->queue->cleanupStaleConsumers();
            if ($cleanup['removed'] > 0 || $cleanup['reclaimed_pending'] > 0) {
                echo sprintf(
                    "[Consumer] cleanup on %s: removed=%d, kept=%d, reclaimed_pending=%d\n",
                    $queueType,
                    $cleanup['removed'],
                    $cleanup['kept'],
                    $cleanup['reclaimed_pending'],
                );
            }
        } catch (\Throwable $e) {
            echo "[Consumer] cleanupStaleConsumers failed: " . $e->getMessage() . "\n";
        }
    }

    /**
     * 加载任务处理器
     */
    private function loadHandlers(): void
    {
        $this->handlers = Config::get('queue.handlers', []);
    }

    /**
     * 开始消费任务
     */
    public function consume(): void
    {
        if ($this->started) {
            return;
        }

        echo "[Consumer] Started at " . date('Y-m-d H:i:s') . "\n";
        $stats = $this->queue->stats();
        echo "[Consumer] Mode: {$stats['mode']}\n";
        echo "[Consumer] Listening on queue: {$stats['queue']}\n";
        if (($stats['mode'] ?? '') === 'streams') {
            echo "[Consumer] Listening on stream: {$stats['stream']} (group: {$stats['group']})\n";
        }

        $this->started = true;
        $this->running = true;
        $this->abort = new AbortController();
        $this->schedule(0.001);
    }

    private function schedule(float $delay): void
    {
        if ($this->running) {
            $this->timerId = Timer::delay($delay, $this->tick(...));
        }
    }

    private function tick(): void
    {
        $this->timerId = null;
        if (!$this->running) {
            return;
        }

        $delay = 0.001;
        try {
            // 每轮最多处理一个任务；任务完成后才安排下一轮，避免 Fiber 挂起时重入。
            if ($this->claimedTasks === [] && microtime(true) >= $this->nextClaimAt) {
                $this->claimedTasks = $this->queue->claimStalePending();
                $this->nextClaimAt = microtime(true) + 3.0;
            }

            $task = $this->claimedTasks !== []
                ? array_shift($this->claimedTasks)
                : $this->queue->pop(3, $this->abort?->signal);

            if ($task !== null) {
                $this->processTask($task);
                $this->checkMemory();
            } else {
                $this->checkMemory();
            }
        } catch (AbortError $e) {
            if ($this->running) {
                echo "[ERROR] Consumer aborted unexpectedly: " . $e->getMessage() . "\n";
                $delay = 1.0;
            }
        } catch (\Throwable $e) {
            echo "[ERROR] Consumer error: " . $e->getMessage() . "\n";
            $delay = 1.0;
        } finally {
            $this->schedule($delay);
        }
    }

    /**
     * 处理单个任务
     *
     * 防 hang 策略：
     *  - set_time_limit(N) 给 PHP 自带的 max_execution_time 上限（N=120s 默认够 AI 调用）
     *  - 不管成功失败都必须 ack，否则消息永远 pending 拖死 stream group
     *  - catch Throwable 而不只是 Exception（捕获 Error / 致命错误）
     */
    private function processTask(array $task): void
    {
        $startTime = microtime(true);
        $job = $task['job'] ?? 'unknown';
        $taskId = $task['id'] ?? 'unknown';
        $maxSec = (int)Config::get('queue.consumer.task_timeout_sec', 120);

        echo "[PROCESS] Task {$taskId} - Job: {$job}\n";

        // PHP 级 hard timeout（防 cURL / AI 长 hang）
        set_time_limit($maxSec);

        try {
            $handler = $this->getHandler($job);
            if ($handler === null) {
                throw new Exception("Handler not found for job: {$job}");
            }

            $result = $handler->handle($task['data'] ?? []);

            $duration = round((microtime(true) - $startTime) * 1000, 2);
            echo "[SUCCESS] Task {$taskId} completed in {$duration}ms\n";

            $this->queue->ack($task);
            $this->processedCount++;
        } catch (\Throwable $e) {
            // catch Throwable 抓住 Error/TypeError 也确保 ack
            $duration = round((microtime(true) - $startTime) * 1000, 2);
            echo "[ERROR] Task {$taskId} failed in {$duration}ms: " . $e->getMessage() . "\n";

            // failed() 内部已经 ack 了，所以这里不需要再调
            try {
                $this->queue->failed($task, $e->getMessage());
            } catch (\Throwable $e2) {
                // 兜底：failed() 自己崩了，至少强行 ack 不让消息再次重试
                $this->queue->ack($task);
                echo "[ERROR] failed() also threw: " . $e2->getMessage() . " — force-acked\n";
            }
            $this->failedCount++;
        } finally {
            // 重置 time_limit，等下一轮 pop 重新设
            set_time_limit(0);
        }
    }

    /**
     * 获取任务处理器
     */
    private function getHandler(string $job): ?HandlerInterface
    {
        $handlerClass = $this->handlers[$job] ?? null;

        if ($handlerClass === null || !class_exists($handlerClass)) {
            return null;
        }

        return new $handlerClass();
    }

    /**
     * 检查内存使用
     */
    private function checkMemory(): void
    {
        $memory = memory_get_usage(true);
        $maxMemory = Config::get('queue.consumer.max_memory', 128 * 1024 * 1024);

        if ($memory > $maxMemory) {
            echo "[WARNING] Memory usage: " . round($memory / 1024 / 1024, 2) . "MB, restarting...\n";
            $this->stop();
            // 当前消费者运行在独立 Worker，退出后由 master 拉起新进程。
            Worker::stopAll();
        }
    }

    /**
     * 停止消费者
     */
    public function stop(): void
    {
        if (!$this->running) {
            return;
        }
        $this->running = false;
        $this->abort?->abort('Consumer stopping');
        if ($this->timerId !== null) {
            Timer::del($this->timerId);
            $this->timerId = null;
        }
        // 未处理的 claimed 消息不 ack，留在 Redis pending 供之后恢复。
        $this->claimedTasks = [];
        echo "[Consumer] Stopping gracefully...\n";
        echo "[Consumer] Processed: {$this->processedCount}, Failed: {$this->failedCount}\n";
    }

    /**
     * 获取统计信息
     */
    public function getStats(): array
    {
        return [
            'processed' => $this->processedCount,
            'failed' => $this->failedCount,
            'queue_size' => $this->queue->size(),
            'memory' => round(memory_get_usage(true) / 1024 / 1024, 2) . 'MB',
        ];
    }
}

/**
 * 任务处理器接口
 */
interface HandlerInterface
{
    /**
     * 处理任务
     * @param array $data 任务数据
     * @return mixed
     */
    public function handle(array $data);
}
