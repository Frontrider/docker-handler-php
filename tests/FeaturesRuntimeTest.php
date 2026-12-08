<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Paths;
use DockerHandler\Util\Process;
use DockerHandler\Volumes\VolumeManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

#[Group('integration')]
final class FeaturesRuntimeTest extends TestCase
{
    private static ?string $skipReason = null;
    private static ?string $projectDirectory = null;
    private static ?string $dataDirectory = null;
    private static ?string $projectKey = null;
    private static ?UdockerCompose $engine = null;
    private static int $httpPort = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$skipReason !== null) {
            $this->markTestSkipped(self::$skipReason);
        }
    }

    public static function setUpBeforeClass(): void
    {
        $enabled = strtolower(trim((string) getenv('DOCKER_HANDLER_UDOCKER_INTEGRATION')));
        if (in_array($enabled, ['0', 'false', 'no', 'off'], true)) {
            self::$skipReason = 'udocker integration test disabled by environment';
            return;
        }
        $udocker = self::findUdocker();
        if ($udocker === null) {
            self::$skipReason = 'udocker is not installed; run ./python.sh';
            return;
        }
        putenv('UDOCKER_COMPOSE_UDOCKER=' . $udocker);
        putenv('PATH=' . dirname($udocker) . PATH_SEPARATOR . (getenv('PATH') ?: ''));

        self::ensureImage('busybox:latest');

        $project = sys_get_temp_dir() . '/dh-features-' . bin2hex(random_bytes(4));
        self::$httpPort = self::freePort();
        self::copyTree(__DIR__ . '/integration/features', $project);
        self::substitute($project, ['HTTP_PORT' => (string) self::$httpPort]);
        mkdir($project . '/out', 0777, true);
        file_put_contents($project . '/out/index.html', "service-name-ok\n");
        self::chmodTree($project, 0777);

        $resolved = \DockerHandler\Project\ProjectResolver::resolveProject($project);
        self::$projectDirectory = $project;
        self::$dataDirectory = Paths::resolve($project . '/data');
        self::$projectKey = \DockerHandler\Project\ProjectResolver::normalizeProjectName(basename($project));
        VolumeManager::prepareVolumeLinks($resolved, self::$dataDirectory);

        self::$engine = new UdockerCompose(
            [$project . '/compose.yaml'],
            null,
            null,
            null,
            $project
        );

        if (self::$engine->cmdUp(null, true) !== 0) {
            throw new \RuntimeException('udocker features fixture failed to start');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$engine !== null) {
            self::$engine->cmdDown();
        }
        if (self::$projectDirectory !== null) {
            self::removeTree(self::$projectDirectory);
        }
    }

    #[TestDox('udocker feature: command')]
    public function testCommand(): void
    {
        self::assertSame("command\n", $this->waitFor('out/command'));
    }

    #[TestDox('udocker feature: entrypoint')]
    public function testEntrypoint(): void
    {
        self::assertSame("entrypoint\n", $this->waitFor('out/entrypoint'));
    }

    #[TestDox('udocker feature: environment')]
    public function testEnvironment(): void
    {
        self::assertSame('hello', $this->waitFor('out/environment'));
    }

    #[TestDox('udocker feature: env_file')]
    public function testEnvFile(): void
    {
        self::assertSame('from-file', $this->waitFor('out/env_file'));
    }

    #[TestDox('udocker feature: working_dir')]
    public function testWorkingDir(): void
    {
        self::assertSame("/tmp\n", $this->waitFor('out/working_dir'));
    }

    #[TestDox('udocker feature: user')]
    public function testUser(): void
    {
        self::assertSame("1000\n", $this->waitFor('out/user'));
    }

    #[TestDox('udocker feature: hostname')]
    public function testHostname(): void
    {
        self::assertSame('feature-host', $this->waitFor('out/hostname'));
    }

    #[TestDox('udocker feature: extra_hosts')]
    public function testExtraHosts(): void
    {
        $text = $this->waitFor('out/extra_hosts');
        self::assertStringContainsString('feature-extra', $text);
        self::assertStringContainsString('1.2.3.4', $text);
    }

    #[TestDox('udocker feature: external_links')]
    public function testExternalLinks(): void
    {
        self::assertStringContainsString('feature-db', $this->waitFor('out/external_links'));
    }

    #[TestDox('udocker feature: depends_on')]
    public function testDependsOn(): void
    {
        self::assertSame("first\nsecond\n", $this->waitFor('out/depends_on', 2));
    }

    #[TestDox('udocker feature: bind volume')]
    public function testBindVolume(): void
    {
        self::assertSame("bind\n", $this->waitFor('out/bind'));
    }

    #[TestDox('udocker feature: named volume')]
    public function testNamedVolume(): void
    {
        $path = self::$dataDirectory . '/volumes/' . self::$projectKey . '/feature_data/named';
        self::assertSame("named\n", $this->waitFile($path));
    }

    #[TestDox('udocker feature: secret')]
    public function testSecret(): void
    {
        self::assertSame("hunter2\n", $this->waitFor('out/secret'));
    }

    #[TestDox('udocker feature: config')]
    public function testConfig(): void
    {
        self::assertSame("listen = true\n", $this->waitFor('out/config'));
    }

    #[TestDox('udocker feature: include')]
    public function testInclude(): void
    {
        self::assertSame("include\n", $this->waitFor('out/include'));
    }

    #[TestDox('udocker feature: container_name')]
    public function testContainerName(): void
    {
        $result = $this->process(['udocker', 'inspect', 'feature_named_container']);
        self::assertSame(0, $result->exitCode, $result->stderr);
    }

    #[TestDox('udocker feature: service name resolution')]
    public function testServiceNameResolution(): void
    {
        $url = 'http://127.0.0.1:' . self::$httpPort . '/index.html';
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline && !is_string(@file_get_contents($url))) {
            usleep(250_000);
        }
        self::assertStringContainsString('service-name-ok', (string) @file_get_contents($url));

        $hosts = self::$projectDirectory . '/.udocker-compose/network/hosts';
        $result = Process::run([
            'udocker', 'run',
            '-v', $hosts . ':/etc/hosts',
            'busybox:latest',
            'wget', '-q', '-O', '-',
            'http://network_server:' . self::$httpPort . '/index.html',
        ], null, null, true, 60.0);

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertStringContainsString('service-name-ok', $result->stdout);
    }

    private function waitFor(string $relative, int $minimumLines = 1): string
    {
        return $this->waitFile(self::$projectDirectory . '/' . $relative, $minimumLines);
    }

    private function waitFile(string $path, int $minimumLines = 1): string
    {
        $deadline = microtime(true) + 120;
        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                $text = $this->read($path);
                $lines = preg_split('/\R/', rtrim($text, "\r\n")) ?: [];
                if (count($lines) >= $minimumLines) {
                    return $text;
                }
            }
            usleep(250_000);
        }

        $logs = [];
        foreach (glob(self::$projectDirectory . '/.udocker-compose/logs/*.log') ?: [] as $log) {
            $logs[] = basename($log) . ":\n" . $this->read($log);
        }
        self::fail("timed out waiting for {$path}\n\n" . implode("\n\n", $logs));
    }

    /**
     * @param list<string> $argv
     */
    private function process(array $argv): \DockerHandler\Util\ProcessResult
    {
        return Process::run($argv, null, null, true, 30.0);
    }

    private static function findUdocker(): ?string
    {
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
                if (Process::run([$candidate, 'version'], null, null, true, 15.0)->exitCode === 0) {
                    return $candidate;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        return null;
    }

    private static function ensureImage(string $image): void
    {
        if (Process::run(['udocker', 'inspect', $image], null, null, true, 30.0)->exitCode === 0) {
            return;
        }
        for ($i = 0; $i < 3; $i++) {
            $result = Process::run(['udocker', 'pull', $image], null, null, true, 180.0);
            if ($result->exitCode === 0) {
                return;
            }
            sleep(2);
        }
        throw new \RuntimeException("could not pull {$image}");
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new \RuntimeException('could not allocate a free port');
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    /**
     * @param array<string, string> $values
     */
    private static function substitute(string $root, array $values): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            if (!in_array($file->getExtension(), ['yaml', 'yml', 'env'], true)) {
                continue;
            }
            $text = file_get_contents($file->getPathname());
            if ($text === false) {
                continue;
            }
            foreach ($values as $key => $value) {
                $text = str_replace('${' . $key . '}', $value, $text);
            }
            file_put_contents($file->getPathname(), $text);
        }
    }

    private static function copyTree(string $source, string $target): void
    {
        if (is_dir($source)) {
            if (!is_dir($target)) {
                mkdir($target, 0777, true);
            }
            foreach (scandir($source) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                self::copyTree($source . '/' . $entry, $target . '/' . $entry);
            }
            return;
        }
        copy($source, $target);
    }

    private static function removeTree(string $path): void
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
            self::removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }

    private static function chmodTree(string $path, int $mode): void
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
                self::chmodTree($path . '/' . $entry, $mode);
            }
            return;
        }
        @chmod($path, $mode);
    }
}
