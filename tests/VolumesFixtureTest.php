<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Exception\VolumeError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Paths;
use DockerHandler\Volumes\VolumeManager;
use DockerHandler\Volumes\VolumeStore;

final class VolumesFixtureTest extends TestCase
{
    private function makeProject(string $fixture, ?string $name = 'demo', array $values = []): Project
    {
        $directory = $this->stageFixture('volumes/' . $fixture, null, $values);
        return new Project($directory, $directory . '/compose.yaml', $name);
    }

    private function mapping(Project $project, array $volumes, array $extra = []): string
    {
        $data = Paths::resolve($project->directory . '/data');
        if (!is_dir($data)) {
            mkdir($data, 0777, true);
        }
        $this->write(
            $data . '/' . VolumeStore::MAPPING_FILENAME,
            json_encode(['version' => 1, 'volumes' => $volumes] + $extra, JSON_THROW_ON_ERROR)
        );
        return $data;
    }

    public function testExplicitVolumeNameFixtureUsesNameKey(): void
    {
        $project = $this->makeProject('explicit-volume-name');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(
            Paths::resolve($data . '/volumes/demo/db_data'),
            $plan->mappings['shared-volume']
        );
    }

    public function testExternalVolumeKeyFixtureUsesMappedDirectory(): void
    {
        $project = $this->makeProject('external-volume-key');
        $external = Paths::resolve($project->directory . '/shared-data');
        mkdir($external, 0777, true);
        $data = $this->mapping($project, ['shared' => $external]);

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(['shared' => $external], $plan->mappings);
    }

    public function testExternalVolumeNamedFixtureUsesExplicitName(): void
    {
        $project = $this->makeProject('external-volume-named');
        $external = Paths::resolve($project->directory . '/shared-data');
        mkdir($external, 0777, true);
        $data = $this->mapping($project, ['existing' => $external]);

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(['existing' => $external], $plan->mappings);
    }

    public function testExternalVolumeLegacyNameFixtureUsesLegacyName(): void
    {
        $project = $this->makeProject('external-volume-legacy');
        $external = Paths::resolve($project->directory . '/shared-data');
        mkdir($external, 0777, true);
        $data = $this->mapping($project, ['actual' => $external]);

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(['actual' => $external], $plan->mappings);
    }

    public function testIncludedVolumeFixtureIsMapped(): void
    {
        $project = $this->makeProject('included-volume');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertArrayHasKey('demo_db_data', $plan->mappings);
    }

    public function testInterpolatedVolumeKeyFixtureIsResolved(): void
    {
        $this->setEnv('DB_VOLUME', 'shared');
        $project = $this->makeProject('interpolated-volume-key');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertArrayHasKey('demo_shared', $plan->mappings);
    }

    public function testInterpolatedVolumeNameFixtureIsResolved(): void
    {
        $this->setEnv('DB_VOLUME', 'shared');
        $project = $this->makeProject('interpolated-volume-name');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(
            Paths::resolve($data . '/volumes/demo/db_data'),
            $plan->mappings['shared']
        );
    }

    public function testInvalidVolumeNameFixtureIsRejected(): void
    {
        $project = $this->makeProject('invalid-volume-name');
        $data = Paths::resolve($project->directory . '/data');

        $this->expectException(VolumeError::class);
        $this->expectExceptionMessage('invalid volume name');
        VolumeManager::prepareVolumeLinks($project, $data);
    }

    public function testLocalBindDeviceFixtureUsesDevicePath(): void
    {
        $target = $this->tempDir('volume-bind');
        $project = $this->makeProject('local-bind-device', 'demo', ['TARGET' => $target]);
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame($target, $plan->mappings['demo_cache']);
    }

    public function testLocalBindRelativeDeviceFixtureIsProjectRelative(): void
    {
        $project = $this->makeProject('local-bind-relative-device');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(
            Paths::resolve($project->directory . '/host-data'),
            $plan->mappings['demo_cache']
        );
    }

    public function testLocalBindReadOnlyFixtureWarns(): void
    {
        $target = $this->tempDir('volume-bind-ro');
        $project = $this->makeProject('local-bind-read-only', 'demo', ['TARGET' => $target]);
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertTrue($this->anyContains($plan->warnings, 'read-only is not supported'));
    }

    public function testNfsDriverFixtureWarns(): void
    {
        $project = $this->makeProject('nfs-driver');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertTrue($this->anyContains($plan->warnings, "driver 'nfs' is not supported"));
    }

    public function testUnsupportedDriverOptionsFixtureWarns(): void
    {
        $project = $this->makeProject('unsupported-driver-options');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertTrue($this->anyContains($plan->warnings, 'driver options are not supported'));
    }

    public function testNoVolumesFixtureIsNoOp(): void
    {
        $project = $this->makeProject('no-volumes');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame([], $plan->mappings);
        self::assertDirectoryDoesNotExist($data);
    }

    public function testTmpfsVolumeFixtureUsesSystemTemp(): void
    {
        $name = 'demo-' . bin2hex(random_bytes(4));
        $project = $this->makeProject('tmpfs-volume', $name);
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data);
        $path = $plan->mappings[$name . '_cache'];

        self::assertTrue($this->anyContains($plan->warnings, 'tmpfs is emulated'));
        self::assertStringContainsString('compose-overlay', $path);

        VolumeManager::cleanupTmpfsVolumes($project, $data);
    }

    public function testUnsupportedYamlTagFixtureIsRejected(): void
    {
        $project = $this->makeProject('unsupported-yaml-tag');
        $data = Paths::resolve($project->directory . '/data');

        $this->expectException(\DockerHandler\Exception\VolumeError::class);
        $this->expectExceptionMessage('unsupported YAML tag');
        VolumeManager::prepareVolumeLinks($project, $data);
    }

    public function testExistingUdockerVolumeDataIsMigrated(): void
    {
        $project = $this->makeProject('named-volume');
        $legacy = $project->directory . '/.udocker-compose/volumes/db_data';
        mkdir($legacy, 0777, true);
        $this->write($legacy . '/keep.txt', 'keep me');
        $data = Paths::resolve($project->directory . '/data');

        VolumeManager::prepareVolumeLinks($project, $data);

        self::assertSame(
            'keep me',
            $this->read($data . '/volumes/demo/db_data/keep.txt')
        );
    }

    public function testConflictingVolumeDataIsRefused(): void
    {
        $project = $this->makeProject('named-volume');
        $slot = Paths::resolve($project->directory . '/data/volumes/demo/db_data');
        $custom = Paths::resolve($project->directory . '/custom');
        mkdir($slot, 0777, true);
        mkdir($custom, 0777, true);
        $this->write($slot . '/slot.txt', 'slot');
        $this->write($custom . '/custom.txt', 'custom');
        $data = $this->mapping($project, ['demo_db_data' => $custom]);

        $this->expectException(VolumeError::class);
        $this->expectExceptionMessage('has data in both');
        VolumeManager::prepareVolumeLinks($project, $data);
    }

    public function testDryRunWritesNothing(): void
    {
        $project = $this->makeProject('named-volume');
        $data = Paths::resolve($project->directory . '/data');

        $plan = VolumeManager::prepareVolumeLinks($project, $data, false);

        self::assertNotEmpty($plan->mappings);
        self::assertDirectoryDoesNotExist($data);
        self::assertDirectoryDoesNotExist($project->directory . '/.udocker-compose');
    }

    public function testMalformedMappingFileIsRejected(): void
    {
        $project = $this->makeProject('named-volume');
        $data = Paths::resolve($project->directory . '/data');
        if (!is_dir($data)) {
            mkdir($data, 0777, true);
        }
        $this->write($data . '/volumes.json', '{');

        $this->expectException(VolumeError::class);
        $this->expectExceptionMessage('cannot read volume map');
        VolumeManager::prepareVolumeLinks($project, $data);
    }

    public function testBadMappingEntryIsRejected(): void
    {
        $project = $this->makeProject('named-volume');
        $data = Paths::resolve($project->directory . '/data');
        if (!is_dir($data)) {
            mkdir($data, 0777, true);
        }
        $this->write($data . '/volumes.json', json_encode([
            'version' => 1,
            'volumes' => ['demo_db_data' => 123],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(VolumeError::class);
        $this->expectExceptionMessage('must map to a directory path');
        VolumeManager::prepareVolumeLinks($project, $data);
    }

    public function testUnknownMappingKeysArePreserved(): void
    {
        $project = $this->makeProject('named-volume');
        $data = $this->mapping($project, [], ['note' => 'keep']);

        VolumeManager::prepareVolumeLinks($project, $data);

        $loaded = json_decode($this->read($data . '/volumes.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('keep', $loaded['note']);
        self::assertArrayHasKey('demo_db_data', $loaded['volumes']);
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
