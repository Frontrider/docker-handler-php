<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Data\DataDirectory;
use DockerHandler\Exception\DataError;
use DockerHandler\Util\Paths;

final class DataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->unsetEnv(DataDirectory::DATA_ENV);
        $this->unsetEnv('XDG_DATA_HOME');
    }

    public function testExplicitFlagWins(): void
    {
        $directory = $this->tempDir();
        $this->setEnv(DataDirectory::DATA_ENV, $directory . '/from-env');
        $this->setEnv('XDG_DATA_HOME', $directory . '/xdg');

        $resolved = DataDirectory::resolveDataDir($directory . '/from-flag');

        self::assertSame(Paths::resolve($directory . '/from-flag'), $resolved);
    }

    public function testEnvironmentBeatsXdg(): void
    {
        $directory = $this->tempDir();
        $this->setEnv(DataDirectory::DATA_ENV, $directory . '/from-env');
        $this->setEnv('XDG_DATA_HOME', $directory . '/xdg');

        self::assertSame(
            Paths::resolve($directory . '/from-env'),
            DataDirectory::resolveDataDir()
        );
    }

    public function testXdgDefault(): void
    {
        $directory = $this->tempDir();
        $this->setEnv('XDG_DATA_HOME', $directory . '/xdg');

        self::assertSame(
            Paths::resolve($directory . '/xdg/compose-overlay'),
            DataDirectory::resolveDataDir()
        );
    }

    public function testHomeDefault(): void
    {
        $directory = $this->tempDir();
        $this->unsetEnv('XDG_DATA_HOME');
        $this->setEnv('HOME', $directory . '/home');

        self::assertSame(
            Paths::resolve($directory . '/home/.local/share/compose-overlay'),
            DataDirectory::resolveDataDir()
        );
    }

    public function testRelativeFlagIsResolvedFromCwd(): void
    {
        $directory = $this->tempDir();
        chdir($directory);

        self::assertSame(
            Paths::resolve($directory . '/data'),
            DataDirectory::resolveDataDir('data')
        );
    }

    public function testEmptyEnvironmentValueFallsBack(): void
    {
        $directory = $this->tempDir();
        $this->setEnv(DataDirectory::DATA_ENV, '   ');
        $this->setEnv('XDG_DATA_HOME', $directory . '/xdg');

        self::assertSame(
            Paths::resolve($directory . '/xdg/compose-overlay'),
            DataDirectory::resolveDataDir()
        );
    }

    public function testFileIsRejected(): void
    {
        $directory = $this->tempDir();
        $path = $this->write($directory . '/data', 'not a folder');

        $this->expectException(DataError::class);
        $this->expectExceptionMessage('not a directory');
        DataDirectory::resolveDataDir($path);
    }
}
