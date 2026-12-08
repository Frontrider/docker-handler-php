<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Backend\ComposeBackend;
use DockerHandler\Project\Project;
use DockerHandler\Stats\StatsCollector;

final class StatsFixtureTest extends TestCase
{
    public function testTwoServiceFixtureListsEveryService(): void
    {
        $directory = $this->stageFixture('stats/two_services');
        $project = new Project($directory, $directory . '/compose.yaml', 'demo');

        $report = StatsCollector::collectContainers(
            $project,
            new ComposeBackend(['udocker-compose'], 'udocker-compose')
        );

        self::assertSame(['web', 'db'], array_map(
            static fn ($row): string => $row->service,
            $report->containers
        ));
    }

    public function testOneServiceFixtureIsListed(): void
    {
        $directory = $this->stageFixture('stats/one_service');
        $project = new Project($directory, $directory . '/compose.yaml', 'demo');

        $report = StatsCollector::collectContainers(
            $project,
            new ComposeBackend(['udocker-compose'], 'udocker-compose')
        );

        self::assertSame(['web'], array_map(
            static fn ($row): string => $row->service,
            $report->containers
        ));
    }

    public function testContainerStatsStayEmptyWhenDockerReadFails(): void
    {
        $report = StatsCollector::collectContainerStats(
            'blog-web-1',
            new ComposeBackend(['docker', 'compose'], 'docker'),
            static fn (string $name): ?string => $name === 'docker' ? '/usr/bin/docker' : null,
            static fn (): ?string => null,
        );

        self::assertSame('blog-web-1', $report->container);
        self::assertNull($report->cpu);
        self::assertNull($report->memory);
        self::assertNull($report->memoryPercent);
    }
}
