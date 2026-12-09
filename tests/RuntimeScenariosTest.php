<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Caddy\Caddy;
use DockerHandler\ComposeOverlay;
use DockerHandler\Engine\StateManager;
use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Exception\DependencyConditionError;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Paths;
use DockerHandler\Util\Process;
use DockerHandler\Volumes\VolumePlan;
use DockerHandler\Volumes\VolumeManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

#[Group('integration')]
final class RuntimeScenariosTest extends TestCase
{
    /** @var array<string, bool> */
    private static array $availability = [];

    protected function setUp(): void
    {
        parent::setUp();
        $enabled = strtolower(trim((string) getenv('DOCKER_HANDLER_UDOCKER_INTEGRATION')));
        if (in_array($enabled, ['0', 'false', 'no', 'off'], true)) {
            $this->markTestSkipped('udocker integration test disabled by environment');
        }
        $udocker = self::findUdocker();
        if ($udocker === null) {
            $this->markTestSkipped('udocker is not installed; run ./python.sh');
        }
        putenv('UDOCKER_COMPOSE_UDOCKER=' . $udocker);
        putenv('PATH=' . dirname($udocker) . PATH_SEPARATOR . (getenv('PATH') ?: ''));
        self::ensureImage('busybox:latest');
    }

    #[TestDox('udocker runtime: profiles include and exclude services')]
    public function testProfiles(): void
    {
        $this->withFixture('features-profiles', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            $this->waitContent($project . '/out/always', "always\n");
            self::assertFileDoesNotExist($project . '/out/extra');

            $engine->cmdDown();
            $engine = new UdockerCompose([$project . '/compose.yaml'], null, ['extra'], null, $project);
            self::assertSame(0, $engine->cmdUp(null, true));
            $this->waitContent($project . '/out/extra', "extra\n");
            $engine->cmdDown();
        });
    }

    #[TestDox('udocker runtime: healthy dependency starts dependent')]
    public function testHealthyDependency(): void
    {
        $this->withFixture('features-health', function (int $up, string $project): void {
            self::assertSame(0, $up);
            $this->waitContent($project . '/out/health_dep', "health\n");
        });
    }

    #[TestDox('udocker runtime: unhealthy dependency blocks dependent')]
    public function testUnhealthyDependency(): void
    {
        $this->withFixture('features-health-fail', function (int $up, string $project): void {
            self::assertNotSame(0, $up);
            self::assertFileDoesNotExist($project . '/out/health_dep');
        });
    }

    #[TestDox('udocker runtime: completed dependency starts dependent')]
    public function testCompletedDependency(): void
    {
        $this->withFixture('features-completed', function (int $up, string $project): void {
            self::assertSame(0, $up);
            $this->waitContent($project . '/out/after', "init\n");
        });
    }

    #[TestDox('udocker runtime: failed completed dependency blocks dependent')]
    public function testFailedCompletedDependency(): void
    {
        $this->withFixture('features-completed-fail', function (int $up, string $project): void {
            self::assertNotSame(0, $up);
            self::assertFileDoesNotExist($project . '/out/after_failed');
        });
    }

    #[TestDox('udocker runtime: restart policy is applied by the supervisor')]
    public function testRestartPolicy(): void
    {
        $this->withFixture('features-restart', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            $this->waitLines($project . '/out/restart', 1);
            $deadline = microtime(true) + 30;
            while (microtime(true) < $deadline && $engine->state->getPid('restart') !== null) {
                usleep(100_000);
            }
            $engine->supervisor->tick();
            $this->waitLines($project . '/out/restart', 2);
            $lines = preg_split('/\R/', trim($this->read($project . '/out/restart'))) ?: [];
            self::assertSame(['restart', 'restart'], array_slice($lines, 0, 2));
        });
    }

    #[TestDox('udocker runtime: stop_signal is delivered on down')]
    public function testStopSignal(): void
    {
        $this->withFixture('features-stop', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            $this->waitContent($project . '/out/started', "started\n");
            $engine->cmdDown();
            $this->waitContent($project . '/out/stop', "stop\n");
        });
    }

    #[TestDox('udocker runtime: volume copy-up and non-overwrite')]
    public function testVolumeCopyUp(): void
    {
        $this->withFixture('features-copyup', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            $this->waitContent($project . '/out/copyup', "copied\n");
            $key = ProjectResolver::normalizeProjectName(basename($project));
            $volume = $data . '/volumes/' . $key . '/copy_data';
            self::assertFileExists($volume . '/passwd');
            $this->write($volume . '/passwd', "changed\n");

            $engine->cmdDown();
            self::assertSame(0, $engine->cmdUp(null, true));
            self::assertSame("changed\n", $this->read($volume . '/passwd'));
        });
    }

    #[TestDox('udocker runtime: anonymous volume is managed and removed')]
    public function testAnonymousVolume(): void
    {
        $this->withFixture('features-anonymous', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            $this->waitContent($project . '/out/anonymous', "anonymous\n");
            $root = $project . '/.udocker-compose/anonymous';
            self::assertDirectoryExists($root);
            $engine->cmdDown();
            self::assertDirectoryDoesNotExist($root);
        });
    }

    #[TestDox('udocker runtime: service tmpfs is cleared after down')]
    public function testServiceTmpfs(): void
    {
        $this->withFixture('features-tmpfs-service', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            $this->waitContent($project . '/out/tmpfs_service', "tmpfs\nrun\n");
            $key = ProjectResolver::normalizeProjectName(basename($project));
            $state = new StateManager($project, $key);
            $path = $state->getTmpfsPath('tmpfs', '/cache');
            self::assertDirectoryExists($path);
            $engine->cmdDown();
            self::assertDirectoryDoesNotExist($path);
        });
    }

    #[TestDox('udocker runtime: tmpfs volume data is cleaned after down')]
    public function testTmpfsVolumeCleanup(): void
    {
        $this->withFixture('features-tmpfs', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            $key = ProjectResolver::normalizeProjectName(basename($project));
            $path = $plan->mappings[$key . '_cache'];
            $this->waitContent($path . '/data', "tmp\n");
            $engine->cmdDown();
            VolumeManager::cleanupTmpfsVolumes(
                ProjectResolver::resolveProject($project),
                $data
            );
            self::assertDirectoryDoesNotExist($path);
            self::assertFalse(is_link($data . '/volumes/' . $key . '/cache'));
        });
    }

    #[TestDox('udocker runtime: cross-file extends is executed')]
    public function testExtendsRuntime(): void
    {
        $this->withFixture('extends', function (int $up, string $project): void {
            self::assertSame(0, $up);
            $this->waitContent($project . '/out/extends_file', "from-base-env\n");
            $this->waitContent($project . '/out/extends_recursive', "recursive\n");
            self::assertSame("from-base-env\n", $this->read($project . '/common/data/probe'));
        });
    }

    #[TestDox('udocker runtime: multi-file merge is executed')]
    public function testMultiFileRuntime(): void
    {
        $this->withFixture('multi-file', function (int $up, string $project): void {
            self::assertSame(0, $up);
            $text = $this->waitFile($project . '/out/multi_file');
            self::assertStringContainsString('BASE=base', $text);
            self::assertStringContainsString('SHARED=override', $text);
            self::assertStringContainsString('EXTRA=extra', $text);
        }, [], null, ['compose.yaml', 'override.yaml']);
    }

    #[TestDox('udocker runtime: whoami answers over HTTP')]
    public function testWhoamiHttp(): void
    {
        $port = self::freePort();
        $this->withFixture('whoami', function (int $up) use ($port): void {
            self::assertSame(0, $up);
            $body = $this->waitHttp('http://127.0.0.1:' . $port . '/');
            self::assertStringContainsString('Hostname', $body);
        }, ['WHOAMI_PORT' => (string) $port]);
    }

    #[TestDox('udocker runtime: all supported features end to end')]
    public function testAllSupportedFeaturesEndToEnd(): void
    {
        $port = self::freePort();
        $this->withFixture('all-features', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine) use ($port): void {
            self::assertSame(0, $up);

            $this->waitContent($project . '/out/command', "command\n");
            $this->waitContent($project . '/out/entrypoint', "entrypoint\n");
            $this->waitContent($project . '/out/environment', 'hello');
            $this->waitContent($project . '/out/environment_list', 'list');
            $this->waitContent($project . '/out/env_file', 'from-file');
            $this->waitContent($project . '/out/dotenv', 'from-dotenv');
            $this->waitContent($project . '/out/working_dir', "/tmp\n");
            $this->waitContent($project . '/out/user', "1000\n");
            $this->waitContent($project . '/out/hostname', 'feature-host');
            self::assertStringContainsString('feature-extra', $this->waitFile($project . '/out/extra_hosts'));
            self::assertStringContainsString('feature-db', $this->waitFile($project . '/out/external_links'));

            $resolver = $this->waitFile($project . '/out/dns');
            self::assertStringContainsString('nameserver 1.1.1.1', $resolver);
            self::assertStringContainsString('nameserver 8.8.8.8', $resolver);
            self::assertStringContainsString('search example.test', $resolver);
            self::assertStringContainsString('options ndots:2', $resolver);
            $this->waitContent($project . '/out/ulimits', "256\n");

            $logDir = $project . '/.udocker-compose/logs';
            $rotated = $this->waitFile($logDir . '/logging.log.1');
            self::assertStringContainsString('0123456789abcdef', $rotated);
            self::assertLessThanOrEqual(2048, filesize($logDir . '/logging.log') ?: 0);
            self::assertLessThanOrEqual(2048, filesize($logDir . '/logging.log.1') ?: 0);
            self::assertFileDoesNotExist($logDir . '/logging.log.2');

            $this->waitLines($project . '/out/depends_on', 2);
            self::assertSame(
                ['first', 'second'],
                array_slice(preg_split('/\R/', trim($this->read($project . '/out/depends_on'))) ?: [], 0, 2)
            );
            $this->waitContent($project . '/out/completed_after', "init\n");
            $this->waitContent($project . '/out/health_dep', "health\n");

            $this->waitContent($project . '/out/bind', "bind\n");
            $this->waitContent($project . '/out/anonymous', "anonymous\n");
            $this->waitContent($project . '/out/local_tmpfs', "tmp\n");
            $this->waitContent($project . '/out/local_bind', "bind\n");
            self::assertSame("bind\n", $this->read($project . '/local-data/value'));
            $key = ProjectResolver::normalizeProjectName(basename($project));
            $this->waitContent($data . '/volumes/' . $key . '/feature_data/named', "named\n");

            $this->waitContent($project . '/out/secret', "hunter2\n");
            $this->waitContent($project . '/out/config', "listen = true\n");
            $this->waitContent($project . '/out/include', "include\n");
            self::assertSame(
                0,
                Process::run(['udocker', 'inspect', 'all_features_named_container'], null, null, true, 30.0)->exitCode
            );

            $body = $this->waitHttp('http://127.0.0.1:' . $port . '/index.html');
            self::assertStringContainsString('service-name-ok', $body);
            $hosts = $project . '/.udocker-compose/network/hosts';
            $client = Process::run([
                'udocker', 'run',
                '-v', $hosts . ':/etc/hosts',
                'busybox:latest',
                'wget', '-q', '-O', '-',
                'http://network_server:' . $port . '/index.html',
            ], null, null, true, 60.0);
            self::assertSame(0, $client->exitCode, $client->stderr);
            self::assertStringContainsString('service-name-ok', $client->stdout);

            $this->waitContent($project . '/out/tmpfs_service', "tmpfs\n");
            self::assertSame('app', $this->read($project . '/out/extends'));
            $this->waitContent($project . '/out/profile_extra', "extra\n");
            $this->waitContent($project . '/out/restart', "restart\n", 60.0);
            $this->waitContent($project . '/out/stop_started', "started\n");

            $engine->cmdDown();
            $this->waitContent($project . '/out/stop', "stop\n");
        }, ['HTTP_PORT' => (string) $port], ['extra']);
    }

    #[TestDox('udocker runtime: whoami through a generated Caddyfile')]
    public function testWhoamiThroughCaddy(): void
    {
        $whoamiPort = self::freePort();
        $caddyPort = self::freePort();
        while ($caddyPort === $whoamiPort) {
            $caddyPort = self::freePort();
        }

        $this->withFixture(
            'whoami-caddy-parity',
            function (int $up, string $project) use ($whoamiPort, $caddyPort): void {
                self::assertSame(0, $up);
                $body = $this->waitHttp('http://127.0.0.1:' . $caddyPort . '/');
                self::assertStringContainsString('Hostname', $body);
                self::assertStringContainsString('X-Forwarded-For', $body);
                $text = $this->read($project . '/Caddyfile');
                self::assertStringContainsString(':' . $caddyPort . ' {', $text);
                self::assertStringContainsString('reverse_proxy 127.0.0.1:' . $whoamiPort, $text);
            },
            [
                'WHOAMI_PORT' => (string) $whoamiPort,
                'CADDY_PORT' => (string) $caddyPort,
            ],
            ['file'],
            ['compose.yaml'],
            static function (string $project, $resolved): void {
                Caddy::prepareCaddyConfig($resolved, $project . '/Caddyfile');
            }
        );
    }

    #[TestDox('udocker runtime: ComposeOverlay facade hides the backend')]
    public function testComposeOverlayFacade(): void
    {
        $this->withFixture('lifecycle', function (int $up, string $project, string $data): void {
            self::assertSame(0, $up);
            $overlay = new ComposeOverlay(
                projectDirectory: $project,
                backend: 'udocker',
                dataDir: $data
            );
            self::assertSame('udocker-compose', $overlay->backendKind());

            self::assertTrue($overlay->up());
            $this->waitContent($project . '/out/ready', "ready\n");
            self::assertTrue($overlay->getStatus('app')->isRunning());
            self::assertStringContainsString('app', $overlay->getLogs('app', 5));

            self::assertTrue($overlay->execute('app', ['sh', '-c', 'echo facade > /out/facade']));
            $this->waitContent($project . '/out/facade', "facade\n");

            self::assertTrue($overlay->restart(['app']));
            $this->waitContent($project . '/out/ready', "ready\n");
            self::assertTrue($overlay->stop(['app']));
            self::assertTrue($overlay->start(['app'], true));
            $this->waitContent($project . '/out/ready', "ready\n");
            self::assertTrue($overlay->down());

            $container = ProjectResolver::normalizeProjectName(basename($project)) . '_app';
            self::assertNotSame(
                0,
                Process::run(['udocker', 'inspect', $container], null, null, true, 30.0)->exitCode
            );
        }, [], null, ['compose.yaml'], null, false);
    }

    #[TestDox('udocker runtime: container lifecycle commands')]
    public function testContainerLifecycleCommands(): void
    {
        $this->withFixture('lifecycle', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);

            self::assertSame(0, $engine->cmdCreate(['app']));
            self::assertSame(0, $engine->cmdStart(['app'], true));
            $this->waitContent($project . '/out/ready', "ready\n");

            $firstPid = $engine->state->getPid('app');
            self::assertNotNull($firstPid);
            $ps = $this->captureText(fn () => $engine->cmdPs(['app']));
            self::assertStringContainsString('app', $ps);
            self::assertStringContainsString('running', $ps);
            $top = $this->captureText(fn () => $engine->cmdTop(['app']));
            self::assertStringContainsString('app', $top);

            self::assertSame(0, $engine->cmdPause(['app']));
            self::assertSame('paused', $engine->state->getServiceState('app')['status']);
            self::assertSame(0, $engine->cmdUnpause(['app']));
            self::assertSame('running', $engine->state->getServiceState('app')['status']);

            self::assertSame(0, $engine->cmdRestart(['app']));
            $this->waitContent($project . '/out/ready', "ready\n");
            self::assertNotNull($engine->state->getPid('app'));

            self::assertSame(0, $engine->cmdStop(['app']));
            $this->waitPidGone($engine, 'app');

            self::assertSame(0, $engine->cmdStart(['app'], true));
            $this->waitContent($project . '/out/ready', "ready\n");
            self::assertNotNull($engine->state->getPid('app'));

            self::assertSame(0, $engine->cmdKill(['app'], 'SIGKILL'));
            $this->waitPidGone($engine, 'app');

            $container = (string) $engine->config->services['app']['container_name'];
            self::assertSame(0, $engine->cmdRm(['app'], true, true));
            self::assertNotSame(
                0,
                Process::run(['udocker', 'inspect', $container], null, null, true, 30.0)->exitCode
            );
        }, [], null, ['compose.yaml'], null, false);
    }

    #[TestDox('udocker runtime: exec, run and copy commands')]
    public function testExecRunAndCopyCommands(): void
    {
        $this->withFixture('lifecycle', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            self::assertSame(0, $engine->cmdCreate(['app']));
            self::assertSame(0, $engine->cmdStart(['app'], true));
            $this->waitContent($project . '/out/ready', "ready\n");

            self::assertSame(0, $engine->cmdExec('app', ['sh', '-c', 'echo exec-ok > /out/exec']));
            $this->waitContent($project . '/out/exec', "exec-ok\n");

            self::assertSame(0, $engine->cmdRun('app', ['sh', '-c', 'echo run-ok > /out/run'], true));
            $this->waitContent($project . '/out/run', "run-ok\n");

            $hostFile = $this->write($project . '/host.txt', "copy-ok\n");
            self::assertSame(0, $engine->cmdCp($hostFile, 'app:/tmp/copied.txt'));
            self::assertSame(0, $engine->cmdCp('app:/tmp/copied.txt', $project . '/copied-back.txt'));
            self::assertSame("copy-ok\n", $this->read($project . '/copied-back.txt'));

            self::assertSame(0, $engine->cmdRm(['app'], true, true));
        }, [], null, ['compose.yaml'], null, false);
    }

    #[TestDox('udocker runtime: pull reports a cached image')]
    public function testPullCommand(): void
    {
        $this->withFixture('lifecycle', function (int $up, string $project, string $data, VolumePlan $plan, UdockerCompose $engine): void {
            self::assertSame(0, $up);
            self::assertSame(0, $engine->cmdPull(['app']));
        }, [], null, ['compose.yaml'], null, false);
    }

    private function captureText(callable $callback): string
    {
        ob_start();
        try {
            $callback();
            return (string) ob_get_clean();
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        }
    }

    private function waitPidGone(UdockerCompose $engine, string $service, float $timeout = 20.0): void
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if ($engine->state->getPid($service) === null) {
                return;
            }
            usleep(100_000);
        }
        self::fail("service '{$service}' did not stop");
    }

    /**
     * @param callable(int, string, string, VolumePlan, UdockerCompose): void $callback
     * @param array<string, string> $values
     * @param list<string>|null $profiles
     * @param list<string> $files
     * @param null|callable(string, \DockerHandler\Project\Project): void $prepare
     */
    private function withFixture(
        string $fixture,
        callable $callback,
        array $values = [],
        ?array $profiles = null,
        array $files = ['compose.yaml'],
        ?callable $prepare = null,
        bool $autoUp = true
    ): void {
        $project = sys_get_temp_dir() . '/dh-runtime-' . bin2hex(random_bytes(4));
        self::copyTree(__DIR__ . '/integration/' . $fixture, $project);
        self::substitute($project, $values);
        if (!is_dir($project . '/out')) {
            mkdir($project . '/out', 0777, true);
        }
        if (!is_file($project . '/out/index.html')) {
            file_put_contents($project . '/out/index.html', "service-name-ok\n");
        }
        self::chmodTree($project, 0777);

        $resolved = ProjectResolver::resolveProject($project);
        if ($prepare !== null) {
            $prepare($project, $resolved);
        }
        $data = Paths::resolve($project . '/data');
        $plan = VolumeManager::prepareVolumeLinks($resolved, $data);
        $engine = new UdockerCompose(
            array_map(static fn (string $file): string => $project . '/' . $file, $files),
            null,
            $profiles,
            null,
            $project
        );

        try {
            $up = 0;
            if ($autoUp) {
                try {
                    $up = $engine->cmdUp(null, true);
                } catch (DependencyConditionError) {
                    $up = 1;
                }
            }
            $callback($up, $project, $data, $plan, $engine);
        } finally {
            $engine->cmdDown();
            self::removeTree($project);
        }
    }

    private function waitContent(string $path, string $expected, float $timeout = 120.0): void
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (is_file($path) && rtrim($this->read($path), "\r\n") === rtrim($expected, "\r\n")) {
                return;
            }
            usleep(250_000);
        }
        self::fail("timed out waiting for expected content in {$path}");
    }

    private function waitFile(string $path, float $timeout = 120.0): string
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (is_file($path) && filesize($path) > 0) {
                return $this->read($path);
            }
            usleep(250_000);
        }
        self::fail("timed out waiting for {$path}");
    }

    private function waitLines(string $path, int $count, float $timeout = 120.0): void
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                $lines = preg_split('/\R/', rtrim($this->read($path), "\r\n")) ?: [];
                if (count($lines) >= $count) {
                    return;
                }
            }
            usleep(250_000);
        }
        self::fail("timed out waiting for {$count} lines in {$path}");
    }

    private function waitHttp(string $url, float $timeout = 90.0): string
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            $body = @file_get_contents($url);
            if (is_string($body) && $body !== '') {
                return $body;
            }
            usleep(500_000);
        }
        self::fail("timed out waiting for {$url}");
    }

    private static function findUdocker(): ?string
    {
        if (array_key_exists('udocker', self::$availability)) {
            return self::$availability['udocker'] ? (string) self::$availability['path'] : null;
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
                if (Process::run([$candidate, 'version'], null, null, true, 15.0)->exitCode === 0) {
                    self::$availability['udocker'] = true;
                    self::$availability['path'] = $candidate;
                    return $candidate;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        self::$availability['udocker'] = false;
        return null;
    }

    private static function ensureImage(string $image): void
    {
        if (Process::run(['udocker', 'inspect', $image], null, null, true, 30.0)->exitCode === 0) {
            return;
        }
        for ($i = 0; $i < 3; $i++) {
            if (Process::run(['udocker', 'pull', $image], null, null, true, 180.0)->exitCode === 0) {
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
        if ($values === []) {
            return;
        }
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
