<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Paths;
use DockerHandler\Util\Process;
use DockerHandler\Util\ProcessResult;
use DockerHandler\Volumes\VolumeManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Integration check against real udocker, using the PHP engine as a library.
 *
 * It auto-detects udocker from UDOCKER_COMPOSE_UDOCKER, PATH, or the local
 * venv created by python.sh. Set DOCKER_HANDLER_UDOCKER_INTEGRATION=0 to skip.
 */
#[Group('integration')]
final class UdockerIntegrationTest extends TestCase
{
    private static ?string $localUdocker = null;

    protected function setUp(): void
    {
        parent::setUp();

        $enabled = strtolower(trim((string) getenv('DOCKER_HANDLER_UDOCKER_INTEGRATION')));
        if (in_array($enabled, ['0', 'false', 'no', 'off'], true)) {
            $this->markTestSkipped('udocker integration test disabled by environment');
        }

        $local = self::findLocalUdocker();
        if ($local === null) {
            $this->markTestSkipped(
                'udocker is not installed; run ./python.sh or install udocker on PATH'
            );
        }

        self::$localUdocker = $local;
        putenv('UDOCKER_COMPOSE_UDOCKER=' . $local);
        putenv('PATH=' . dirname($local) . PATH_SEPARATOR . (getenv('PATH') ?: ''));

        $this->ensureImage('busybox:latest');
    }

    private function ensureImage(string $image): void
    {
        $inspect = $this->process(['udocker', 'inspect', $image], 30.0);
        if ($inspect->exitCode === 0) {
            return;
        }

        $last = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $last = $this->process(['udocker', 'pull', $image], 180.0);
            if ($last->exitCode === 0) {
                return;
            }
            sleep(2);
        }

        self::fail(
            "could not pull {$image} for the udocker integration test:\n"
            . ($last?->stderr ?? '') . ($last?->stdout ?? '')
        );
    }

    public static function compatibleServiceCases(): array
    {
        return [
            'environment variable' => ['basic', 'out/basic', 'hello', 'bind'],
            'env_file values' => ['env_file', 'out/env_file', 'from-file', 'bind'],
            'file secret' => ['secret', 'out/secret', 'hunter2', 'bind'],
            'file config' => ['config', 'out/config', 'listen = true', 'bind'],
            'named volume' => ['named', 'named', 'named-ok', 'named'],
            'depends_on start order' => ['depends_second', 'out/depends', "first\nsecond", 'bind'],
        ];
    }

    #[DataProvider('compatibleServiceCases')]
    #[TestDox('udocker runs compatible compose case and verifies its output')]
    public function testUdockerRunsCompatibleComposeCase(
        string $service,
        string $marker,
        string $expected,
        string $markerKind
    ): void {
        [$projectDirectory, $dataDirectory, $projectKey] = $this->prepareProject('udocker-features');

        $engine = new UdockerCompose(
            [$projectDirectory . '/compose.yaml'],
            null,
            null,
            null,
            $projectDirectory
        );

        self::assertSame(0, $engine->cmdUp([$service], true));

        try {
            $path = $markerKind === 'named'
                ? $dataDirectory . '/volumes/' . $projectKey . '/feat_data/' . $marker
                : $projectDirectory . '/' . $marker;
            $this->waitForContent($path, $expected, $projectDirectory, 180.0);
            self::assertSame($expected, rtrim($this->read($path), "\r\n"));
        } finally {
            $engine->cmdDown();
        }
    }

    #[TestDox('udocker backend: compose fixture runs through the PHP engine and real udocker')]
    public function testUdockerBackendRunsComposeFixtureOnActualUdocker(): void
    {
        [$projectDirectory, $dataDirectory, $projectKey] = $this->prepareProject();

        $engine = new UdockerCompose(
            [$projectDirectory . '/compose.yaml'],
            null,
            null,
            null,
            $projectDirectory
        );

        self::assertSame(0, $engine->cmdUp(null, true));

        $down = null;
        try {
            $this->waitForLocalFile($projectDirectory . '/out/udocker-ok', $projectDirectory, 180.0);
            $this->assertOutputs($projectDirectory, $dataDirectory, $projectKey);
        } finally {
            $down = $engine->cmdDown();
        }

        self::assertSame(0, $down);

        $inspect = $this->process(['udocker', 'inspect', $projectKey . '_smoke'], 30.0);
        self::assertNotSame(0, $inspect->exitCode, 'udocker container should be removed by down');
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function prepareProject(string $fixture = 'udocker-smoke'): array
    {
        $projectDirectory = $this->tempDir('udocker-integration');
        $this->stageFixture($fixture, $projectDirectory);
        mkdir($projectDirectory . '/out', 0777, true);

        $project = ProjectResolver::resolveProject($projectDirectory);
        $dataDirectory = Paths::resolve($projectDirectory . '/data');
        $plan = VolumeManager::prepareVolumeLinks($project, $dataDirectory);
        self::assertNotEmpty($plan->mappings);

        $this->chmodTree($projectDirectory, 0777);

        return [
            $projectDirectory,
            $dataDirectory,
            ProjectResolver::normalizeProjectName(basename($projectDirectory)),
        ];
    }

    private function assertOutputs(
        string $projectDirectory,
        string $dataDirectory,
        string $projectKey
    ): void {
        $marker = $projectDirectory . '/out/udocker-ok';
        self::assertFileExists($marker);
        self::assertSame('udocker-ok', trim($this->read($marker)));

        $namedFile = $dataDirectory . '/volumes/' . $projectKey . '/smoke_data/named-ok';
        self::assertFileExists($namedFile);
        self::assertSame('named-ok', trim($this->read($namedFile)));
    }

    private function waitForLocalFile(string $path, string $projectDirectory, float $timeout): void
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (is_file($path) && filesize($path) > 0) {
                return;
            }
            usleep(250_000);
        }

        $log = $projectDirectory . '/.udocker-compose/logs/smoke.log';
        $detail = is_file($log) ? $this->read($log) : '(no smoke.log)';
        self::fail("timed out waiting for {$path}:\n{$detail}");
    }

    private function waitForContent(
        string $path,
        string $expected,
        string $projectDirectory,
        float $timeout
    ): void {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (is_file($path) && rtrim($this->read($path), "\r\n") === $expected) {
                return;
            }
            usleep(250_000);
        }

        $logs = [];
        foreach (glob($projectDirectory . '/.udocker-compose/logs/*.log') ?: [] as $log) {
            $logs[] = basename($log) . ":\n" . $this->read($log);
        }
        self::fail(
            "timed out waiting for expected content in {$path}:\n{$expected}\n\n"
            . implode("\n\n", $logs)
        );
    }

    private static function findLocalUdocker(): ?string
    {
        if (self::$localUdocker !== null) {
            return self::$localUdocker;
        }

        $candidates = [];
        $configured = getenv('UDOCKER_COMPOSE_UDOCKER');
        if (is_string($configured) && $configured !== '') {
            $candidates[] = $configured;
        }

        $found = Executable::which('udocker');
        if ($found !== null) {
            $candidates[] = $found;
        }

        $root = dirname(__DIR__);
        $candidates[] = $root . '/venv/bin/udocker';
        $candidates[] = $root . '/.venv/bin/udocker';

        foreach ($candidates as $candidate) {
            if (!is_file($candidate) || !is_executable($candidate)) {
                continue;
            }
            try {
                $result = Process::run([$candidate, 'version'], null, null, true, 15.0);
                if ($result->exitCode === 0) {
                    return $candidate;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        return null;
    }

    /**
     * @param list<string> $argv
     */
    private function process(
        array $argv,
        float $timeout = 60.0,
        ?string $cwd = null
    ): ProcessResult {
        try {
            return Process::run($argv, $cwd, null, true, $timeout);
        } catch (\Throwable $error) {
            $this->markTestSkipped('process execution is not permitted: ' . $error->getMessage());
        }
    }

    private function chmodTree(string $path, int $mode): void
    {
        if (is_link($path)) {
            return;
        }
        if (is_dir($path)) {
            @chmod($path, $mode);
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->chmodTree($path . '/' . $entry, $mode);
            }
            return;
        }
        @chmod($path, $mode);
    }
}
