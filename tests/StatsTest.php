<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Backend\ComposeBackend;
use DockerHandler\Project\Project;
use DockerHandler\Stats\ContainerStats;
use DockerHandler\Stats\MachineUsage;
use DockerHandler\Stats\StatsCollector;

final class StatsTest extends TestCase
{
    private function writeProject(string $directory, string $compose, string $name = 'demo'): Project
    {
        $file = $this->write($directory . '/compose.yaml', $compose);
        return new Project($directory, $file, $name);
    }

    public function testUdockerContainerListingReturnsEmptyDetails(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  web:
    image: nginx
  db:
    image: postgres
YAML);
        $backend = new ComposeBackend(['udocker-compose'], 'udocker-compose');

        $report = StatsCollector::collectContainers($project, $backend);

        self::assertSame(['web', 'db'], array_map(static fn ($row) => $row->service, $report->containers));
        foreach ($report->containers as $row) {
            self::assertNull($row->container);
            self::assertNull($row->id);
            self::assertNull($row->state);
        }
    }

    public function testDockerContainerListingIsParsed(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  web:
    image: nginx
  db:
    image: postgres
YAML);
        $backend = new ComposeBackend(['docker', 'compose'], 'docker');
        $which = static fn (string $name): ?string => $name === 'docker' ? '/usr/bin/docker' : null;
        $run = static function (array $argv, string $directory): ?string {
            if (in_array('ps', $argv, true)) {
                return "cid1\ncid2\n";
            }
            if (in_array('inspect', $argv, true)) {
                return json_encode([
                    [
                        'Id' => 'cid1',
                        'Name' => '/blog-web-1',
                        'State' => ['Status' => 'running'],
                        'Config' => ['Labels' => ['com.docker.compose.service' => 'web']],
                    ],
                    [
                        'Id' => 'cid2',
                        'Name' => '/blog-db-1',
                        'State' => ['Status' => 'exited'],
                        'Config' => ['Labels' => ['com.docker.compose.service' => 'db']],
                    ],
                ], JSON_THROW_ON_ERROR);
            }
            return null;
        };

        $report = StatsCollector::collectContainers($project, $backend, [], $which, $run);

        self::assertSame(['web', 'db'], array_map(static fn ($row) => $row->service, $report->containers));
        self::assertSame('blog-web-1', $report->containers[0]->container);
        self::assertSame('cid1', $report->containers[0]->id);
        self::assertSame('running', $report->containers[0]->state);
        self::assertSame('blog-db-1', $report->containers[1]->container);
        self::assertSame('exited', $report->containers[1]->state);
    }

    public function testDockerListingFallsBackWhenPsFails(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, "services:\n  web:\n    image: nginx\n");
        $backend = new ComposeBackend(['docker', 'compose'], 'docker');

        $report = StatsCollector::collectContainers(
            $project,
            $backend,
            [],
            static fn (string $name): ?string => $name === 'docker' ? '/usr/bin/docker' : null,
            static fn (): ?string => null,
        );

        self::assertSame('web', $report->containers[0]->service);
        self::assertNull($report->containers[0]->container);
        self::assertNull($report->containers[0]->state);
    }

    public function testServiceFilterOnListing(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  web:
    image: nginx
  db:
    image: postgres
YAML);
        $backend = new ComposeBackend(['udocker-compose'], 'udocker-compose');

        $report = StatsCollector::collectContainers($project, $backend, ['db']);

        self::assertSame(['db'], array_map(static fn ($row) => $row->service, $report->containers));
    }

    public function testUnknownServiceFilterReturnsNothing(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, "services:\n  web:\n    image: nginx\n");
        $backend = new ComposeBackend(['udocker-compose'], 'udocker-compose');

        $report = StatsCollector::collectContainers($project, $backend, ['missing']);

        self::assertSame([], $report->containers);
    }

    public function testContainerStatsAreParsed(): void
    {
        $backend = new ComposeBackend(['docker', 'compose'], 'docker');
        $report = StatsCollector::collectContainerStats(
            'blog-web-1',
            $backend,
            static fn (string $name): ?string => $name === 'docker' ? '/usr/bin/docker' : null,
            static fn (): string => json_encode([
                'ID' => 'cid1',
                'Name' => 'blog-web-1',
                'CPUPerc' => '0.42%',
                'MemUsage' => '12.34MiB / 1GiB',
                'MemPerc' => '1.21%',
            ], JSON_THROW_ON_ERROR) . "\n",
        );

        self::assertSame('blog-web-1', $report->container);
        self::assertSame('0.42%', $report->cpu);
        self::assertSame('12.34MiB / 1GiB', $report->memory);
        self::assertSame('1.21%', $report->memoryPercent);
    }

    public function testBulkContainerStatsAreFetchedInOneDockerCall(): void
    {
        $backend = new ComposeBackend(['docker', 'compose'], 'docker');
        $calls = [];
        $report = StatsCollector::collectContainerStatsBulk(
            ['blog-web-1', 'blog-db-1'],
            $backend,
            static fn (string $name): ?string => $name === 'docker' ? '/usr/bin/docker' : null,
            static function (array $argv, string $directory) use (&$calls): string {
                $calls[] = $argv;
                return json_encode([
                    'Name' => 'blog-web-1',
                    'CPUPerc' => '0.42%',
                    'MemUsage' => '12MiB / 1GiB',
                    'MemPerc' => '1.21%',
                ], JSON_THROW_ON_ERROR) . "\n" . json_encode([
                    'Name' => 'blog-db-1',
                    'CPUPerc' => '0.10%',
                    'MemUsage' => '8MiB / 1GiB',
                    'MemPerc' => '0.80%',
                ], JSON_THROW_ON_ERROR) . "\n";
            },
        );

        self::assertCount(1, $calls);
        self::assertContains('blog-web-1', $calls[0]);
        self::assertContains('blog-db-1', $calls[0]);
        self::assertSame('0.42%', $report['blog-web-1']->cpu);
        self::assertSame('0.10%', $report['blog-db-1']->cpu);
    }

    public function testBulkContainerStatsAreEmptyForUdocker(): void
    {
        $backend = new ComposeBackend(['udocker-compose'], 'udocker-compose');

        $report = StatsCollector::collectContainerStatsBulk(['blog-web-1'], $backend);

        self::assertSame('blog-web-1', $report['blog-web-1']->container);
        self::assertNull($report['blog-web-1']->cpu);
    }

    public function testContainerStatsAreEmptyForUdocker(): void
    {
        $backend = new ComposeBackend(['udocker-compose'], 'udocker-compose');

        self::assertSame('blog-web-1', StatsCollector::collectContainerStats('blog-web-1', $backend)->container);
    }

    public function testStoppedContainerValuesBecomeEmpty(): void
    {
        $backend = new ComposeBackend(['docker', 'compose'], 'docker');
        $report = StatsCollector::collectContainerStats(
            'blog-web-1',
            $backend,
            static fn (string $name): ?string => $name === 'docker' ? '/usr/bin/docker' : null,
            static fn (): string => json_encode([
                'CPUPerc' => '--',
                'MemUsage' => '--',
                'MemPerc' => '--',
            ], JSON_THROW_ON_ERROR) . "\n",
        );

        self::assertNull($report->cpu);
        self::assertNull($report->memory);
        self::assertNull($report->memoryPercent);
    }

    public function testMachineUsageReadsCpuAndMemory(): void
    {
        $usage = StatsCollector::collectMachineUsage(
            static fn (): float => 12.5,
            static fn (): array => [1_000, 4_000, 25.0],
        );

        self::assertSame(12.5, $usage->cpuPercent);
        self::assertSame(1_000, $usage->memoryUsedBytes);
        self::assertSame(4_000, $usage->memoryTotalBytes);
        self::assertSame(25.0, $usage->memoryUsedPercent);
    }

    public function testMachineUsageEmptyWhenProcIsUnavailable(): void
    {
        $usage = StatsCollector::collectMachineUsage(
            static fn (): ?float => null,
            static fn (): array => [null, null, null],
        );

        self::assertEquals(new MachineUsage(), $usage);
    }

    public function testCpuPercentIsCalculatedFromSamples(): void
    {
        self::assertSame(100.0, StatsCollector::cpuPercent([100, 200], [100, 220]));
        self::assertSame(50.0, StatsCollector::cpuPercent([100, 200], [110, 220]));
    }

    public function testMeminfoParsingConvertsKibibytesToBytes(): void
    {
        $info = StatsCollector::parseMeminfo([
            "MemTotal: 1000 kB\n",
            "MemAvailable: 400 kB\n",
        ]);

        self::assertSame(['MemTotal' => 1_024_000, 'MemAvailable' => 409_600], $info);
    }

    public function testMachineUsageAndContainerStatsAreSeparate(): void
    {
        $machine = new MachineUsage(1.0, 2, 3, 4.0);
        $container = new ContainerStats('blog-web-1', '0.1%', '1MiB / 2MiB', '0.2%');

        self::assertSame([], array_intersect(array_keys($machine->toArray()), array_keys($container->toArray())));
        foreach (['container', 'cpu', 'memory', 'services'] as $key) {
            self::assertArrayNotHasKey($key, $machine->toArray());
        }
        foreach (['cpu_percent', 'memory_total_bytes', 'containers'] as $key) {
            self::assertArrayNotHasKey($key, $container->toArray());
        }
    }
}
