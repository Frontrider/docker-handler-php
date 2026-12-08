<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Project\Project;

final class EngineCommandsTest extends TestCase
{
    private function engine(string $compose, string $name = 'demo'): UdockerCompose
    {
        $directory = $this->tempDir();
        $project = $this->project($directory, $compose, $name);
        return new UdockerCompose(
            [$project->composeFile],
            $name,
            null,
            null,
            $project->directory
        );
    }

    private function capture(callable $callback): string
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

    public function testConfigPrintsProjectServicesAndVolumes(): void
    {
        $engine = $this->engine(<<<'YAML'
services:
  web:
    image: busybox
    ports:
      - "8080:80"
    environment:
      A: one
    depends_on:
      - db
  db:
    image: redis
    volumes:
      - data:/data
volumes:
  data:
YAML);

        $output = $this->capture(fn () => $engine->cmdConfig());

        self::assertStringContainsString('Project: demo', $output);
        self::assertStringContainsString('Startup order: db -> web', $output);
        self::assertStringContainsString('web:', $output);
        self::assertStringContainsString('image: busybox', $output);
        self::assertStringContainsString('ports: 8080:80', $output);
        self::assertStringContainsString('env: 1 vars', $output);
        self::assertStringContainsString('depends_on: db (service_started)', $output);
        self::assertStringContainsString('Named volumes:', $output);
        self::assertStringContainsString('data ->', $output);
    }

    public function testConfigCanPrintOnlyServicesOrVolumes(): void
    {
        $engine = $this->engine(<<<'YAML'
services:
  web:
    image: busybox
  db:
    image: redis
volumes:
  data:
YAML);

        self::assertSame("db\nweb\n", $this->capture(fn () => $engine->cmdConfig(true)));
        self::assertSame("data\n", $this->capture(fn () => $engine->cmdConfig(false, true)));
    }

    public function testImagesListsUniqueRepositoriesAndTags(): void
    {
        $engine = $this->engine(<<<'YAML'
services:
  first:
    image: busybox:latest
  second:
    image: busybox:latest
  third:
    image: redis:7.0
  fourth:
    image: alpine
YAML);

        $output = $this->capture(fn () => $engine->cmdImages());

        self::assertSame(1, substr_count($output, 'busybox'));
        self::assertStringContainsString('redis', $output);
        self::assertStringContainsString('7.0', $output);
        self::assertStringContainsString('alpine', $output);
        self::assertStringContainsString('latest', $output);
    }

    public function testPortPrintsMappingsAndFiltersByContainerPort(): void
    {
        $engine = $this->engine(<<<'YAML'
services:
  web:
    image: busybox
    ports:
      - "8080:80"
      - "8443:443/tcp"
YAML);

        $all = $this->capture(fn () => $engine->cmdPort('web'));
        self::assertStringContainsString('8080->80/tcp', $all);
        self::assertStringContainsString('8443->443/tcp', $all);

        $filtered = $this->capture(fn () => $engine->cmdPort('web', '80'));
        self::assertStringContainsString('8080->80/tcp', $filtered);
        self::assertStringNotContainsString('8443', $filtered);

        self::assertSame(1, $engine->cmdPort('missing'));
    }

    public function testPsPrintsServiceTableAndCurrentState(): void
    {
        $engine = $this->engine(<<<'YAML'
services:
  web:
    image: busybox
YAML);

        $output = $this->capture(fn () => $engine->cmdPs());

        self::assertStringContainsString('SERVICE', $output);
        self::assertStringContainsString('CONTAINER', $output);
        self::assertStringContainsString('STATUS', $output);
        self::assertStringContainsString('web', $output);
        self::assertStringContainsString('not created', $output);

        try {
            $engine->cmdPs(['missing']);
            self::fail('expected unknown service error');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString("Unknown service: 'missing'", $error->getMessage());
        }
    }

    public function testExecAndRunRejectUnknownServices(): void
    {
        $engine = $this->engine("services:\n  web:\n    image: busybox\n");

        self::assertSame(1, $engine->cmdExec('missing', ['true']));
        self::assertSame(1, $engine->cmdRun('missing', ['true']));
    }

    public function testCopyRejectsInvalidContainerPaths(): void
    {
        $engine = $this->engine("services:\n  web:\n    image: busybox\n");

        self::assertSame(1, $engine->cmdCp('/tmp/source', '/tmp/target'));
        self::assertSame(1, $engine->cmdCp('web:/tmp/source', 'web:/tmp/target'));
        self::assertSame(1, $engine->cmdCp('missing:/tmp/source', '/tmp/target'));
    }

    public function testKillPauseAndUnpauseTolerateStoppedServices(): void
    {
        $engine = $this->engine("services:\n  web:\n    image: busybox\n");

        self::assertSame(0, $engine->cmdKill(['web']));
        self::assertSame(0, $engine->cmdPause(['web']));
        self::assertSame(0, $engine->cmdUnpause(['web']));
    }

    public function testRemoveSkipsRunningServiceWithoutForceOrStop(): void
    {
        $engine = $this->engine("services:\n  web:\n    image: busybox\n");
        $engine->state->init();
        $engine->state->savePid('web', getmypid());

        try {
            self::assertSame(0, $engine->cmdRm(['web']));
            self::assertSame(getmypid(), $engine->state->getPid('web'));
        } finally {
            $engine->state->clearPid('web');
        }
    }

    public function testUnknownServiceCannotBePulled(): void
    {
        $engine = $this->engine("services:\n  web:\n    image: busybox\n");

        try {
            $engine->cmdPull(['missing']);
            self::fail('expected unknown service error');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString("Unknown service: 'missing'", $error->getMessage());
        }
    }

    public function testExplicitProjectNameIsUsedByCommands(): void
    {
        $engine = $this->engine("services:\n  web:\n    image: busybox\n", 'custom');

        self::assertStringContainsString('Project: custom', $this->capture(fn () => $engine->cmdConfig()));
        self::assertSame('custom_web', $engine->config->services['web']['container_name']);
    }

    public function testProjectComposeFileAndDirectoryAreForwarded(): void
    {
        $directory = $this->tempDir();
        $compose = $this->write($directory . '/compose.yaml', "services:\n  web:\n    image: busybox\n");
        $project = new Project($directory, $compose, 'demo');
        $engine = new UdockerCompose([$compose], null, null, null, $project->directory);

        self::assertSame($compose, $engine->composeFiles[0]);
        self::assertSame($directory, $engine->config->projectDir);
    }
}
