<?php

declare(strict_types=1);

namespace OmniPHP\Database;

use Fiber;
use WeakMap;

/** Tracks only database drivers that acquired Fiber-local state during a request. */
final class FiberDatabaseState
{
    /** @var ?WeakMap<Fiber, array<int, AsyncMysqlPdo|AsyncPostgresPdo>> */
    private static ?WeakMap $drivers = null;

    public static function track(Fiber $fiber, AsyncMysqlPdo|AsyncPostgresPdo $driver): void
    {
        $map = self::$drivers ??= new WeakMap();
        $id = spl_object_id($driver);
        if (isset($map[$fiber][$id])) {
            return;
        }
        $drivers = $map[$fiber] ?? [];
        $drivers[$id] = $driver;
        $map[$fiber] = $drivers;
    }

    /** Release the current request's database state without touching any sibling Fiber. */
    public static function clearCurrent(): void
    {
        $map = self::$drivers;
        if ($map === null || ($fiber = Fiber::getCurrent()) === null) {
            return;
        }
        $drivers = $map[$fiber] ?? [];
        unset($map[$fiber]);
        if (count($map) === 0) {
            self::$drivers = null;
        }
        foreach ($drivers as $driver) {
            $driver->clearFiberState($fiber);
        }
    }
}
