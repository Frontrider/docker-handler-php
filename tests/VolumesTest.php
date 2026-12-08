<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Exception\VolumeError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Paths;
use DockerHandler\Volumes\VolumeManager;
use DockerHandler\Volumes\VolumeStore;

final class VolumesTest extends TestCase
{
    private const LOCAL_COMPOSE = <<<'YAML'
services:
  db:
    image: postgres
    volumes:
      - db_data:/var/lib/postgresql/data
volumes:
  db_data:
YAML;

    private function writeProject(string $directory, string $compose = self::LOCAL_COMPOSE, string $name = 'demo'): Project
    {
        $file = $this->write($directory . '/compose.yaml', $compose);
        return new Project(Paths::resolve($directory), $file, $name);
    }

    public function testLocalVolumeGoesUnderDataVolumes(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        $volumePath = Paths::resolve($data . '/volumes/demo/db_data');
        self::assertSame(['demo_db_data' => $volumePath], $plan->mappings);
        self::assertDirectoryExists($volumePath);

        $link = $directory . '/.udocker-compose/volumes';
        self::assertTrue(is_link($link));
        self::assertSame(Paths::resolve($data . '/volumes/demo'), Paths::resolve($link));
        self::assertSame($volumePath, Paths::resolve($link . '/db_data'));

        $mapping = json_decode($this->read($data . '/volumes.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['version' => 1, 'volumes' => ['demo_db_data' => $volumePath]], $mapping);
    }

    public function testVolumeDeclaredInIncludedFileIsMapped(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/base.yml', <<<'YAML'
services:
  db:
    image: postgres
    volumes:
      - db_data:/var/lib/postgresql/data
volumes:
  db_data:
YAML);
        $project = $this->writeProject($directory, "include:\n  - base.yml\nservices: {}\n");
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(
            ['demo_db_data' => Paths::resolve($data . '/volumes/demo/db_data')],
            $plan->mappings
        );
    }

    public function testComposeFileIsNeverModified(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);

        VolumeManager::prepareVolumeLinks($project, Paths::resolve($directory . '/data'));

        self::assertSame(self::LOCAL_COMPOSE, $this->read($project->composeFile));
        $files = array_values(array_filter(
            array_map('basename', scandir($directory) ?: []),
            static fn (string $name): bool => is_file($directory . '/' . $name)
        ));
        sort($files);
        self::assertSame(['compose.yaml'], $files);
    }

    public function testSecondRunIsStable(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $data = Paths::resolve($directory . '/data');

        $first = VolumeManager::prepareVolumeLinks($project, $data);
        $second = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame($first->mappings, $second->mappings);
        self::assertFileExists($data . '/volumes.json');
        self::assertTrue(is_link($directory . '/.udocker-compose/volumes'));
    }

    public function testNoVolumesIsANoOp(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, "services:\n  web:\n    image: nginx\n");
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame([], $plan->mappings);
        self::assertDirectoryDoesNotExist($data);
        self::assertDirectoryDoesNotExist($directory . '/.udocker-compose');
    }

    public function testExistingMappingIsUsed(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $custom = Paths::resolve($directory . '/custom');
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['demo_db_data' => $custom],
        ], JSON_THROW_ON_ERROR));

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        $slot = $data . '/volumes/demo/db_data';
        self::assertSame(['demo_db_data' => $custom], $plan->mappings);
        self::assertTrue(is_link($slot));
        self::assertSame($custom, Paths::resolve($slot));
        self::assertDirectoryExists($custom);
        $loaded = json_decode($this->read($data . '/volumes.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($custom, $loaded['volumes']['demo_db_data']);
    }

    public function testRelativeMappingIsResolvedAgainstDataFolder(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['demo_db_data' => 'storage/db'],
        ], JSON_THROW_ON_ERROR));

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(Paths::resolve($data . '/storage/db'), $plan->mappings['demo_db_data']);
    }

    public function testVolumeNameKeyIsUsed(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  db_data:
    name: shared-volume
YAML);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertArrayHasKey('shared-volume', $plan->mappings);
        self::assertSame(Paths::resolve($data . '/volumes/demo/db_data'), $plan->mappings['shared-volume']);
    }

    public function testNonLocalDriverWarnsButIsStoredLocally(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  cache:
    image: redis
volumes:
  cache:
    driver: nfs
YAML);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertTrue($this->anyContains($plan->warnings, "driver 'nfs' is not supported"));
        self::assertDirectoryExists($plan->mappings['demo_cache']);
    }

    public function testExternalVolumeRequiresAMapping(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  shared:
    external: true
    name: existing
YAML);
        $data = Paths::resolve($directory . '/data');

        try {
            VolumeManager::prepareVolumeLinks($project, $data);
            self::fail('expected VolumeError');
        } catch (VolumeError $error) {
            self::assertStringContainsString('has no entry', $error->getMessage());
            self::assertStringContainsString('"existing"', $error->getMessage());
            self::assertStringContainsString($data . '/volumes.json', $error->getMessage());
            self::assertDirectoryDoesNotExist($data);
        }
    }

    public function testExternalVolumeUsesMapping(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  shared:
    external: true
    name: existing
YAML);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $external = Paths::resolve($directory . '/shared-data');
        mkdir($external, 0777, true);
        $this->write($external . '/keep.txt', 'keep me');
        $document = ['version' => 1, 'volumes' => ['existing' => $external]];
        $this->write($data . '/volumes.json', json_encode($document, JSON_THROW_ON_ERROR));

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        $slot = $data . '/volumes/demo/shared';
        self::assertSame(['existing' => $external], $plan->mappings);
        self::assertTrue(is_link($slot));
        self::assertSame($external, Paths::resolve($slot));
        self::assertSame('keep me', $this->read($slot . '/keep.txt'));
        self::assertSame($document, json_decode($this->read($data . '/volumes.json'), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testExternalVolumeTargetMustExist(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  shared:
    external: true
    name: existing
YAML);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $missing = Paths::resolve($directory . '/missing');
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['existing' => $missing],
        ], JSON_THROW_ON_ERROR));

        foreach ([true, false] as $write) {
            try {
                VolumeManager::prepareVolumeLinks($project, $data, $write);
                self::fail('expected VolumeError');
            } catch (VolumeError $error) {
                self::assertStringContainsString('not an existing directory', $error->getMessage());
            }
        }
    }

    public function testExternalVolumeCannotUseManagedTree(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  shared:
    external: true
    name: existing
YAML);
        $data = Paths::resolve($directory . '/data');
        $managed = $data . '/volumes/demo/shared';
        mkdir($managed, 0777, true);
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['existing' => Paths::resolve($managed)],
        ], JSON_THROW_ON_ERROR));

        try {
            VolumeManager::prepareVolumeLinks($project, $data);
            self::fail('expected VolumeError');
        } catch (VolumeError $error) {
            self::assertStringContainsString('must map outside', $error->getMessage());
            self::assertStringContainsString('choose another directory', $error->getMessage());
        }
    }

    public function testTmpfsVolumeIsEmulatedAndCleanedUp(): void
    {
        $directory = $this->tempDir();
        $name = 'demo-' . bin2hex(random_bytes(4));
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: busybox
volumes:
  scratch:
    driver: local
    driver_opts:
      type: tmpfs
      device: tmpfs
YAML, $name);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);
        $path = $plan->mappings[$name . '_scratch'];
        self::assertDirectoryExists($path);
        self::assertTrue($this->anyContains($plan->warnings, 'tmpfs is emulated'));

        $warnings = VolumeManager::cleanupTmpfsVolumes($project, $data);

        self::assertSame([], $warnings);
        self::assertDirectoryDoesNotExist($path);
    }

    public function testDryRunWritesNothing(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data, false);

        self::assertSame(
            ['demo_db_data' => Paths::resolve($data . '/volumes/demo/db_data')],
            $plan->mappings
        );
        self::assertDirectoryDoesNotExist($data);
        self::assertDirectoryDoesNotExist($directory . '/.udocker-compose');
    }

    public function testExternalVolumeWithoutNameUsesVolumeKey(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  shared:
    external: true
YAML);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $external = Paths::resolve($directory . '/shared-data');
        mkdir($external, 0777, true);
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['shared' => $external],
        ], JSON_THROW_ON_ERROR));

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        $slot = $data . '/volumes/demo/shared';
        self::assertSame(['shared' => $external], $plan->mappings);
        self::assertTrue(is_link($slot));
        self::assertSame($external, Paths::resolve($slot));
    }

    public function testExternalVolumeLegacyNameForm(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  shared:
    external:
      name: actual
YAML);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $external = Paths::resolve($directory . '/shared-data');
        mkdir($external, 0777, true);
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['actual' => $external],
        ], JSON_THROW_ON_ERROR));

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(['actual' => $external], $plan->mappings);
    }

    public function testExternalVolumeTargetMustBeADirectory(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  shared:
    external: true
    name: existing
YAML);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $target = $directory . '/not-a-directory';
        $this->write($target, 'file');
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['existing' => $target],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(VolumeError::class);
        $this->expectExceptionMessage('not an existing directory');
        VolumeManager::prepareVolumeLinks($project, $data);
    }

    public function testExternalVolumeDoesNotOverwriteExistingSlotData(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  shared:
    external: true
    name: existing
YAML);
        $data = Paths::resolve($directory . '/data');
        $slot = $data . '/volumes/demo/shared';
        mkdir($slot, 0777, true);
        $this->write($slot . '/old.txt', 'old');
        $external = Paths::resolve($directory . '/shared-data');
        mkdir($external, 0777, true);
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['existing' => $external],
        ], JSON_THROW_ON_ERROR));

        try {
            VolumeManager::prepareVolumeLinks($project, $data);
            self::fail('expected VolumeError');
        } catch (VolumeError $error) {
            self::assertStringContainsString('already exists', $error->getMessage());
        }
        self::assertSame('old', $this->read($slot . '/old.txt'));
    }

    public function testLocalBindDriverOptsUsesDevicePath(): void
    {
        $directory = $this->tempDir();
        $target = Paths::resolve($directory . '/host-data');
        mkdir($target, 0777, true);
        $project = $this->writeProject($directory, <<<YAML
services:
  cache:
    image: redis
volumes:
  cache:
    driver: local
    driver_opts:
      type: none
      o: bind
      device: {$target}
YAML);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        $slot = $data . '/volumes/demo/cache';
        self::assertSame(['demo_cache' => $target], $plan->mappings);
        self::assertTrue(is_link($slot));
        self::assertSame($target, Paths::resolve($slot));
        $loaded = json_decode($this->read($data . '/volumes.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($target, $loaded['volumes']['demo_cache']);
    }

    public function testLocalBindRelativeDeviceIsProjectRelative(): void
    {
        $directory = $this->tempDir();
        $target = Paths::resolve($directory . '/host-data');
        mkdir($target, 0777, true);
        $project = $this->writeProject($directory, <<<'YAML'
services:
  cache:
    image: redis
volumes:
  cache:
    driver: local
    driver_opts:
      type: none
      o: bind
      device: ./host-data
YAML);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(['demo_cache' => $target], $plan->mappings);
    }

    public function testLocalBindReadOnlyWarns(): void
    {
        $directory = $this->tempDir();
        $target = Paths::resolve($directory . '/host-data');
        mkdir($target, 0777, true);
        $project = $this->writeProject($directory, <<<YAML
services:
  cache:
    image: redis
volumes:
  cache:
    driver: local
    driver_opts:
      type: none
      o: rbind,ro
      device: {$target}
YAML);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(['demo_cache' => $target], $plan->mappings);
        self::assertTrue($this->anyContains($plan->warnings, 'read-only is not supported'));
    }

    public function testMappingFileOverridesComposeBindPath(): void
    {
        $directory = $this->tempDir();
        $device = Paths::resolve($directory . '/host-data');
        mkdir($device, 0777, true);
        $mapped = Paths::resolve($directory . '/mapped');
        $project = $this->writeProject($directory, <<<YAML
services:
  cache:
    image: redis
volumes:
  cache:
    driver: local
    driver_opts:
      type: none
      o: bind
      device: {$device}
YAML);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['demo_cache' => $mapped],
        ], JSON_THROW_ON_ERROR));

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        $slot = $data . '/volumes/demo/cache';
        self::assertSame(['demo_cache' => $mapped], $plan->mappings);
        self::assertTrue(is_link($slot));
        self::assertSame($mapped, Paths::resolve($slot));
        self::assertDirectoryExists($mapped);
        self::assertTrue($this->anyContains($plan->warnings, 'ignored'));
    }

    public function testUnsupportedLocalDriverOptionsWarn(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  cache:
    image: redis
volumes:
  cache:
    driver: local
    driver_opts:
      type: nfs
      o: addr=10.0.0.1,rw
      device: :/export
YAML);
        $data = Paths::resolve($directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertTrue($this->anyContains($plan->warnings, 'driver options are not supported'));
        self::assertDirectoryExists($plan->mappings['demo_cache']);
    }

    public function testTmpfsDriverUsesSystemTemp(): void
    {
        $directory = $this->tempDir();
        $name = 'demo-' . bin2hex(random_bytes(4));
        $project = $this->writeProject($directory, <<<'YAML'
services:
  cache:
    image: redis
    volumes:
      - cache:/cache
volumes:
  cache:
    driver: local
    driver_opts:
      type: tmpfs
      device: tmpfs
      o: size=64m
YAML, $name);
        $data = Paths::resolve($directory . '/data');
        $tempRoot = Paths::resolve(sys_get_temp_dir() . '/compose-overlay');
        $path = Paths::resolve($tempRoot . '/' . $name . '/cache');

        try {
            $plan = VolumeManager::prepareVolumeLinks($project, $data);

            $slot = $data . '/volumes/' . $name . '/cache';
            self::assertSame([$name . '_cache' => $path], $plan->mappings);
            self::assertTrue(is_link($slot));
            self::assertSame($path, Paths::resolve($slot));
            self::assertDirectoryExists($path);
            self::assertTrue($this->anyContains($plan->warnings, 'tmpfs is emulated'));
            self::assertFalse($this->anyContains($plan->warnings, 'driver options are not supported'));
        } finally {
            self::makeWritable($path);
            self::removeTree($path);
            self::removeTree($directory);
        }
    }

    public function testTmpfsCleanupDeletesDataAndUnlinks(): void
    {
        $directory = $this->tempDir();
        $name = 'demo-' . bin2hex(random_bytes(4));
        $project = $this->writeProject($directory, <<<'YAML'
services:
  cache:
    image: redis
    volumes:
      - cache:/cache
volumes:
  cache:
    driver: local
    driver_opts:
      type: tmpfs
      device: tmpfs
      o: size=64m
YAML, $name);
        $data = Paths::resolve($directory . '/data');
        $path = Paths::resolve(sys_get_temp_dir() . '/compose-overlay/' . $name . '/cache');

        try {
            VolumeManager::prepareVolumeLinks($project, $data);
            $slot = $data . '/volumes/' . $name . '/cache';
            self::assertDirectoryExists($path);
            self::assertTrue(is_link($slot));

            $warnings = VolumeManager::cleanupTmpfsVolumes($project, $data);

            self::assertSame([], $warnings);
            self::assertDirectoryDoesNotExist($path);
            self::assertFalse(file_exists($slot));
            self::assertFalse(is_link($slot));
            self::assertFileExists($data . '/volumes.json');
        } finally {
            self::removeTree($directory);
        }
    }

    public function testTmpfsCleanupUnlinksCustomMappingWithoutDeleting(): void
    {
        $directory = $this->tempDir();
        $name = 'demo-' . bin2hex(random_bytes(4));
        $project = $this->writeProject($directory, <<<'YAML'
services:
  cache:
    image: redis
    volumes:
      - cache:/cache
volumes:
  cache:
    driver: local
    driver_opts:
      type: tmpfs
      device: tmpfs
      o: size=64m
YAML, $name);
        $data = Paths::resolve($directory . '/data');
        mkdir($data, 0777, true);
        $custom = Paths::resolve($directory . '/custom-tmpfs');
        mkdir($custom, 0777, true);
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => [$name . '_cache' => $custom],
        ], JSON_THROW_ON_ERROR));

        VolumeManager::prepareVolumeLinks($project, $data);
        $slot = $data . '/volumes/' . $name . '/cache';
        self::assertTrue(is_link($slot));

        $warnings = VolumeManager::cleanupTmpfsVolumes($project, $data);

        self::assertDirectoryExists($custom);
        self::assertFalse(file_exists($slot));
        self::assertFalse(is_link($slot));
        self::assertTrue($this->anyContains($warnings, 'outside'));
    }

    public function testTmpfsCleanupOrphansUndeletableData(): void
    {
        $directory = $this->tempDir();
        $name = 'demo-' . bin2hex(random_bytes(4));
        $project = $this->writeProject($directory, <<<'YAML'
services:
  cache:
    image: redis
    volumes:
      - cache:/cache
volumes:
  cache:
    driver: local
    driver_opts:
      type: tmpfs
      device: tmpfs
      o: size=64m
YAML, $name);
        $data = Paths::resolve($directory . '/data');
        $path = Paths::resolve(sys_get_temp_dir() . '/compose-overlay/' . $name . '/cache');
        $slot = $data . '/volumes/' . $name . '/cache';
        $locked = $path . '/locked';

        try {
            VolumeManager::prepareVolumeLinks($project, $data);
            mkdir($locked, 0777, true);
            $this->write($locked . '/sentinel', 'old');
            chmod($locked, 0555);

            $warnings = VolumeManager::cleanupTmpfsVolumes($project, $data);

            self::assertDirectoryDoesNotExist($path);
            self::assertFalse(file_exists($slot));
            self::assertFalse(is_link($slot));
            $orphans = glob(dirname($path) . '/.cache.stale-*') ?: [];
            self::assertCount(1, $orphans);
            self::assertSame('old', $this->read($orphans[0] . '/locked/sentinel'));
            self::assertTrue($this->anyContains($warnings, 'moved it'));

            VolumeManager::prepareVolumeLinks($project, $data);

            self::assertDirectoryExists($path);
            self::assertFileDoesNotExist($path . '/locked/sentinel');
            self::assertTrue(is_link($slot));
        } finally {
            self::makeWritable(dirname($path));
            self::removeTree(dirname($path));
            self::removeTree($directory);
        }
    }

    public function testTmpfsCleanupUsesFreshPathWhenOrphanFails(): void
    {
        $directory = $this->tempDir();
        $name = 'demo-' . bin2hex(random_bytes(4));
        $project = $this->writeProject($directory, <<<'YAML'
services:
  cache:
    image: redis
    volumes:
      - cache:/cache
volumes:
  cache:
    driver: local
    driver_opts:
      type: tmpfs
      device: tmpfs
      o: size=64m
YAML, $name);
        $data = Paths::resolve($directory . '/data');
        $path = Paths::resolve(sys_get_temp_dir() . '/compose-overlay/' . $name . '/cache');
        $slot = $data . '/volumes/' . $name . '/cache';
        $parent = dirname($path);

        try {
            VolumeManager::prepareVolumeLinks($project, $data);
            $this->write($path . '/sentinel', 'old');
            chmod($path, 0555);
            chmod($parent, 0555);

            $warnings = VolumeManager::cleanupTmpfsVolumes($project, $data);
            chmod($path, 0777);
            chmod($parent, 0777);

            self::assertDirectoryExists($path);
            self::assertSame('old', $this->read($path . '/sentinel'));
            self::assertFalse(file_exists($slot));
            $loaded = json_decode($this->read($data . '/volumes.json'), true, 512, JSON_THROW_ON_ERROR);
            $fresh = Paths::resolve($loaded['volumes'][$name . '_cache']);
            self::assertNotSame($path, $fresh);
            self::assertStringStartsWith(Paths::resolve(sys_get_temp_dir() . '/compose-overlay') . '/', $fresh);
            self::assertTrue($this->anyContains($warnings, 'next start will use'));

            VolumeManager::prepareVolumeLinks($project, $data);

            self::assertDirectoryExists($fresh);
            self::assertFileDoesNotExist($fresh . '/sentinel');
            self::assertTrue(is_link($slot));
            self::assertSame($fresh, Paths::resolve($slot));
        } finally {
            self::makeWritable($parent);
            self::removeTree($parent);
            self::removeTree($directory);
        }
    }

    public function testExistingUdockerVolumesAreMigrated(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $old = $directory . '/.udocker-compose/volumes/db_data';
        mkdir($old, 0777, true);
        $this->write($old . '/data.txt', 'keep me');
        $data = Paths::resolve($directory . '/data');

        VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame('keep me', $this->read($data . '/volumes/demo/db_data/data.txt'));
        $link = $directory . '/.udocker-compose/volumes';
        self::assertTrue(is_link($link));
        self::assertSame(Paths::resolve($data . '/volumes/demo'), Paths::resolve($link));
    }

    public function testVolumeDataIsMovedToANewMapping(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $data = Paths::resolve($directory . '/data');
        VolumeManager::prepareVolumeLinks($project, $data);

        $old = $data . '/volumes/demo/db_data';
        $this->write($old . '/data.txt', 'keep me');
        $moved = Paths::resolve($directory . '/moved');
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['demo_db_data' => $moved],
        ], JSON_THROW_ON_ERROR));

        VolumeManager::prepareVolumeLinks($project, $data);

        $slot = $data . '/volumes/demo/db_data';
        self::assertTrue(is_link($slot));
        self::assertSame($moved, Paths::resolve($slot));
        self::assertSame('keep me', $this->read($moved . '/data.txt'));
    }

    public function testConflictingVolumeDataIsRefused(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $data = Paths::resolve($directory . '/data');
        VolumeManager::prepareVolumeLinks($project, $data);

        $slot = $data . '/volumes/demo/db_data';
        $this->write($slot . '/old.txt', 'old');
        $custom = Paths::resolve($directory . '/custom');
        mkdir($custom, 0777, true);
        $this->write($custom . '/new.txt', 'new');
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['demo_db_data' => $custom],
        ], JSON_THROW_ON_ERROR));

        try {
            VolumeManager::prepareVolumeLinks($project, $data);
            self::fail('expected VolumeError');
        } catch (VolumeError $error) {
            self::assertStringContainsString('both', $error->getMessage());
        }

        self::assertSame('old', $this->read($slot . '/old.txt'));
        self::assertSame('new', $this->read($custom . '/new.txt'));
    }

    public function testProjectNameIsNormalizedFromDirectory(): void
    {
        $directory = $this->tempDir() . '/My App';
        mkdir($directory, 0777, true);
        $compose = $this->write($directory . '/compose.yaml', self::LOCAL_COMPOSE);
        $project = new Project(Paths::resolve($directory), $compose);
        $data = Paths::resolve($this->tempDir() . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(
            ['myapp_db_data' => Paths::resolve($data . '/volumes/myapp/db_data')],
            $plan->mappings
        );
    }

    public function testInterpolatedVolumeNameIsResolved(): void
    {
        $previous = getenv('DB_VOLUME');
        putenv('DB_VOLUME=shared-volume');
        try {
            $directory = $this->tempDir();
            $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  db_data:
    name: ${DB_VOLUME}
YAML);
            $data = Paths::resolve($directory . '/data');

            $plan = VolumeManager::prepareVolumeLinks($project, $data);

            self::assertSame(
                ['shared-volume' => Paths::resolve($data . '/volumes/demo/db_data')],
                $plan->mappings
            );
        } finally {
            $previous === false ? putenv('DB_VOLUME') : putenv('DB_VOLUME=' . $previous);
        }
    }

    public function testInterpolatedVolumeKeyIsResolved(): void
    {
        $previous = getenv('DB_VOLUME');
        putenv('DB_VOLUME=dbdata');
        try {
            $directory = $this->tempDir();
            $project = $this->writeProject($directory, <<<'YAML'
services:
  db:
    image: postgres
volumes:
  "${DB_VOLUME}": {}
YAML);
            $data = Paths::resolve($directory . '/data');

            $plan = VolumeManager::prepareVolumeLinks($project, $data);

            self::assertSame(
                ['demo_dbdata' => Paths::resolve($data . '/volumes/demo/dbdata')],
                $plan->mappings
            );
        } finally {
            $previous === false ? putenv('DB_VOLUME') : putenv('DB_VOLUME=' . $previous);
        }
    }

    public function testSlotAndDataPathAreTheSameDirectory(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory);
        $data = Paths::resolve($directory . '/data');

        VolumeManager::prepareVolumeLinks($project, $data);

        $slot = $data . '/volumes/demo/db_data';
        $viaLink = $directory . '/.udocker-compose/volumes/db_data';
        self::assertSame(realpath($slot), realpath($viaLink));
    }

    private static function makeWritable(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        @chmod($path, 0777);
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::makeWritable($path . '/' . $entry);
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($path . '/' . $entry);
        }
        @rmdir($path);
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
