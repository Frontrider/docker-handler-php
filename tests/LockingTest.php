<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Locking\ProjectLock;
use DockerHandler\Util\Paths;

final class LockingTest extends TestCase
{
    public function testProjectLockPathIsStableAndProjectScoped(): void
    {
        $first = $this->tempDir();
        $second = $this->tempDir();

        $lockA = ProjectLock::forProject($first);
        $lockB = ProjectLock::forProject($first);
        $lockC = ProjectLock::forProject($second);

        self::assertSame($lockA->path, $lockB->path);
        self::assertNotSame($lockA->path, $lockC->path);
        self::assertStringContainsString('compose-overlay-', $lockA->path);
        self::assertStringEndsWith('.lock', $lockA->path);
    }

    public function testAcquireWritesPidAndReleaseAllowsReuse(): void
    {
        $directory = $this->tempDir();
        $lock = ProjectLock::forProject($directory);

        $lock->acquire();
        self::assertFileExists($lock->path);
        self::assertSame('pid=' . getmypid(), trim($this->read($lock->path)));

        $lock->release();

        $second = ProjectLock::forProject($directory);
        $second->acquire();
        self::assertFileExists($second->path);
        $second->release();
    }

    public function testExplicitLockFile(): void
    {
        $directory = $this->tempDir();
        $path = $directory . '/project.lock';
        $lock = new ProjectLock(Paths::resolve($path));

        $lock->acquire();
        self::assertFileExists($path);
        $lock->release();
    }

    public function testProjectLockWaitsForAnotherProcess(): void
    {
        $directory = $this->tempDir();
        $path = Paths::resolve($directory . '/project.lock');
        $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . '$lock = new DockerHandler\\Locking\\ProjectLock(' . var_export($path, true) . ');'
            . '$lock->acquire();'
            . 'echo "locked\n"; fflush(STDOUT);'
            . 'sleep(2);'
            . '$lock->release();';

        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);

        try {
            self::assertSame("locked\n", fgets($pipes[1]));

            $started = microtime(true);
            $lock = new ProjectLock($path);
            $lock->acquire();
            $elapsed = microtime(true) - $started;
            $lock->release();

            self::assertGreaterThanOrEqual(1.0, $elapsed);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }
}
