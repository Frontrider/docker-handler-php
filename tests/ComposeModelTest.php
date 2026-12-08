<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Compose\ComposeModel;
use DockerHandler\Engine\ComposeConfig;
use DockerHandler\Exception\ComposeModelError;
use DockerHandler\Exception\ProjectError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Paths;

final class ComposeModelTest extends TestCase
{
    public function testMultiFileMergeUsesComposeRules(): void
    {
        $directory = $this->tempDir();
        $base = $this->write($directory . '/compose.yaml', <<<'YAML'
services:
  app:
    image: busybox
    command: ["sh", "-c", "echo base"]
    environment:
      A: one
      B: base
    ports:
      - "8080:80"
    volumes:
      - shared:/data
      - cache:/cache
volumes:
  shared:
  cache:
  other:
  logs:
YAML);
        $override = $this->write($directory . '/override.yaml', <<<'YAML'
services:
  app:
    command: ["sh", "-c", "echo override"]
    environment:
      B: override
      C: three
    ports:
      - target: 80
        published: 8080
        protocol: tcp
    volumes:
      - other:/data
      - logs:/logs
YAML);

        $project = new Project(
            directory: Paths::resolve($directory),
            composeFile: $base,
            composeFiles: [$base, $override],
        );
        $app = ProjectResolver::loadComposeDocument($project)['services']['app'];

        self::assertSame(['sh', '-c', 'echo override'], $app['command']);
        self::assertSame(['A' => 'one', 'B' => 'override', 'C' => 'three'], $app['environment']);
        self::assertSame([
            ['target' => 80, 'published' => 8080, 'protocol' => 'tcp'],
        ], $app['ports']);
        self::assertSame(['other:/data', 'cache:/cache', 'logs:/logs'], $app['volumes']);
    }

    public function testMultiFileLoggingMergeFollowsDriverRules(): void
    {
        $directory = $this->tempDir();
        $base = $this->write($directory . '/compose.yaml', <<<'YAML'
services:
  same:
    image: busybox
    logging:
      driver: json-file
      options:
        max-size: 10m
        labels: base
  changed:
    image: busybox
    logging:
      driver: json-file
      options:
        max-size: 10m
        labels: base
YAML);
        $override = $this->write($directory . '/override.yaml', <<<'YAML'
services:
  same:
    logging:
      options:
        max-file: "3"
        labels: app
  changed:
    logging:
      driver: local
      options:
        max-file: "3"
YAML);

        $project = new Project(
            directory: Paths::resolve($directory),
            composeFile: $base,
            composeFiles: [$base, $override],
        );
        $services = ProjectResolver::loadComposeDocument($project)['services'];

        self::assertSame([
            'driver' => 'json-file',
            'options' => [
                'max-size' => '10m',
                'labels' => 'app',
                'max-file' => '3',
            ],
        ], $services['same']['logging']);
        self::assertSame([
            'driver' => 'local',
            'options' => ['max-file' => '3'],
        ], $services['changed']['logging']);
    }

    public function testInterpolationDefaultsAndAlternates(): void
    {
        $env = ['SET' => 'value', 'EMPTY' => ''];
        $cases = [
            '${MISSING:-fallback}' => 'fallback',
            '${MISSING-fallback}' => 'fallback',
            '${EMPTY:-fallback}' => 'fallback',
            '${EMPTY-fallback}' => '',
            '${MISSING+alt}' => '',
            '${SET+alt}' => 'alt',
            '${EMPTY+alt}' => 'alt',
            '${EMPTY:+alt}' => '',
            '${MISSING:-${OTHER:-deep}}' => 'deep',
        ];

        foreach ($cases as $expression => $expected) {
            self::assertSame($expected, ComposeModel::interpolateString($expression, $env), $expression);
        }
    }

    public function testInterpolationEscapesLiteralDollar(): void
    {
        self::assertSame(
            'echo $HOST_VALUE host ${HOST_VALUE}',
            ComposeModel::interpolateString(
                'echo $$HOST_VALUE $HOST_VALUE $${HOST_VALUE}',
                ['HOST_VALUE' => 'host']
            )
        );
    }

    public function testInterpolationRequiredVariableThrows(): void
    {
        $this->expectException(ComposeModelError::class);
        $this->expectExceptionMessage('required variable MISSING');
        ComposeModel::interpolateString('${MISSING:?boom}', []);
    }

    public function testExtendsMergesMappingsSequencesAndScalars(): void
    {
        $directory = $this->tempDir();
        $project = $this->project($directory, <<<'YAML'
services:
  base:
    image: busybox
    environment:
      A: one
      B: base
    cap_add:
      - NET_ADMIN
      - SYS_TIME
    ports:
      - "8080:80"
    volumes:
      - shared:/data
      - cache:/cache
    logging:
      driver: json-file
      options:
        max-size: 10m
        labels: base
  app:
    extends: base
    environment:
      B: app
      C: three
    cap_add:
      - SYS_TIME
      - SYS_PTRACE
    ports:
      - "8443:443"
    volumes:
      - other:/data
      - logs:/logs
    logging:
      driver: local
      options:
        max-file: "3"
volumes:
  shared: {}
  cache: {}
  other: {}
  logs: {}
YAML);

        $app = ProjectResolver::loadComposeDocument($project)['services']['app'];

        self::assertSame('busybox', $app['image']);
        self::assertSame(['A' => 'one', 'B' => 'app', 'C' => 'three'], $app['environment']);
        self::assertSame(['NET_ADMIN', 'SYS_TIME', 'SYS_PTRACE'], $app['cap_add']);
        self::assertSame(['8080:80', '8443:443'], $app['ports']);
        self::assertSame(['other:/data', 'cache:/cache', 'logs:/logs'], $app['volumes']);
        self::assertSame([
            'driver' => 'local',
            'options' => ['max-file' => '3'],
        ], $app['logging']);
    }

    public function testExtendsCrossFileRebasesRelativePaths(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/base.yaml', <<<'YAML'
services:
  base:
    image: busybox
    env_file: ./common.env
    volumes:
      - ./data:/data
YAML);
        $this->write($directory . '/common.env', "FROM_FILE=app\n");
        $compose = $this->write($directory . '/compose.yaml', <<<'YAML'
services:
  app:
    extends:
      file: base.yaml
      service: base
    environment:
      EXTRA: from-env-file
YAML);

        $project = new Project(
            directory: Paths::resolve($directory),
            composeFile: $compose,
            projectName: 'demo',
        );
        $app = ProjectResolver::loadComposeDocument($project)['services']['app'];

        self::assertSame(Paths::resolve($directory . '/common.env'), $app['env_file']);
        self::assertSame([Paths::resolve($directory . '/data') . ':/data'], $app['volumes']);
        self::assertSame('busybox', $app['image']);
        self::assertSame('from-env-file', $app['environment']['EXTRA']);
    }

    public function testExtendsHonorsResetAndOverrideTags(): void
    {
        $directory = $this->tempDir();
        $project = $this->project($directory, <<<'YAML'
services:
  base:
    image: busybox
    ports:
      - "8080:80"
    environment:
      KEEP: base
      DROP: base
    dns:
      - 1.1.1.1
  app:
    extends: base
    ports: !override ["8443:443"]
    environment:
      DROP: !reset
    dns: !reset []
YAML);

        $app = ProjectResolver::loadComposeDocument($project)['services']['app'];

        self::assertSame(['8443:443'], $app['ports']);
        self::assertSame(['KEEP' => 'base'], $app['environment']);
        self::assertArrayNotHasKey('dns', $app);
    }

    public function testExtendsCycleIsRejected(): void
    {
        $directory = $this->tempDir();
        $project = $this->project($directory, <<<'YAML'
services:
  a:
    image: busybox
    extends: b
  b:
    image: busybox
    extends: a
YAML);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('extends cycle');
        ProjectResolver::loadComposeDocument($project);
    }

    public function testUndefinedVolumeIsRejected(): void
    {
        $directory = $this->tempDir();
        $project = $this->project($directory, <<<'YAML'
services:
  app:
    image: busybox
    volumes:
      - missing:/data
YAML);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage("undefined volume 'missing'");
        ProjectResolver::loadComposeDocument($project);
    }

    public function testProjectAndEngineShareYamlAndEnvironmentLoading(): void
    {
        $directory = $this->tempDir();
        $compose = $this->write($directory . '/compose.yaml', <<<'YAML'
services:
  app:
    image: busybox
    environment:
      GREETING: ${GREETING}
YAML);
        $previous = getenv('GREETING');
        putenv('GREETING=hello');
        try {
            $project = new Project(Paths::resolve($directory), $compose, 'demo');
            $planning = ProjectResolver::loadComposeDocument($project);
            $engine = new ComposeConfig(
                [$compose],
                projectName: 'demo',
                projectDirectory: Paths::resolve($directory),
            );
        } finally {
            $previous === false
                ? putenv('GREETING')
                : putenv('GREETING=' . $previous);
        }

        self::assertSame('hello', $planning['services']['app']['environment']['GREETING']);
        self::assertSame('hello', $engine->services['app']['environment']['GREETING']);
    }
}
