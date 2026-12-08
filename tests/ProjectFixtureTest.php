<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Exception\ProjectError;
use DockerHandler\Project\ProjectResolver;

final class ProjectFixtureTest extends TestCase
{
    public function testEmptyComposeFixtureResolves(): void
    {
        $directory = $this->stageFixture('project/empty');

        $project = ProjectResolver::resolveProject($directory . '/compose.yaml');

        self::assertSame($directory . '/compose.yaml', $project->composeFile);
        self::assertSame($directory, $project->directory);
    }

    public function testIncludeBaseFixtureExpands(): void
    {
        $directory = $this->stageFixture('project/include_base');

        $project = ProjectResolver::expandIncludes(
            ProjectResolver::resolveProject($directory . '/compose.yaml')
        );

        self::assertSame([$directory . '/base.yml'], $project->includedFiles);
    }

    public function testNestedIncludeFixtureOrdersDependenciesFirst(): void
    {
        $directory = $this->stageFixture('project/nested_includes');

        $project = ProjectResolver::expandIncludes(
            ProjectResolver::resolveProject($directory . '/compose.yaml')
        );

        self::assertSame([
            $directory . '/deep.yml',
            $directory . '/middle.yml',
        ], $project->includedFiles);
    }

    public function testIncludePathListFixtureExpandsInOrder(): void
    {
        $directory = $this->stageFixture('project/include_path_list');

        $project = ProjectResolver::expandIncludes(
            ProjectResolver::resolveProject($directory . '/compose.yaml')
        );

        self::assertSame([
            $directory . '/one.yml',
            $directory . '/two.yml',
        ], $project->includedFiles);
    }

    public function testIncludeCycleFixtureIsRejected(): void
    {
        $directory = $this->stageFixture('project/include_cycle');

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('include cycle');
        ProjectResolver::expandIncludes(
            ProjectResolver::resolveProject($directory . '/first.yml')
        );
    }

    public function testMissingIncludeFixtureIsRejected(): void
    {
        $directory = $this->stageFixture('project/missing_include');

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('included compose file not found');
        ProjectResolver::expandIncludes(
            ProjectResolver::resolveProject($directory . '/compose.yaml')
        );
    }

    public function testUnsupportedIncludeOptionFixtureIsRejected(): void
    {
        $directory = $this->stageFixture('project/unsupported_include');

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('not supported');
        ProjectResolver::expandIncludes(
            ProjectResolver::resolveProject($directory . '/compose.yaml')
        );
    }
}
