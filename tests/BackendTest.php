<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Backend\BackendResolver;
use DockerHandler\Backend\ComposeBackend;
use DockerHandler\Backend\ComposeCommand;
use DockerHandler\Backend\ComposeRunner;
use DockerHandler\Backend\DockerBackend;
use DockerHandler\Backend\DownOptions;
use DockerHandler\Backend\UdockerBackend;
use DockerHandler\Backend\UpOptions;
use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Exception\BackendError;
use DockerHandler\Project\Project;
use PHPUnit\Framework\Attributes\DataProvider;

final class BackendTest extends TestCase
{
    private function makeProject(): Project
    {
        $directory = $this->tempDir();
        $compose = $this->write($directory . '/compose.yaml', "services: {}\n");
        return new Project($directory, $compose);
    }

    public function testGlobalArgs(): void
    {
        $project = $this->makeProject();

        self::assertSame([
            '-f',
            $project->composeFile,
            '--project-directory',
            $project->directory,
        ], ComposeCommand::composeGlobalArgs($project));
    }

    public function testGlobalArgsIncludeNameAndEnvFile(): void
    {
        $project = $this->makeProject();
        $env = $this->write($project->directory . '/.env', "A=1\n");
        $project = new Project(
            directory: $project->directory,
            composeFile: $project->composeFile,
            projectName: 'demo',
            envFile: $env,
        );

        $args = ComposeCommand::composeGlobalArgs($project);

        self::assertSame(['--project-name', 'demo', '--env-file', $env], array_slice($args, -4));
    }

    public function testGlobalArgsPutExpandedFilesInOrder(): void
    {
        $project = $this->makeProject();
        $base = $this->write($project->directory . '/base.yml', "services: {}\n");
        $project = new Project(
            directory: $project->directory,
            composeFile: $project->composeFile,
            includedFiles: [$base],
            composeFiles: [$base, $project->composeFile],
            expanded: true,
        );

        self::assertSame(['-f', $base, '-f', $project->composeFile], array_slice(ComposeCommand::composeGlobalArgs($project), 0, 4));
    }

    public function testUpDefaultsToDetached(): void
    {
        self::assertSame(['up', '-d'], ComposeCommand::buildUpArgv($this->makeProject(), new UpOptions()));
    }

    public function testUpFlagsAndServices(): void
    {
        $args = ComposeCommand::buildUpArgv($this->makeProject(), new UpOptions(
            build: true,
            forceRecreate: true,
            removeOrphans: true,
            wait: true,
            waitTimeout: 30,
            services: ['web', 'worker'],
            extra: ['--pull', 'always'],
        ));

        self::assertSame([
            'up',
            '-d',
            '--build',
            '--force-recreate',
            '--remove-orphans',
            '--wait',
            '--wait-timeout',
            '30',
            'web',
            'worker',
            '--pull',
            'always',
        ], $args);
    }

    public function testUpAttachDropsDetachedFlag(): void
    {
        self::assertSame(['up'], ComposeCommand::buildUpArgv($this->makeProject(), new UpOptions(attach: true)));
    }

    public function testDownDefaults(): void
    {
        self::assertSame(['down'], ComposeCommand::buildDownArgv(
            $this->makeProject(),
            new DownOptions()
        ));
    }

    public function testDownFlags(): void
    {
        $args = ComposeCommand::buildDownArgv($this->makeProject(), new DownOptions(
            volumes: true,
            removeOrphans: true,
            rmi: 'local',
            timeout: 5,
            extra: ['--dry-run'],
        ));

        self::assertSame([
            'down',
            '--volumes',
            '--remove-orphans',
            '--rmi',
            'local',
            '--timeout',
            '5',
            '--dry-run',
        ], $args);
    }

    public function testAutoPrefersDockerComposePlugin(): void
    {
        $resolver = new BackendResolver(
            new DockerBackend(
                static fn (string $name): ?string => $name === 'docker' ? '/usr/bin/docker' : null,
                static fn (string $docker): bool => true,
            ),
            new UdockerBackend(static fn () => null),
        );

        $backend = $resolver->resolve('auto');

        self::assertSame(['/usr/bin/docker', 'compose'], $backend->command);
        self::assertSame('docker', $backend->kind);
    }

    public function testFallsBackToStandalone(): void
    {
        $paths = ['docker' => '/usr/bin/docker', 'docker-compose' => '/usr/bin/docker-compose'];
        $resolver = new BackendResolver(
            new DockerBackend(
                static fn (string $name): ?string => $paths[$name] ?? null,
                static fn (string $docker): bool => false,
            ),
            new UdockerBackend(static fn () => null),
        );

        $backend = $resolver->resolve();

        self::assertSame(['/usr/bin/docker-compose'], $backend->command);
        self::assertSame('docker-compose', $backend->kind);
    }

    public function testFallsBackToUdockerCompose(): void
    {
        $resolver = new BackendResolver(
            new DockerBackend(static fn (): null => null),
            new UdockerBackend(
                static fn (string $name): ?string => $name === 'udocker' ? '/usr/bin/udocker' : null,
            ),
        );

        $backend = $resolver->resolve();

        self::assertSame([], $backend->command);
        self::assertSame('udocker-compose', $backend->kind);
    }

    public function testDockerComposeWinsOverUdocker(): void
    {
        $resolver = new BackendResolver(
            new DockerBackend(
                static fn (string $name): ?string => $name === 'docker-compose' ? '/usr/bin/docker-compose' : null,
                static fn (): bool => false,
            ),
            new UdockerBackend(static fn (): ?string => '/usr/bin/udocker'),
        );

        self::assertSame('docker-compose', $resolver->resolve()->kind);
    }

    public function testNoComposeCommand(): void
    {
        $resolver = new BackendResolver(
            new DockerBackend(static fn () => null),
            new UdockerBackend(static fn () => null),
        );

        $this->expectException(BackendError::class);
        $this->expectExceptionMessage('no compose command');
        $resolver->resolve();
    }

    public function testNamedBackendRequiresDocker(): void
    {
        $resolver = new BackendResolver(new DockerBackend(static fn () => null));

        $this->expectException(BackendError::class);
        $this->expectExceptionMessage('`docker` was not found');
        $resolver->resolve('docker');
    }

    public function testNamedBackendRequiresPlugin(): void
    {
        $resolver = new BackendResolver(new DockerBackend(
            static fn (): string => '/usr/bin/docker',
            static fn (): bool => false,
        ));

        $this->expectException(BackendError::class);
        $this->expectExceptionMessage('compose plugin');
        $resolver->resolve('docker');
    }

    public static function udockerBackendVariants(): array
    {
        return [
            'udocker' => ['udocker'],
            'udocker-compose' => ['udocker-compose'],
            'UDocker' => ['UDocker'],
        ];
    }

    #[DataProvider('udockerBackendVariants')]
    public function testExplicitUdockerBackendVariants(string $spec): void
    {
        $resolver = new BackendResolver(
            null,
            new UdockerBackend(
                static fn (string $name): ?string => $name === 'udocker' ? '/usr/bin/udocker' : null,
            ),
        );
        $backend = $resolver->resolve($spec);
        self::assertSame([], $backend->command);
        self::assertSame('udocker-compose', $backend->kind);
    }

    public function testAutoUdockerBackendRequiresUdocker(): void
    {
        $resolver = new BackendResolver(
            new DockerBackend(static fn () => null),
            new UdockerBackend(static fn () => null),
        );

        $this->expectException(BackendError::class);
        $this->expectExceptionMessage('no compose command');
        $resolver->resolve('auto');
    }

    public function testEmbeddedEngineIsRunnableInProcess(): void
    {
        $directory = $this->tempDir();
        $compose = $this->write($directory . '/compose.yaml', "services:\n  web:\n    image: busybox\n");
        $engine = new UdockerCompose([$compose], null, null, null, $directory);

        self::assertSame(['web'], $engine->config->getServiceNames());
        self::assertTrue(method_exists($engine, 'cmdUp'));
        self::assertTrue(method_exists($engine, 'cmdDown'));
    }

    public function testUdockerBackendRequiresUdocker(): void
    {
        $resolver = new BackendResolver(null, new UdockerBackend(static fn () => null));

        $this->expectException(BackendError::class);
        $this->expectExceptionMessage('`udocker` was not found');
        $resolver->resolve('udocker');
    }

    public function testUdockerBinaryFromEnvironment(): void
    {
        $udocker = $this->write($this->tempDir() . '/udocker', "#!/bin/sh\n");
        chmod($udocker, 0755);
        $backend = new UdockerBackend(
            static fn () => null,
            [UdockerBackend::UDOCKER_ENV => $udocker],
        );

        self::assertSame('udocker-compose', $backend->resolve()->kind);
    }

    public function testCustomCommandPrefix(): void
    {
        $resolver = new BackendResolver(
            isExecutable: static fn (string $program): bool => $program === 'podman',
        );

        $backend = $resolver->resolve('podman compose');

        self::assertSame(['podman', 'compose'], $backend->command);
        self::assertSame('custom', $backend->kind);
    }

    public function testCustomCommandMustExist(): void
    {
        $resolver = new BackendResolver(isExecutable: static fn (): bool => false);

        $this->expectException(BackendError::class);
        $this->expectExceptionMessage('not found');
        $resolver->resolve('definitely-not-installed compose');
    }

    public function testCustomExecutablePath(): void
    {
        $backend = (new BackendResolver())->resolve(PHP_BINARY);

        self::assertSame([PHP_BINARY], $backend->command);
        self::assertSame('custom', $backend->kind);
    }

    public function testFixtureProjectGlobalArgs(): void
    {
        $directory = $this->stageFixture('backend/empty');
        $project = new Project($directory, $directory . '/compose.yaml');

        self::assertSame([
            '-f',
            $directory . '/compose.yaml',
            '--project-directory',
            $directory,
        ], ComposeCommand::composeGlobalArgs($project));
    }

    public function testUnbalancedQuotesAreRejected(): void
    {
        $this->expectException(BackendError::class);
        $this->expectExceptionMessage('cannot parse');
        (new BackendResolver())->resolve("docker 'compose");
    }

    public function testBackendFromEnvironment(): void
    {
        $resolver = new BackendResolver(
            new DockerBackend(
                static fn (): string => '/usr/bin/docker',
                static fn (): bool => true,
            ),
            env: [BackendResolver::COMPOSE_ENV => 'docker'],
        );

        self::assertSame(['/usr/bin/docker', 'compose'], $resolver->resolve()->command);
    }

    public function testRunnerDryRunPrintsCommand(): void
    {
        $project = $this->makeProject();
        $stream = fopen('php://temp', 'w+');
        $runner = new ComposeRunner(
            new ComposeBackend(['docker', 'compose']),
            $project,
            dryRun: true,
            stdout: $stream,
        );

        self::assertSame(0, $runner->run(['up', '-d']));
        rewind($stream);
        $output = trim((string) stream_get_contents($stream));
        self::assertStringStartsWith('docker compose -f ', $output);
        self::assertStringEndsWith('up -d', $output);
    }

    public function testRunnerReturnsExecutorCode(): void
    {
        $project = $this->makeProject();
        $seen = [];
        $runner = new ComposeRunner(
            new ComposeBackend(['docker', 'compose']),
            $project,
            executor: static function (array $argv, string $cwd) use (&$seen): int {
                $seen = [$argv, $cwd];
                return 7;
            },
        );

        self::assertSame(7, $runner->run(['down']));
        self::assertSame(['docker', 'compose'], array_slice($seen[0], 0, 2));
        self::assertSame('down', $seen[0][count($seen[0]) - 1]);
        self::assertSame($project->directory, $seen[1]);
    }

    public function testRunnerMapsSignalsToShellCodes(): void
    {
        $runner = new ComposeRunner(
            new ComposeBackend(['docker', 'compose']),
            $this->makeProject(),
            executor: static fn (): int => -15,
        );

        self::assertSame(143, $runner->run(['up']));
    }

    public function testRunnerReportsMissingExecutable(): void
    {
        $runner = new ComposeRunner(
            new ComposeBackend(['missing', 'compose']),
            $this->makeProject(),
            executor: static function (): int {
                throw new \RuntimeException('No such file or directory');
            },
        );

        $this->expectException(BackendError::class);
        $this->expectExceptionMessage('failed to run');
        $runner->run(['up']);
    }

    public function testRunnerVerbosePrintsCommand(): void
    {
        $stream = fopen('php://temp', 'w+');
        $runner = new ComposeRunner(
            new ComposeBackend(['docker', 'compose']),
            $this->makeProject(),
            verbose: true,
            stderr: $stream,
            executor: static fn (): int => 0,
        );

        self::assertSame(0, $runner->run(['up', '-d']));
        rewind($stream);
        self::assertStringStartsWith('+ docker compose ', (string) stream_get_contents($stream));
    }
}
