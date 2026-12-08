<?php

declare(strict_types=1);

namespace OmniPHP\Queue;

/**
 * 任务处理器接口
 */
interface HandlerInterface
{
    /**
     * 处理任务
     *
     * @param array $data 任务数据
     * @return mixed
     */
    public function handle(array $data);
}
