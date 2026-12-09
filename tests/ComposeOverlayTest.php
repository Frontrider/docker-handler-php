<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Backend\ComposeBackend;
use DockerHandler\Backend\DownOptions;
use DockerHandler\Backend\UpOptions;
use DockerHandler\ComposeOverlay;
use DockerHandler\Engine\UdockerCompose;

final class ComposeOverlayTest extends TestCase
{
    /**
     * @return array{0: ComposeOverlay, 1: object{items: list<list<string>>}}
     */
    private function facade(): array
    {
        $directory = $this->tempDir();
        $this->write($directory . '/compose.yaml', <<<'YAML'
services:
  web:
    image: busybox
    ports:
      - "8080:80"
volumes:
  data:
YAML);
        $calls = new \stdClass();
        $calls->items = [];
        $overlay = new ComposeOverlay(
            projectDirectory: $directory,
            projectName: 'demo',
            dataDir: $directory . '/data',
            composeBackend: new ComposeBackend(['docker', 'compose'], 'docker'),
            executor: static function (array $argv, string $cwd) use ($calls): int {
                $calls->items[] = $argv;
                return 0;
            },
        );
        return [$overlay, $calls];
    }

    /**
     * @param list<string> $argv
     * @return list<string>
     */
    private function action(array $argv): array
    {
        $position = array_search('-f', $argv, true);
        if ($position === false) {
            return $argv;
        }
        $position += 4;
        if (($argv[$position] ?? null) === '--project-name') {
            $position += 2;
        }
        return array_slice($argv, $position);
    }

    public function testFacadeUsesComposeBackendForLifecycleFunctions(): void
    {
        [$overlay, $calls] = $this->facade();

        self::assertSame('docker', $overlay->backendKind());
        self::assertTrue($overlay->up(new UpOptions(services: ['web'])));
        self::assertTrue($overlay->down(new DownOptions(volumes: true)));

        self::assertSame(['up', '-d', 'web'], $this->action($calls->items[0]));
        self::assertSame(['down', '--volumes'], $this->action($calls->items[1]));
    }

    public function testFacadeExposesTypedOperationsInsteadOfCommandNames(): void
    {
        [$overlay, $calls] = $this->facade();

        self::assertTrue($overlay->start(['web'], true));
        self::assertTrue($overlay->stop(['web']));
        self::assertTrue($overlay->restart(['web']));
        self::assertTrue($overlay->create(['web']));
        self::assertTrue($overlay->pause(['web']));
        self::assertTrue($overlay->unpause(['web']));
        self::assertTrue($overlay->kill(['web'], 'SIGTERM'));
        self::assertTrue($overlay->pull(['web'], true));
        self::assertTrue($overlay->execute('web', ['sh', '-c', 'true']));
        self::assertTrue($overlay->runOnce('web', ['echo', 'ok'], true));
        self::assertTrue($overlay->copy('/tmp/a', 'web:/tmp/a'));
        self::assertTrue($overlay->remove(['web'], true, true));

        $actions = array_map(fn (array $argv): array => $this->action($argv), $calls->items);
        self::assertContains(['start', '--no-deps', 'web'], $actions);
        self::assertContains(['stop', 'web'], $actions);
        self::assertContains(['restart', 'web'], $actions);
        self::assertContains(['create', 'web'], $actions);
        self::assertContains(['pause', 'web'], $actions);
        self::assertContains(['unpause', 'web'], $actions);
        self::assertContains(['kill', '--signal', 'SIGTERM', 'web'], $actions);
        self::assertContains(['pull', '--ignore-pull-failures', 'web'], $actions);
        self::assertContains(['exec', 'web', 'sh', '-c', 'true'], $actions);
        self::assertContains(['run', '--rm', 'web', 'echo', 'ok'], $actions);
        self::assertContains(['cp', '/tmp/a', 'web:/tmp/a'], $actions);
        self::assertContains(['rm', '--stop', '--force', '--volumes', 'web'], $actions);
    }

    public function testFacadeReturnsStructuredStatusLogsConfigImagesAndPorts(): void
    {
        [$overlay] = $this->facade();

        self::assertSame(['web'], array_keys($overlay->getServices()));
        self::assertSame('web', $overlay->getStatus('web')->name);
        self::assertSame('', $overlay->getLogs('web'));
        self::assertSame('busybox', $overlay->getConfig()['services']['web']['image']);
        self::assertSame(['busybox'], $overlay->getImages());
        self::assertSame(['8080:80'], $overlay->getPorts('web'));
    }

    public function testFacadeAppliesCustomEnvironmentToComposeInterpolation(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/compose.yaml', <<<'YAML'
services:
  web:
    image: busybox
    environment:
      GREETING: ${GREETING}
YAML);
        $this->write($directory . '/.env', "GREETING=from-dotenv\n");
        $overlay = new ComposeOverlay(
            projectDirectory: $directory,
            dataDir: $directory . '/data',
            composeBackend: new ComposeBackend(['docker', 'compose'], 'docker'),
            executor: static fn (): int => 0,
            environment: ['GREETING' => 'from-custom'],
        );

        $config = $overlay->getConfig();

        self::assertSame('from-custom', $config['services']['web']['environment']['GREETING']);
    }

    public function testFacadeReturnsBulkContainerStatsAndMachineUsage(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/compose.yaml', <<<'YAML'
services:
  web:
    image: busybox
  db:
    image: redis
YAML);
        $overlay = new ComposeOverlay(
            projectDirectory: $directory,
            dataDir: $directory . '/data',
            composeBackend: new ComposeBackend([], 'udocker-compose'),
        );

        $containers = $overlay->getContainers();
        $stats = $overlay->getStats();

        self::assertSame(['web', 'db'], array_map(
            static fn ($info): string => $info->service,
            $containers->containers
        ));
        self::assertSame(['web', 'db'], array_keys($stats));
        self::assertSame('web', $stats['web']->container);
        self::assertNull($stats['web']->cpu);
        self::assertInstanceOf(\DockerHandler\Stats\MachineUsage::class, $overlay->getMachineUsage());
    }

    public function testFacadeFollowsUdockerLogLines(): void
    {
        $directory = $this->tempDir();
        $compose = $this->write($directory . '/compose.yaml', "services:\n  web:\n    image: busybox\n");
        $engine = new UdockerCompose([$compose], null, null, null, $directory);
        $overlay = new ComposeOverlay(
            projectDirectory: $directory,
            dataDir: $directory . '/data',
            composeBackend: new ComposeBackend([], 'udocker-compose'),
            engine: $engine,
        );

        $log = $engine->state->getLogPath('web');
        $this->write($log, "old\nnew\n");
        $lines = [];
        $ok = $overlay->followLogs(
            static function (string $line, ?string $service) use (&$lines): void {
                $lines[] = [$service, $line];
            },
            ['web'],
            2,
            static function () use (&$lines): bool {
                return count($lines) >= 2;
            }
        );

        self::assertTrue($ok);
        self::assertSame([['web', 'old'], ['web', 'new']], $lines);
    }

    public function testFacadeCanGenerateCaddyConfigInternally(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/compose.yaml', <<<'YAML'
services:
  app:
    image: app
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: 127.0.0.1:9000
YAML);
        $target = $directory . '/blog.caddy';
        $overlay = new ComposeOverlay(
            projectDirectory: $directory,
            dataDir: $directory . '/data',
            caddyFile: $target,
            composeBackend: new ComposeBackend(['docker', 'compose'], 'docker'),
            executor: static fn (): int => 0,
        );

        $plan = $overlay->caddyConfig();

        self::assertSame(['blog.example.com'], $plan->sites);
        self::assertStringContainsString('reverse_proxy 127.0.0.1:9000', $this->read($target));
    }
}
