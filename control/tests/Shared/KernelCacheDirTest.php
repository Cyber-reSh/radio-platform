<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Kernel;
use PHPUnit\Framework\TestCase;

/** Der Zwischenspeicher liegt, wo APP_CACHE_DIR sagt; das Abbild legt ihn so außerhalb des Volumes für var/ ab (#44). */
final class KernelCacheDirTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['APP_CACHE_DIR']);
    }

    public function testDefaultsToVarCacheOfTheEnvironment(): void
    {
        unset($_SERVER['APP_CACHE_DIR']);
        $kernel = new Kernel('prod', false);
        self::assertSame($kernel->getProjectDir().'/var/cache/prod', $kernel->getCacheDir());
    }

    public function testFollowsAppCacheDirPerEnvironment(): void
    {
        $_SERVER['APP_CACHE_DIR'] = '/app/cache';
        self::assertSame('/app/cache/prod', (new Kernel('prod', false))->getCacheDir());
        $_SERVER['APP_CACHE_DIR'] = '/tmp/radio-cache/';
        self::assertSame('/tmp/radio-cache/test', (new Kernel('test', false))->getCacheDir());
    }

    public function testRejectsRelativePath(): void
    {
        $_SERVER['APP_CACHE_DIR'] = 'cache';
        $this->expectExceptionMessage('APP_CACHE_DIR muss ein absoluter Pfad sein, etwa /app/cache, ist aber „cache“.');
        (new Kernel('prod', false))->getCacheDir();
    }
}
