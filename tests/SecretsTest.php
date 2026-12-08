<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Exception\SecretError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Secrets\SecretManager;
use DockerHandler\Util\Paths;

final class SecretsTest extends TestCase
{
    private const SECRET_COMPOSE = <<<'YAML'
services:
  app:
    image: app
    secrets:
      - db_password
secrets:
  db_password:
    file: ./secrets/db.txt
YAML;

    private const CONFIG_COMPOSE = <<<'YAML'
services:
  app:
    image: app
    configs:
      - app_conf
configs:
  app_conf:
    file: ./configs/app.conf
YAML;

    private const EXTERNAL_SECRET_COMPOSE = <<<'YAML'
services:
  app:
    image: app
    secrets:
      - source: db_password
        mode: "0400"
secrets:
  db_password:
    external: true
    name: shared_password
YAML;

    private function writeProject(string $directory, string $compose, string $name = 'demo'): Project
    {
        $file = $this->write($directory . '/compose.yaml', $compose);
        return new Project(Paths::resolve($directory), $file, $name);
    }

    public function testFileSecretIsRegisteredInPlace(): void
    {
        $directory = $this->tempDir();
        $source = $this->write($directory . '/secrets/db.txt', 'hunter2');
        $project = $this->writeProject($directory, self::SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        self::assertFalse(is_link($source));
        self::assertSame('hunter2', $this->read($source));
        self::assertSame(self::SECRET_COMPOSE, $this->read($project->composeFile));
        $mapping = json_decode($this->read($data . '/secrets.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'version' => 1,
            'secrets' => ['demo_db_password' => $source],
        ], $mapping);
        self::assertSame(['secret demo_db_password' => $source], $plan->mappings);
    }

    public function testMissingSecretSourceLinksManagedFile(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, self::SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');
        $managed = $this->write($data . '/secrets/demo/db_password', 'hunter2');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        $source = $directory . '/secrets/db.txt';
        self::assertTrue(is_link($source));
        self::assertSame(Paths::resolve($managed), Paths::resolve($source));
        self::assertSame('hunter2', $this->read($source));
        self::assertSame(0444, fileperms($managed) & 0777);
        $mapping = json_decode($this->read($data . '/secrets.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(Paths::resolve($managed), $mapping['secrets']['demo_db_password']);
        self::assertSame(['secret demo_db_password' => Paths::resolve($managed)], $plan->mappings);
    }

    public function testSecretDeclaredInIncludedFileIsPrepared(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/base.yml', <<<'YAML'
services:
  app:
    image: app
    secrets:
      - db_password
secrets:
  db_password:
    file: ./secrets/db.txt
YAML);
        $source = $this->write($directory . '/secrets/db.txt', 'hunter2');
        $project = $this->writeProject($directory, "include:\n  - base.yml\nservices: {}\n");
        $data = Paths::resolve($directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        self::assertSame(['secret demo_db_password' => $source], $plan->mappings);
    }

    public function testExternalSecretUsesMappedFileAndMode(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, self::EXTERNAL_SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $managed = $this->write($directory . '/shared-secret', 'top secret');
        $document = [
            'version' => 1,
            'secrets' => ['shared_password' => $managed],
        ];
        $this->write($data . '/secrets.json', json_encode($document, JSON_THROW_ON_ERROR));

        $plan = SecretManager::prepareSecretFiles($project, $data);

        $source = $directory . '/secrets/db_password';
        self::assertTrue(is_link($source));
        self::assertSame(Paths::resolve($managed), Paths::resolve($source));
        self::assertSame(0400, fileperms($managed) & 0777);
        self::assertSame(['secret shared_password' => Paths::resolve($managed)], $plan->mappings);
        self::assertSame($document, json_decode($this->read($data . '/secrets.json'), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testExternalSecretWithoutFileErrors(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, self::EXTERNAL_SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');

        try {
            SecretManager::prepareSecretFiles($project, $data);
            self::fail('expected SecretError');
        } catch (SecretError $error) {
            self::assertStringContainsString('has no file', $error->getMessage());
            self::assertStringContainsString('secrets.json', $error->getMessage());
            self::assertStringContainsString('db_password', $error->getMessage());
            self::assertDirectoryDoesNotExist($data);
        }
    }

    public function testEnvironmentSecretIsLeftNative(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    secrets:
      - db_password
secrets:
  db_password:
    environment: DB_PASSWORD
YAML);
        $data = Paths::resolve($directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        self::assertSame([], $plan->mappings);
        self::assertDirectoryDoesNotExist($data);
    }

    public function testFileConfigIsRegistered(): void
    {
        $directory = $this->tempDir();
        $source = $this->write($directory . '/configs/app.conf', "listen = true\n");
        $project = $this->writeProject($directory, self::CONFIG_COMPOSE);
        $data = Paths::resolve($directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data);

        $mapping = json_decode($this->read($data . '/configs.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'version' => 1,
            'configs' => ['demo_app_conf' => $source],
        ], $mapping);
        self::assertSame(['config demo_app_conf' => $source], $plan->mappings);
    }

    public function testExplicitModeIsAppliedToNativeFile(): void
    {
        $directory = $this->tempDir();
        $source = $this->write($directory . '/secrets/db.txt', 'hunter2');
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    secrets:
      - source: db_password
        mode: "0400"
secrets:
  db_password:
    file: ./secrets/db.txt
YAML);

        SecretManager::prepareSecretFiles($project, Paths::resolve($directory . '/data'));

        self::assertSame(0400, fileperms($source) & 0777);
    }

    public function testUidAndGidWarn(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/secrets/db.txt', 'hunter2');
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    secrets:
      - source: db_password
        uid: "1000"
        gid: "1000"
secrets:
  db_password:
    file: ./secrets/db.txt
YAML);

        $plan = SecretManager::prepareSecretFiles($project, Paths::resolve($directory . '/data'));

        self::assertTrue($this->anyContains($plan->warnings, 'uid/gid'));
    }

    public function testDryRunDoesNotWriteOrLink(): void
    {
        $directory = $this->tempDir();
        $source = $this->write($directory . '/secrets/db.txt', 'hunter2');
        $project = $this->writeProject($directory, self::SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');

        $plan = SecretManager::prepareSecretFiles($project, $data, write: false);

        self::assertSame('hunter2', $this->read($source));
        self::assertFalse(is_link($source));
        self::assertDirectoryDoesNotExist($data);
        self::assertSame(['secret demo_db_password' => $source], $plan->mappings);
    }

    public function testDryRunDoesNotLinkMissingSource(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, self::SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');
        $managed = $this->write($data . '/secrets/demo/db_password', 'hunter2');

        $plan = SecretManager::prepareSecretFiles($project, $data, write: false);

        $source = Paths::resolve($directory . '/secrets/db.txt');
        self::assertFileDoesNotExist($source);
        self::assertFileDoesNotExist($data . '/secrets.json');
        self::assertSame(['secret demo_db_password' => Paths::resolve($managed)], $plan->mappings);
    }

    public function testConflictingSourceAndMappingError(): void
    {
        $directory = $this->tempDir();
        $source = $this->write($directory . '/secrets/db.txt', 'from compose');
        $project = $this->writeProject($directory, self::SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $managed = $this->write($directory . '/mapped-secret', 'from map');
        $this->write($data . '/secrets.json', json_encode([
            'version' => 1,
            'secrets' => ['demo_db_password' => $managed],
        ], JSON_THROW_ON_ERROR));

        try {
            SecretManager::prepareSecretFiles($project, $data);
            self::fail('expected SecretError');
        } catch (SecretError $error) {
            self::assertStringContainsString('exists at both', $error->getMessage());
        }

        self::assertSame('from compose', $this->read($source));
        self::assertSame('from map', $this->read($managed));
    }

    public function testUnknownMapKeysArePreserved(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/secrets/db.txt', 'hunter2');
        $project = $this->writeProject($directory, self::SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $this->write($data . '/secrets.json', json_encode([
            'version' => 1,
            'note' => 'keep',
            'secrets' => [],
        ], JSON_THROW_ON_ERROR));

        SecretManager::prepareSecretFiles($project, $data);

        $loaded = json_decode($this->read($data . '/secrets.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('keep', $loaded['note']);
        self::assertArrayHasKey('demo_db_password', $loaded['secrets']);
    }

    public function testMalformedMapIsRejected(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, self::SECRET_COMPOSE);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $this->write($data . '/secrets.json', '{');

        $this->expectException(SecretError::class);
        $this->expectExceptionMessage('cannot read secrets map');
        SecretManager::prepareSecretFiles($project, $data);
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
