<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Exception\ProjectError;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Paths;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProjectTest extends TestCase
{
    private function writeCompose(string $directory, string $name = 'compose.yaml'): string
    {
        return $this->write($directory . '/' . $name, "services: {}\n");
    }

    public function testDefaultsToCurrentDirectory(): void
    {
        $directory = $this->tempDir();
        $compose = $this->writeCompose($directory);

        chdir($directory);
        $project = ProjectResolver::resolveProject();

        self::assertSame($directory, $project->directory);
        self::assertSame($compose, $project->composeFile);
        self::assertNull($project->projectName);
        self::assertNull($project->envFile);
    }

    public function testExplicitFolder(): void
    {
        $directory = $this->tempDir();
        $compose = $this->writeCompose($directory);

        $project = ProjectResolver::resolveProject($directory);

        self::assertSame($compose, $project->composeFile);
        self::assertSame($directory, $project->directory);
    }

    public function testPrefersComposeYamlOverDockerCompose(): void
    {
        $directory = $this->tempDir();
        $this->writeCompose($directory, 'docker-compose.yml');
        $preferred = $this->writeCompose($directory);

        $project = ProjectResolver::resolveProject($directory);

        self::assertSame($preferred, $project->composeFile);
    }

    public function testDefaultOverrideFileIsIncluded(): void
    {
        $directory = $this->tempDir();
        $main = $this->writeCompose($directory);
        $override = $this->writeCompose($directory, 'compose.override.yaml');

        $project = ProjectResolver::resolveProject($directory);

        self::assertSame($main, $project->composeFile);
        self::assertSame([$main, $override], $project->composeFiles());
    }

    public function testFallsBackToDockerComposeYml(): void
    {
        $directory = $this->tempDir();
        $fallback = $this->writeCompose($directory, 'docker-compose.yml');

        $project = ProjectResolver::resolveProject($directory);

        self::assertSame($fallback, $project->composeFile);
    }

    public function testMissingComposeFileListsCandidates(): void
    {
        $directory = $this->tempDir();

        try {
            ProjectResolver::resolveProject($directory);
            self::fail('expected ProjectError');
        } catch (ProjectError $error) {
            foreach (ProjectResolver::COMPOSE_FILENAMES as $name) {
                self::assertStringContainsString($name, $error->getMessage());
            }
        }
    }

    public function testPathMayBeAComposeFile(): void
    {
        $directory = $this->tempDir();
        $compose = $this->writeCompose($directory, 'stack.yml');

        $project = ProjectResolver::resolveProject($compose);

        self::assertSame($directory, $project->directory);
        self::assertSame($compose, $project->composeFile);
    }

    public function testComposeFileCannotBeCombinedWithFilePath(): void
    {
        $directory = $this->tempDir();
        $compose = $this->writeCompose($directory);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('already a compose file');
        ProjectResolver::resolveProject($compose, 'compose.yaml');
    }

    public function testExplicitComposeFileIsRelativeToFolder(): void
    {
        $directory = $this->tempDir();
        $this->writeCompose($directory);
        $custom = $this->writeCompose($directory, 'custom.yml');

        $project = ProjectResolver::resolveProject($directory, 'custom.yml');

        self::assertSame($custom, $project->composeFile);
    }

    public function testAbsoluteComposeFileIsKept(): void
    {
        $directory = $this->tempDir();
        $other = $this->tempDir();
        $compose = $this->writeCompose($other);

        $project = ProjectResolver::resolveProject($directory, $compose);

        self::assertSame($compose, $project->composeFile);
        self::assertSame($directory, $project->directory);
    }

    public function testMissingExplicitComposeFile(): void
    {
        $directory = $this->tempDir();
        $this->writeCompose($directory);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('compose file not found');
        ProjectResolver::resolveProject($directory, 'nope.yml');
    }

    public function testEnvFileIsRelativeToFolder(): void
    {
        $directory = $this->tempDir();
        $this->writeCompose($directory);
        $env = $this->write($directory . '/.env.local', "A=1\n");

        $project = ProjectResolver::resolveProject($directory, envFile: '.env.local');

        self::assertSame($env, $project->envFile);
    }

    public function testMissingEnvFile(): void
    {
        $directory = $this->tempDir();
        $this->writeCompose($directory);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('env file not found');
        ProjectResolver::resolveProject($directory, envFile: '.env.missing');
    }

    public function testProjectNameIsValidated(): void
    {
        $directory = $this->tempDir();
        $this->writeCompose($directory);

        $project = ProjectResolver::resolveProject($directory, projectName: 'my-app_1');

        self::assertSame('my-app_1', $project->projectName);
    }

    public static function invalidProjectNames(): array
    {
        return [
            'empty' => [''],
            'space in name' => ['Bad Name'],
            'leading dash' => ['-leading'],
            'uppercase' => ['UPPER'],
            'slash' => ['with/slash'],
        ];
    }

    #[DataProvider('invalidProjectNames')]
    public function testInvalidProjectNamesAreRejected(string $name): void
    {
        $directory = $this->tempDir();
        $this->writeCompose($directory);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('invalid project name');
        ProjectResolver::resolveProject($directory, projectName: $name);
    }

    public function testMissingFolder(): void
    {
        $directory = $this->tempDir();

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('does not exist');
        ProjectResolver::resolveProject($directory . '/nope');
    }

    public function testIncludeFilesAreExpanded(): void
    {
        $directory = $this->tempDir();
        $base = $this->write($directory . '/base.yml', "services: {}\n");
        $main = $this->write($directory . '/compose.yaml', "include:\n  - base.yml\nservices: {}\n");

        $project = ProjectResolver::expandIncludes(ProjectResolver::resolveProject($main));

        self::assertSame([$base], $project->includedFiles);
    }

    public function testNestedIncludesComeBeforeTheirParent(): void
    {
        $directory = $this->tempDir();
        $deep = $this->write($directory . '/deep.yml', "services: {}\n");
        $middle = $this->write($directory . '/middle.yml', "include:\n  - deep.yml\nservices: {}\n");
        $main = $this->write($directory . '/compose.yaml', "include:\n  - middle.yml\nservices: {}\n");

        $project = ProjectResolver::expandIncludes(ProjectResolver::resolveProject($main));

        self::assertSame([$deep, $middle], $project->includedFiles);
    }

    public function testMappingIncludeWithPathList(): void
    {
        $directory = $this->tempDir();
        $one = $this->write($directory . '/one.yml', "services: {}\n");
        $two = $this->write($directory . '/two.yml', "services: {}\n");
        $main = $this->write($directory . '/compose.yaml', <<<'YAML'
include:
  - path:
      - one.yml
      - two.yml
services: {}
YAML);

        $project = ProjectResolver::expandIncludes(ProjectResolver::resolveProject($main));

        self::assertSame([$one, $two], $project->includedFiles);
    }

    public function testIncludeCycleIsRejected(): void
    {
        $directory = $this->tempDir();
        $first = $this->write($directory . '/first.yml', "include:\n  - second.yml\n");
        $this->write($directory . '/second.yml', "include:\n  - first.yml\n");

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('include cycle');
        ProjectResolver::expandIncludes(ProjectResolver::resolveProject($first));
    }

    public function testMissingIncludeIsRejected(): void
    {
        $directory = $this->tempDir();
        $main = $this->write($directory . '/compose.yaml', "include:\n  - missing.yml\n");

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('included compose file not found');
        ProjectResolver::expandIncludes(ProjectResolver::resolveProject($main));
    }

    public function testUnsupportedIncludeOptionIsRejected(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/base.yml', "services: {}\n");
        $main = $this->write($directory . '/compose.yaml', <<<'YAML'
include:
  - path: base.yml
    project_directory: .
YAML);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('not supported');
        ProjectResolver::expandIncludes(ProjectResolver::resolveProject($main));
    }

    public function testComposeFileFromEnvironment(): void
    {
        $directory = $this->tempDir();
        $first = $this->write($directory . '/first.yml', "services: {}\n");
        $second = $this->write($directory . '/second.yml', "services: {}\n");
        $this->setEnv('COMPOSE_FILE', $first . PATH_SEPARATOR . $second);

        $project = ProjectResolver::resolveProject($directory);

        self::assertSame([$first, $second], $project->composeFiles());
    }
}
