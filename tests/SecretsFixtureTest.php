<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Secrets\SecretManager;
use DockerHandler\Util\Paths;

final class SecretsFixtureTest extends TestCase
{
    private function makeProject(string $fixture): Project
    {
        $directory = $this->stageFixture('secret/' . $fixture);
        return new Project($directory, $directory . '/compose.yaml', 'demo');
    }

    public function testFileSecretFixtureIsRegisteredInPlace(): void
    {
        $project = $this->makeProject('file_secret');
        $source = $this->write($project->directory . '/secrets/db.txt', 'hunter2');
        $data = Paths::resolve($project->directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        self::assertSame(['secret demo_db_password' => $source], $plan->mappings);
        self::assertFalse(is_link($source));
    }

    public function testMissingFileSecretFixtureLinksManagedFile(): void
    {
        $project = $this->makeProject('file_secret');
        $data = Paths::resolve($project->directory . '/data');
        $managed = $this->write($data . '/secrets/demo/db_password', 'hunter2');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        $source = $project->directory . '/secrets/db.txt';
        self::assertTrue(is_link($source));
        self::assertSame(Paths::resolve($managed), Paths::resolve($source));
        self::assertSame(['secret demo_db_password' => Paths::resolve($managed)], $plan->mappings);
    }

    public function testIncludeFixtureSecretIsPrepared(): void
    {
        $project = $this->makeProject('include');
        $source = $this->write($project->directory . '/secrets/db.txt', 'hunter2');
        $data = Paths::resolve($project->directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        self::assertSame(['secret demo_db_password' => $source], $plan->mappings);
    }

    public function testExternalSecretFixtureUsesMappedFileAndMode(): void
    {
        $project = $this->makeProject('external_secret');
        $data = Paths::resolve($project->directory . '/data');
        mkdir($data, 0777, true);
        $managed = $this->write($project->directory . '/shared-secret', 'top secret');
        $this->write($data . '/secrets.json', json_encode([
            'version' => 1,
            'secrets' => ['shared_password' => $managed],
        ], JSON_THROW_ON_ERROR));

        $plan = SecretManager::prepareSecretFiles($project, $data);

        $source = $project->directory . '/secrets/db_password';
        self::assertTrue(is_link($source));
        self::assertSame(Paths::resolve($managed), Paths::resolve($source));
        self::assertSame(0400, fileperms($managed) & 0777);
        self::assertSame(['secret shared_password' => Paths::resolve($managed)], $plan->mappings);
    }

    public function testExternalSecretWithoutFileFixtureIsRejected(): void
    {
        $project = $this->makeProject('external_secret');
        $data = Paths::resolve($project->directory . '/data');

        try {
            SecretManager::prepareSecretFiles($project, $data);
            self::fail('expected SecretError');
        } catch (\DockerHandler\Exception\SecretError $error) {
            self::assertStringContainsString('has no file', $error->getMessage());
            self::assertStringContainsString('secrets.json', $error->getMessage());
            self::assertStringContainsString('db_password', $error->getMessage());
            self::assertDirectoryDoesNotExist($data);
        }
    }

    public function testEnvironmentSecretFixtureStaysNative(): void
    {
        $project = $this->makeProject('environment_secret');
        $data = Paths::resolve($project->directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        self::assertSame([], $plan->mappings);
        self::assertDirectoryDoesNotExist($data);
    }

    public function testFileConfigFixtureIsRegistered(): void
    {
        $project = $this->makeProject('file_config');
        $source = $this->write($project->directory . '/configs/app.conf', "listen = true\n");
        $data = Paths::resolve($project->directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        self::assertSame(['config demo_app_conf' => $source], $plan->mappings);
    }

    public function testExplicitModeFixtureSetsMode(): void
    {
        $project = $this->makeProject('explicit_mode');
        $source = $this->write($project->directory . '/secrets/db.txt', 'hunter2');
        $data = Paths::resolve($project->directory . '/data');

        SecretManager::prepareSecretFiles($project, $data);

        self::assertSame(0400, fileperms($source) & 0777);
    }

    public function testUidGidFixtureWarns(): void
    {
        $project = $this->makeProject('uid_gid');
        $this->write($project->directory . '/secrets/db.txt', 'hunter2');
        $data = Paths::resolve($project->directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        self::assertTrue($this->anyContains($plan->warnings, 'uid/gid'));
    }

    /**
     * @param list<string> $items
     */
    private function anyContains(array $items, string $needle): bool
    {
        foreach ($items as $item) {
            if (str_contains($item, $needle)) {
                return true;
            }
        }
        return false;
    }
}
