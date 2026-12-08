<?php

declare(strict_types=1);

namespace OmniPHP\Tests;

use Composer\InstalledVersions;
use OmniPHP\Application;
use OmniPHP\Http\ClientLoop;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class EventLoopTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testClientLoopRunsInsideAndOutsideFiber(): void
    {
        Loop::reset();
        $outside = ClientLoop::run(static function (): string {
            Async::delay(0.005);
            return 'outside-ok';
        });
        self::assertSame('outside-ok', $outside);

        $inside = Async::run(static function (): string {
            return ClientLoop::run(static function (): string {
                Async::delay(0.005);
                return 'inside-ok';
            });
        });
        self::assertSame('inside-ok', $inside);
    }

    public function testLoopComesFromStandaloneAsyncPackage(): void
    {
        $package = InstalledVersions::getInstallPath('owner888/php-async');
        self::assertNotNull($package);
        $source = new \ReflectionClass(Loop::class)->getFileName();
        self::assertSame(realpath($package . '/src/Loop.php'), realpath($source));
    }

    public function testFiberServerConfigUsesRuntimePaths(): void
    {
        $cfg = Application::fiberServerConfig('test-svc', workers: 3);
        self::assertSame(3, $cfg->workers);
        self::assertStringEndsWith('/test-svc.pid', (string) $cfg->pidFile);
        self::assertStringEndsWith('/logs/test-svc.log', (string) $cfg->logFile);
    }
}
