<?php

declare(strict_types=1);

namespace OmniPHP\Tests;

use Composer\InstalledVersions;
use OmniPHP\Application;
use OmniPHP\Http\ClientLoop;
use Owner888\Async\Loop;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop\Driver;
use Revolt\EventLoop\Driver\IoPollDriver;
use Workerman\Events\Fiber;
use Workerman\Worker;

final class EventLoopTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testApplicationAlwaysSelectsFiber(): void
    {
        $previous = Worker::$eventLoopClass;
        $pidFile = Worker::$pidFile;
        $logFile = Worker::$logFile;
        $stdoutFile = Worker::$stdoutFile;
        try {
            Worker::$eventLoopClass = \Workerman\Events\Select::class;
            Application::workerman('test');
            self::assertSame(Fiber::class, Worker::$eventLoopClass);
            self::assertInstanceOf(ClientLoop::class, Loop::scheduler());
            self::assertSame(1, new \ReflectionMethod(Application::class, 'workerman')->getNumberOfParameters());
        } finally {
            Worker::$eventLoopClass = $previous;
            Worker::$pidFile = $pidFile;
            Worker::$logFile = $logFile;
            Worker::$stdoutFile = $stdoutFile;
        }
    }

    public function testLoopComesFromStandaloneAsyncPackage(): void
    {
        $package = InstalledVersions::getInstallPath('owner888/php-async');
        self::assertNotNull($package);
        $source = new \ReflectionClass(Loop::class)->getFileName();
        self::assertSame(realpath($package . '/src/Loop.php'), realpath($source));
    }

    public function testFiberEventLoopHasItsRequiredDriver(): void
    {
        $driver = new Fiber()->driver();
        self::assertInstanceOf(Driver::class, $driver);

        if (class_exists(\Io\Poll\Context::class)
            && !extension_loaded('uv')
            && !extension_loaded('ev')
            && !extension_loaded('event')
            && !getenv('REVOLT_DRIVER')
            && !getenv('REVOLT_DRIVER_DEBUG_TRACE')) {
            self::assertInstanceOf(IoPollDriver::class, $driver);
        }
    }
}
