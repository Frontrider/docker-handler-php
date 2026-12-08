<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\ComposeConfig;
use DockerHandler\Exception\ProjectError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Paths;

/**
 * Fixture-driven port of tests/test_extends.py.
 *
 * The compose files under tests/compose/extends are unmodified copies of the
 * upstream fixtures, so the !reset and !override tags are exercised exactly as
 * Docker Compose expects them.
 */
final class ExtendsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function fixtureServices(string $name): array
    {
        $directory = $this->stageFixture('extends/' . $name);
        $project = new Project(
            directory: $directory,
            composeFile: $directory . '/compose.yaml',
            projectName: 'demo',
        );
        return ProjectResolver::loadComposeDocument($project)['services'];
    }

    private function fixtureProject(string $name): Project
    {
        $directory = $this->stageFixture('extends/' . $name);
        return new Project(
            directory: $directory,
            composeFile: $directory . '/compose.yaml',
            projectName: 'demo',
        );
    }

    public function testSameFileExtendsMergesMappingsSequencesAndScalars(): void
    {
        $app = $this->fixtureServices('same_file')['app'];

        self::assertSame('busybox', $app['image']);
        self::assertSame(['BASE' => 'base', 'OVERRIDE' => 'app'], $app['environment']);
        self::assertSame(['NET_ADMIN', 'SYS_TIME'], $app['cap_add']);
        self::assertSame(['sh', '-c', 'echo app'], $app['command']);
    }

    public function testExtendsMergesScalarsWithChildPrecedence(): void
    {
        $app = $this->fixtureServices('scalars')['app'];

        self::assertSame('busybox', $app['image']);
        self::assertSame('1000', $app['user']);
        self::assertSame(['sh', '-c', 'echo app'], $app['command']);
    }

    public function testExtendsMergesEnvironmentMappings(): void
    {
        $app = $this->fixtureServices('environment-mapping')['app'];

        self::assertSame(['A' => 'one', 'B' => 'app', 'C' => 'three'], $app['environment']);
    }

    public function testExtendsMergesEnvironmentListSyntax(): void
    {
        $app = $this->fixtureServices('environment-list')['app'];

        self::assertSame(['A' => 'one', 'B' => 'app', 'C' => 'three'], $app['environment']);
    }

    public function testExtendsMergesLabelsMappings(): void
    {
        $app = $this->fixtureServices('labels-mapping')['app'];

        self::assertSame(['base' => '1', 'shared' => 'app', 'app' => '2'], $app['labels']);
    }

    public function testExtendsAppendsAndDeduplicatesSequences(): void
    {
        $app = $this->fixtureServices('sequences-dedupe')['app'];

        self::assertSame(['NET_ADMIN', 'SYS_TIME', 'SYS_PTRACE'], $app['cap_add']);
    }

    public function testExtendsDeduplicatesDnsEntries(): void
    {
        $app = $this->fixtureServices('dns-dedupe')['app'];

        self::assertSame(['1.1.1.1', '8.8.8.8', '9.9.9.9'], $app['dns']);
    }

    public function testExtendsMergesPortsWithDeduplication(): void
    {
        $app = $this->fixtureServices('ports')['app'];

        self::assertSame(['8080:80', '8443:443', '9000:90'], $app['ports']);
    }

    public function testExtendsMergesVolumesByTarget(): void
    {
        $app = $this->fixtureServices('volumes-by-target')['app'];

        self::assertSame(['other:/data', 'cache:/cache', 'logs:/logs'], $app['volumes']);
    }

    public function testExtendsMergesDevicesByTarget(): void
    {
        $app = $this->fixtureServices('devices-by-target')['app'];

        self::assertSame([
            '/dev/b:/dev/x:r',
            '/dev/c:/dev/z:rwm',
            '/dev/d:/dev/w:rwm',
        ], $app['devices']);
    }

    public function testExtendsMergesHealthcheckMappings(): void
    {
        $app = $this->fixtureServices('healthcheck')['app'];

        self::assertSame([
            'test' => ['CMD', 'true'],
            'interval' => '5s',
            'retries' => 3,
        ], $app['healthcheck']);
    }

    public function testExtendsAllowsDisablingABaseHealthcheck(): void
    {
        $app = $this->fixtureServices('healthcheck-disable')['app'];

        self::assertSame([
            'test' => ['CMD', 'true'],
            'disable' => true,
        ], $app['healthcheck']);
    }

    public function testExtendsReplacesLoggingWhenDriverChanges(): void
    {
        $app = $this->fixtureServices('logging-merge')['app'];

        self::assertSame([
            'driver' => 'local',
            'options' => ['max-file' => '3'],
        ], $app['logging']);
    }

    public function testExtendsMergesLoggingOptionsForSameDriver(): void
    {
        $app = $this->fixtureServices('logging-merge-same-driver')['app'];

        self::assertSame([
            'driver' => 'json-file',
            'options' => [
                'max-size' => '10m',
                'labels' => 'app',
                'max-file' => '3',
            ],
        ], $app['logging']);
    }

    public function testExtendsMergesLoggingOptionsWhenOneDriverIsUnset(): void
    {
        $app = $this->fixtureServices('logging-merge-no-base-driver')['app'];

        self::assertEquals([
            'driver' => 'json-file',
            'options' => [
                'max-size' => '10m',
                'labels' => 'base',
                'max-file' => '3',
            ],
        ], $app['logging']);
    }

    public function testCrossFileExtendsRebasesRelativePaths(): void
    {
        $project = $this->fixtureProject('cross_file');
        $document = ProjectResolver::loadComposeDocument($project);
        $app = $document['services']['app'];

        self::assertSame(
            Paths::resolve($project->directory . '/common.env'),
            $app['env_file']
        );
        self::assertSame(
            [Paths::resolve($project->directory . '/data') . ':/data'],
            $app['volumes']
        );
        self::assertSame(['FROM_FILE' => 'app'], $app['environment']);

        $config = new ComposeConfig(
            [$project->composeFile],
            projectName: 'demo',
            projectDirectory: $project->directory,
        );
        $service = $config->services['app'];

        self::assertSame('busybox', $service['image']);
        self::assertSame('app', $service['environment']['FROM_FILE']);
        self::assertSame('from-env-file', $service['environment']['EXTRA']);
    }

    public function testExtendsMergesBuildSubkeysPathAware(): void
    {
        $app = $this->fixtureServices('build-merge')['app'];

        self::assertSame('./app-context', $app['build']['context']);
        self::assertSame('Basefile', $app['build']['dockerfile']);
        self::assertSame([
            'A' => 'one',
            'B' => 'app',
            'C' => 'three',
        ], $app['build']['args']);
        self::assertSame([
            'base' => '1',
            'shared' => 'app',
        ], $app['build']['labels']);
        self::assertSame([
            'base-host:1.1.1.1',
            'app-host:2.2.2.2',
        ], $app['build']['extra_hosts']);
    }

    public function testExtendsMergesDeploySubkeysPathAware(): void
    {
        $deploy = $this->fixtureServices('deploy-merge')['app']['deploy'];

        self::assertSame(2, $deploy['replicas']);
        self::assertSame([
            'base' => '1',
            'shared' => 'app',
        ], $deploy['labels']);
        self::assertSame([
            'node.role == manager',
            'node.labels.zone == east',
        ], $deploy['placement']['constraints']);
        self::assertSame([
            'cpus' => '1',
            'memory' => '1G',
        ], $deploy['resources']['limits']);
    }

    public function testExtendsMergesDependsOnAndNetworks(): void
    {
        $app = $this->fixtureServices('replace-mappings')['app'];

        self::assertSame([
            'db' => ['condition' => 'service_started'],
            'cache' => ['condition' => 'service_healthy'],
        ], $app['depends_on']);
        self::assertSame([
            'default' => ['aliases' => ['base-alias']],
            'frontend' => ['aliases' => ['app-alias']],
        ], $app['networks']);
    }

    public function testExtendsAppendsExtraHosts(): void
    {
        $app = $this->fixtureServices('extra-hosts')['app'];

        self::assertSame([
            'base-host:1.1.1.1',
            'shared-host:1.1.1.1',
            'shared-host:9.9.9.9',
        ], $app['extra_hosts']);
    }

    public function testExtendsMergesSysctlsInListAndMappingForms(): void
    {
        $app = $this->fixtureServices('sysctls')['app'];

        self::assertSame([
            'net.core.somaxconn' => '1024',
            'kernel.msgmax' => 131072,
        ], $app['sysctls']);
    }

    public function testExtendsMergesConfigsByTarget(): void
    {
        $app = $this->fixtureServices('configs-target')['app'];

        self::assertSame([
            ['source' => 'app-conf', 'target' => '/etc/app.conf'],
        ], $app['configs']);
    }

    public function testExtendsMergesSecretsByTarget(): void
    {
        $app = $this->fixtureServices('secrets-target')['app'];

        self::assertSame([
            ['source' => 'app-secret', 'target' => 'app-secret'],
        ], $app['secrets']);
    }

    public function testExtendsKeepsEquivalentPortForms(): void
    {
        $app = $this->fixtureServices('ports-unique')['app'];

        self::assertSame([
            '8080:80',
            ['target' => 80, 'published' => 8080, 'protocol' => 'tcp'],
        ], $app['ports']);
    }

    public function testExtendsAppendsBlkioDeviceEntries(): void
    {
        $app = $this->fixtureServices('blkio-keyed')['app'];

        self::assertSame([
            ['path' => '/dev/a', 'rate' => '1mb'],
            ['path' => '/dev/c', 'rate' => '2mb'],
            ['path' => '/dev/a', 'rate' => '3mb'],
        ], $app['blkio_config']['device_read_bps']);
    }

    public function testExtendsHonorsResetAndOverrideTags(): void
    {
        $app = $this->fixtureServices('merge-tags')['app'];

        self::assertSame(['8443:443'], $app['ports']);
        self::assertSame(['KEEP' => 'base'], $app['environment']);
        self::assertArrayNotHasKey('dns', $app);
    }

    public function testExtendsFilePathsAreRelativeToTheDeclaringFile(): void
    {
        $app = $this->fixtureServices('file-base')['app'];

        self::assertSame('busybox', $app['image']);
        self::assertSame('root', $app['user']);
    }

    public function testExtendsRebasesAdditionalContextsAndWatchPaths(): void
    {
        $project = $this->fixtureProject('path-fields');
        $app = ProjectResolver::loadComposeDocument($project)['services']['app'];
        $common = $project->directory . '/common';

        self::assertSame(Paths::resolve($common), $app['build']['context']);
        self::assertSame([
            'shared' => Paths::resolve($common . '/shared'),
        ], $app['build']['additional_contexts']);
        self::assertSame(
            Paths::resolve($common . '/src'),
            $app['develop']['watch'][0]['path']
        );
    }

    public function testExtendsRejectsUndefinedNamedVolume(): void
    {
        $project = $this->fixtureProject('undefined-volume');

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage("undefined volume 'missing'");
        ProjectResolver::loadComposeDocument($project);
    }

    public function testExtendsCycleIsRejected(): void
    {
        $project = $this->fixtureProject('cycle');

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('extends cycle');
        ProjectResolver::loadComposeDocument($project);
    }
}
