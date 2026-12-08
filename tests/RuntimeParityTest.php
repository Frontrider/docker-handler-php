<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Caddy\Caddy;
use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Paths;
use DockerHandler\Util\Process;
use DockerHandler\Volumes\VolumeManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Run the all-features stack once with Docker Compose and once with udocker,
 * then compare the observable side effects of both runs.
 *
 * These tests skip when Docker Compose or its daemon is unavailable; they are
 * meant to be the runtime counterpart of DockerComposeParityTest.
 */
#[Group('integration')]
final class RuntimeParityTest extends TestCase
{
    private const DEPENDENCY_FILES = ['depends_on', 'completed_after', 'health_dep'];
    private const STORAGE_FILES = [
        'bind',
        'named',
        'anonymous',
        'local_tmpfs',
        'local_bind',
        'tmpfs_service',
        'secret',
        'config',
    ];
    private const SERVICE_FILES = ['network'];
    private const RESOLVER_FILES = ['dns'];
    private const LIMIT_FILES = ['ulimits'];

    private static ?string $base = null;
    private static ?string $dockerProject = null;
    private static ?string $udockerProject = null;
    private static ?string $udockerData = null;
    private static ?array $results = null;
    private static ?\Throwable $failure = null;
    private static ?UdockerCompose $udockerEngine = null;

    protected function setUp(): void
    {
        parent::setUp();
        $disabled = strtolower(trim((string) getenv('DOCKER_HANDLER_UDOCKER_INTEGRATION')));
        if (in_array($disabled, ['0', 'false', 'no', 'off'], true)) {
            $this->markTestSkipped('runtime integration tests disabled by environment');
        }
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('runtime parity needs a POSIX host');
        }
        if (!self::dockerComposeAvailable()) {
            $this->markTestSkipped('docker compose daemon is not available');
        }
        if (self::findUdocker() === null) {
            $this->markTestSkipped('udocker is not installed; run ./python.sh');
        }
        self::ensureBusybox();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopDocker();
        if (self::$udockerEngine !== null) {
            try {
                self::$udockerEngine->cmdDown();
            } catch (\Throwable) {
            }
        }
        if (self::$base !== null) {
            self::removeTree(self::$base);
        }
        self::$base = null;
        self::$dockerProject = null;
        self::$udockerProject = null;
        self::$udockerData = null;
        self::$results = null;
        self::$failure = null;
        self::$udockerEngine = null;
        parent::tearDownAfterClass();
    }

    #[TestDox('Docker Compose and udocker dependency results match')]
    public function testDependencyResultsMatch(): void
    {
        [$docker, $udocker] = self::results();

        self::assertSame(
            array_intersect_key($docker['files'], array_flip(self::DEPENDENCY_FILES)),
            array_intersect_key($udocker['files'], array_flip(self::DEPENDENCY_FILES))
        );
    }

    #[TestDox('Docker Compose and udocker stored files match')]
    public function testStoredFilesMatch(): void
    {
        [$docker, $udocker] = self::results();

        self::assertSame(
            array_intersect_key($docker['files'], array_flip(self::STORAGE_FILES)),
            array_intersect_key($udocker['files'], array_flip(self::STORAGE_FILES))
        );
        self::assertSame($docker['local_data'], $udocker['local_data']);
    }

    #[TestDox('Docker Compose and udocker resolver configuration match')]
    public function testResolverConfigurationMatches(): void
    {
        [$docker, $udocker] = self::results();

        foreach (self::RESOLVER_FILES as $name) {
            self::assertSame(
                self::resolverSettings($docker['files'][$name] ?? ''),
                self::resolverSettings($udocker['files'][$name] ?? ''),
                $name
            );
        }
    }

    #[TestDox('Docker Compose and udocker process limits match')]
    public function testProcessLimitsMatch(): void
    {
        [$docker, $udocker] = self::results();

        self::assertSame(
            array_intersect_key($docker['files'], array_flip(self::LIMIT_FILES)),
            array_intersect_key($udocker['files'], array_flip(self::LIMIT_FILES))
        );
    }

    #[TestDox('Docker Compose and udocker services are available')]
    public function testServicesAreAvailable(): void
    {
        [$docker, $udocker] = self::results();

        self::assertTrue($docker['container']);
        self::assertTrue($udocker['container']);
        self::assertSame(
            array_intersect_key($docker['files'], array_flip(self::SERVICE_FILES)),
            array_intersect_key($udocker['files'], array_flip(self::SERVICE_FILES))
        );
    }

    #[TestDox('Docker Compose and udocker Caddy routing matches')]
    public function testCaddyRoutingMatchesDocker(): void
    {
        self::ensureDockerImage('traefik/whoami:latest');
        self::ensureDockerImage('caddy:2-alpine');
        self::ensureUdockerImage('traefik/whoami:latest');
        self::ensureUdockerImage('caddy:2-alpine');

        $base = sys_get_temp_dir() . '/dh-caddy-parity-' . bin2hex(random_bytes(6));
        mkdir($base, 0777, true);
        $whoamiPort = self::freePort();
        $caddyPort = self::freePort();
        while ($caddyPort === $whoamiPort) {
            $caddyPort = self::freePort();
        }
        $dockerProject = self::stageCaddy($base . '/docker', $whoamiPort, $caddyPort);
        $udockerProject = self::stageCaddy($base . '/udocker', $whoamiPort, $caddyPort);
        $udockerData = Paths::resolve($base . '/udocker-data');
        $engine = null;
        $url = 'http://127.0.0.1:' . $caddyPort . '/';
        $headers = ['X-Compose-Overlay-Test: caddy'];

        try {
            $dockerResolved = ProjectResolver::resolveProject($dockerProject);
            $dockerCaddyfile = $dockerProject . '/Caddyfile';
            Caddy::prepareCaddyConfig($dockerResolved, $dockerCaddyfile);

            $env = self::composeEnvironment();
            $env['COMPOSE_PROFILES'] = 'file';
            $up = Process::run(
                ['docker', 'compose', '-f', 'compose.yaml', 'up', '-d'],
                $dockerProject,
                $env
            );
            self::assertSame(0, $up->exitCode, $up->stderr);
            $dockerBody = self::waitHttp($url, $headers);
            Process::run(
                ['docker', 'compose', '-f', 'compose.yaml', 'down', '-v', '--remove-orphans'],
                $dockerProject,
                $env
            );

            $resolved = ProjectResolver::resolveProject($udockerProject);
            $caddyfile = $udockerProject . '/Caddyfile';
            Caddy::prepareCaddyConfig($resolved, $caddyfile);
            VolumeManager::prepareVolumeLinks($resolved, $udockerData);
            putenv('COMPOSE_PROFILES=file');
            $engine = new UdockerCompose(
                [$udockerProject . '/compose.yaml'],
                null,
                ['file'],
                null,
                $udockerProject
            );
            self::assertSame(0, $engine->cmdUp(null, true));
            $udockerBody = self::waitHttp($url, $headers);
            $text = (string) file_get_contents($caddyfile);
            self::assertStringContainsString(':' . $caddyPort . ' {', $text);
            self::assertStringContainsString('reverse_proxy 127.0.0.1:' . $whoamiPort, $text);

            foreach ([$dockerBody, $udockerBody] as $body) {
                self::assertStringContainsString('Hostname', $body);
                self::assertStringContainsString('X-Forwarded-For', $body);
                self::assertStringContainsString('X-Compose-Overlay-Test: caddy', $body);
            }
        } finally {
            putenv('COMPOSE_PROFILES');
            $downEnv = self::composeEnvironment();
            $downEnv['COMPOSE_PROFILES'] = 'file';
            Process::run(
                ['docker', 'compose', '-f', 'compose.yaml', 'down', '-v', '--remove-orphans'],
                $dockerProject,
                $downEnv
            );
            if ($engine !== null) {
                $engine->cmdDown();
            }
            self::removeTree($base);
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function results(): array
    {
        if (self::$results !== null) {
            return self::$results;
        }
        if (self::$failure !== null) {
            throw self::$failure;
        }

        self::$base = sys_get_temp_dir() . '/dh-parity-' . bin2hex(random_bytes(6));
        mkdir(self::$base, 0777, true);
        $dockerPort = self::freePort();
        $udockerPort = self::freePort();
        self::$dockerProject = self::stage(self::$base . '/docker', $dockerPort);
        self::$udockerProject = self::stage(self::$base . '/udocker', $udockerPort);
        self::$udockerData = Paths::resolve(self::$base . '/udocker/data');

        try {
            $docker = self::runDocker(self::$dockerProject);
            $udocker = self::runUdocker(self::$udockerProject, self::$udockerData);
        } catch (\Throwable $error) {
            self::$failure = $error;
            throw $error;
        }

        return self::$results = [$docker, $udocker];
    }

    /**
     * @return array<string, mixed>
     */
    private static function runDocker(string $project): array
    {
        $up = Process::run(
            ['docker', 'compose', '-f', 'compose.yaml', 'up', '-d'],
            $project,
            self::composeEnvironment()
        );
        self::assertSame(0, $up->exitCode, $up->stderr);

        self::waitStack($project);
        $snapshot = self::snapshot($project, 'docker');

        self::stopDocker();
        self::waitFile($project . '/out/stop');
        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    private static function runUdocker(string $project, string $data): array
    {
        putenv('COMPOSE_PROFILES=extra');
        try {
            $resolved = ProjectResolver::resolveProject($project);
            VolumeManager::prepareVolumeLinks($resolved, $data);
            self::$udockerEngine = new UdockerCompose(
                [$project . '/compose.yaml'],
                null,
                ['extra'],
                null,
                $project
            );
            self::assertSame(0, self::$udockerEngine->cmdUp(null, true));

            self::waitStack($project);
            $snapshot = self::snapshot($project, 'udocker');

            self::$udockerEngine->cmdDown();
            self::waitFile($project . '/out/stop');
            return $snapshot;
        } finally {
            putenv('COMPOSE_PROFILES');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(string $project, string $kind): array
    {
        $names = [
            ...self::DEPENDENCY_FILES,
            ...self::STORAGE_FILES,
            ...self::SERVICE_FILES,
            ...self::RESOLVER_FILES,
            ...self::LIMIT_FILES,
        ];
        $files = [];
        foreach ($names as $name) {
            $path = $project . '/out/' . $name;
            if (is_file($path)) {
                $files[$name] = (string) file_get_contents($path);
            }
        }

        return [
            'files' => $files,
            'container' => self::containerRunning($kind),
            'local_data' => (string) @file_get_contents($project . '/local-data/value'),
        ];
    }

    private static function containerRunning(string $kind): bool
    {
        if ($kind === 'docker') {
            $result = Process::run([
                'docker', 'inspect', '-f', '{{.State.Running}}', 'all_features_named_container',
            ], null, null, true, 30.0);
            return $result->exitCode === 0 && trim($result->stdout) === 'true';
        }
        return Process::run([
            'udocker', 'inspect', 'all_features_named_container',
        ], null, null, true, 30.0)->exitCode === 0;
    }

    private static function waitStack(string $project): void
    {
        self::waitFile($project . '/out/command');
        self::waitLines($project . '/out/depends_on', 2);
        self::waitFile($project . '/out/completed_after');
        self::waitFile($project . '/out/health_dep');
        self::waitFile($project . '/out/profile_extra');
        self::waitFile($project . '/out/stop_started');
        self::waitFile($project . '/out/restart');
        foreach ([
            ...self::STORAGE_FILES,
            ...self::SERVICE_FILES,
            ...self::RESOLVER_FILES,
            ...self::LIMIT_FILES,
        ] as $name) {
            self::waitFile($project . '/out/' . $name);
        }
    }

    private static function stage(string $base, int $httpPort): string
    {
        $project = $base . '/all-features-' . bin2hex(random_bytes(4));
        self::copyTree(__DIR__ . '/integration/all-features', $project);
        self::substitute($project, ['HTTP_PORT' => (string) $httpPort]);
        $out = $project . '/out';
        if (!is_dir($out)) {
            mkdir($out, 0777, true);
        }
        file_put_contents($out . '/index.html', "service-name-ok\n");
        self::chmodTree($project, 0777);
        return Paths::resolve($project);
    }

    private static function stageCaddy(string $base, int $whoamiPort, int $caddyPort): string
    {
        $project = $base . '/whoami-caddy';
        self::copyTree(__DIR__ . '/integration/whoami-caddy-parity', $project);
        self::substitute($project, [
            'WHOAMI_PORT' => (string) $whoamiPort,
            'CADDY_PORT' => (string) $caddyPort,
        ]);
        self::chmodTree($project, 0777);
        return Paths::resolve($project);
    }

    private static function ensureDockerImage(string $image): void
    {
        if (Process::run(['docker', 'image', 'inspect', $image], null, null, true, 30.0)->exitCode === 0) {
            return;
        }
        $result = Process::run(['docker', 'pull', $image], null, null, true, 300.0);
        self::assertSame(0, $result->exitCode, $result->stderr);
    }

    private static function ensureUdockerImage(string $image): void
    {
        if (Process::run(['udocker', 'inspect', $image], null, null, true, 30.0)->exitCode === 0) {
            return;
        }
        $result = Process::run(['udocker', 'pull', $image], null, null, true, 300.0);
        self::assertSame(0, $result->exitCode, $result->stderr);
    }

    /**
     * @param list<string> $headers
     */
    private static function waitHttp(string $url, array $headers, float $timeout = 120.0): string
    {
        $headerText = implode("\r\n", $headers);
        $deadline = microtime(true) + $timeout;
        $lastError = null;
        while (microtime(true) < $deadline) {
            $context = stream_context_create([
                'http' => [
                    'timeout' => 2,
                    'header' => $headerText,
                    'ignore_errors' => true,
                ],
            ]);
            $body = @file_get_contents($url, false, $context);
            $status = isset($http_response_header[0]) ? (string) $http_response_header[0] : '';
            if (is_string($body) && $body !== '' && str_contains($status, '200')) {
                return $body;
            }
            $lastError = $status !== '' ? $status : 'no response';
            usleep(500_000);
        }
        self::fail("{$url} did not answer through caddy: {$lastError}");
    }

    private static function stopDocker(): void
    {
        if (self::$dockerProject === null) {
            return;
        }
        Process::run(
            ['docker', 'compose', '-f', 'compose.yaml', 'down', '-v', '--remove-orphans'],
            self::$dockerProject,
            self::composeEnvironment()
        );
    }

    /**
     * @return array<string, string>
     */
    private static function composeEnvironment(): array
    {
        $environment = getenv();
        $environment = is_array($environment) ? $environment : [];
        $environment['COMPOSE_PROFILES'] = 'extra';
        return array_map('strval', $environment);
    }

    private static function dockerComposeAvailable(): bool
    {
        try {
            if (Process::run(['docker', 'compose', 'version'], null, null, true, 15.0)->exitCode !== 0) {
                return false;
            }
            return Process::run(['docker', 'info'], null, null, true, 20.0)->exitCode === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function findUdocker(): ?string
    {
        $configured = getenv('UDOCKER_COMPOSE_UDOCKER');
        if (is_string($configured) && $configured !== '' && is_executable($configured)) {
            return $configured;
        }
        $found = Executable::which('udocker');
        if ($found !== null) {
            return $found;
        }
        $root = dirname(__DIR__);
        foreach ([$root . '/venv/bin/udocker', $root . '/.venv/bin/udocker'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private static function ensureBusybox(): void
    {
        if (Process::run(['udocker', 'inspect', 'busybox:latest'], null, null, true, 30.0)->exitCode === 0) {
            return;
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if (Process::run(['udocker', 'pull', 'busybox:latest'], null, null, true, 180.0)->exitCode === 0) {
                return;
            }
            sleep(2);
        }
        throw new \RuntimeException('could not pull busybox:latest');
    }

    private static function waitFile(string $path, float $timeout = 120.0): string
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (is_file($path) && filesize($path) > 0) {
                return (string) file_get_contents($path);
            }
            usleep(250_000);
        }
        self::fail("{$path} was not written");
    }

    private static function waitLines(string $path, int $count, float $timeout = 120.0): void
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                $lines = preg_split('/\R/', rtrim((string) file_get_contents($path), "\r\n")) ?: [];
                if (count($lines) >= $count) {
                    return;
                }
            }
            usleep(250_000);
        }
        self::fail("{$path} did not reach {$count} lines");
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
     * @return list<string>
     */
    /**
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private static function resolverSettings(string $text): array
    {
        $nameservers = [];
        $search = [];
        $options = [];
        $extServers = [];

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#')) {
                if (preg_match('/ExtServers:\s*\[([^\]]*)\]/', $line, $match) === 1) {
                    $extServers = preg_split('/\s+/', trim($match[1])) ?: [];
                }
                continue;
            }

            $parts = preg_split('/\s+/', $line) ?: [];
            if (($parts[0] ?? '') === 'nameserver' && count($parts) > 1) {
                // Docker's embedded DNS proxy, not a real upstream.
                if ($parts[1] !== '127.0.0.11') {
                    $nameservers[] = $parts[1];
                }
            } elseif (($parts[0] ?? '') === 'search' && count($parts) > 1) {
                $search = array_slice($parts, 1);
            } elseif (($parts[0] ?? '') === 'options' && count($parts) > 1) {
                $options = array_slice($parts, 1);
            }
        }

        if ($extServers !== []) {
            $nameservers = $extServers;
        }

        return [$nameservers, $search, $options];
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
            $text = (string) file_get_contents($file->getPathname());
            foreach ($values as $key => $value) {
                $text = str_replace('${' . $key . '}', $value, $text);
            }
            file_put_contents($file->getPathname(), $text);
        }
    }

    private static function copyTree(string $source, string $target): void
    {
        if (!is_dir($target)) {
            mkdir($target, 0777, true);
        }
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $source . '/' . $entry;
            $to = $target . '/' . $entry;
            if (is_dir($from)) {
                self::copyTree($from, $to);
            } else {
                copy($from, $to);
            }
        }
    }

    private static function chmodTree(string $path, int $mode): void
    {
        if (is_link($path)) {
            return;
        }
        if (is_dir($path)) {
            @chmod($path, $mode);
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::chmodTree($path . '/' . $entry, $mode);
                }
            }
            return;
        }
        @chmod($path, $mode);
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
        @chmod($path, 0777);
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
