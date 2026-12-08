<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Project\Project;
use DockerHandler\Util\Paths;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    /** @var array<string, string> */
    private array $environment = [];

    private string $workingDirectory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $environment = getenv();
        $this->environment = is_array($environment) ? $environment : [];
        $this->workingDirectory = Paths::cwd();
    }

    protected function tearDown(): void
    {
        $current = getenv();
        if (is_array($current)) {
            foreach (array_keys($current) as $name) {
                if (!array_key_exists($name, $this->environment)) {
                    putenv($name);
                }
            }
        }
        foreach ($this->environment as $name => $value) {
            putenv($name . '=' . $value);
        }

        if ($this->workingDirectory !== '') {
            @chdir($this->workingDirectory);
        }

        foreach (array_reverse($this->tempDirs) as $directory) {
            $this->removeRecursive($directory);
        }
        $this->tempDirs = [];

        parent::tearDown();
    }

    protected function tempDir(string $prefix = 'docker-handler'): string
    {
        $directory = rtrim(sys_get_temp_dir(), '/') . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('cannot create temporary directory: ' . $directory);
        }
        $this->tempDirs[] = $directory;
        return Paths::resolve($directory);
    }

    protected function write(string $path, string $content): string
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('cannot create directory: ' . $directory);
        }
        file_put_contents($path, $content);
        return Paths::resolve($path);
    }

    protected function project(string $directory, string $compose, ?string $name = 'demo'): Project
    {
        $composeFile = $this->write($directory . '/compose.yaml', $compose);
        return new Project(
            directory: Paths::resolve($directory),
            composeFile: $composeFile,
            projectName: $name,
        );
    }

    /**
     * Copy an unmodified compose fixture into a temporary project directory.
     */
    /**
     * @param array<string, string> $values
     */
    protected function stageFixture(string $name, ?string $target = null, array $values = []): string
    {
        $source = __DIR__ . '/compose/' . trim($name, '/');
        if (!is_dir($source)) {
            throw new \RuntimeException('fixture not found: ' . $source);
        }

        $target ??= $this->tempDir();
        $this->copyTree($source, $target);

        if ($values !== []) {
            foreach (scandir($target) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->substituteFixtureValues($target . '/' . $entry, $values);
            }
        }
        return Paths::resolve($target);
    }

    /**
     * @param array<string, string> $values
     */
    private function substituteFixtureValues(string $path, array $values): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->substituteFixtureValues($path . '/' . $entry, $values);
            }
            return;
        }

        if (!in_array(pathinfo($path, PATHINFO_EXTENSION), ['yaml', 'yml', 'env'], true)) {
            return;
        }
        $text = file_get_contents($path);
        if ($text === false) {
            return;
        }
        foreach ($values as $key => $value) {
            $text = str_replace('${' . $key . '}', $value, $text);
        }
        file_put_contents($path, $text);
    }

    private function copyTree(string $source, string $target): void
    {
        if (is_dir($source)) {
            if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
                throw new \RuntimeException('cannot create directory: ' . $target);
            }
            foreach (scandir($source) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->copyTree($source . '/' . $entry, $target . '/' . $entry);
            }
            return;
        }

        if (!copy($source, $target)) {
            throw new \RuntimeException('cannot copy fixture file: ' . $source);
        }
    }

    protected function setEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
    }

    protected function unsetEnv(string $name): void
    {
        putenv($name);
    }

    protected function read(string $path): string
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException('cannot read: ' . $path);
        }
        return $contents;
    }

    private function removeRecursive(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeRecursive($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
