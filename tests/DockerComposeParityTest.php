<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Exception\ProjectError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Compare our merged compose model with `docker compose config`.
 *
 * The whole class is skipped when docker compose is not installed. When it is
 * available these tests are the source of truth for merge/parity behavior.
 */
final class DockerComposeParityTest extends TestCase
{
    private const FIELDS = [
        'scalars' => ['image', 'user', 'command'],
        'same_file' => ['image', 'environment', 'cap_add', 'command'],
        'environment-mapping' => ['environment'],
        'environment-list' => ['environment'],
        'labels-mapping' => ['labels'],
        'sequences-dedupe' => ['cap_add'],
        'dns-dedupe' => ['dns'],
        'ports' => ['ports'],
        'ports-unique' => ['ports'],
        'volumes-by-target' => ['volumes'],
        'devices-by-target' => ['devices'],
        'healthcheck' => ['healthcheck'],
        'healthcheck-disable' => ['healthcheck'],
        'build-merge' => ['build'],
        'deploy-merge' => ['deploy'],
        'deploy-policies' => ['deploy'],
        'logging-merge' => ['logging'],
        'logging-merge-same-driver' => ['logging'],
        'logging-merge-no-base-driver' => ['logging'],
        'mapping-extra' => ['labels', 'annotations', 'storage_opt', 'ulimits'],
        'sequence-extra' => ['cap_drop', 'device_cgroup_rules', 'expose', 'external_links', 'security_opt'],
        'list-extra' => ['dns_search', 'tmpfs'],
        'replace-mappings' => ['depends_on', 'networks'],
        'extra-hosts' => ['extra_hosts'],
        'sysctls' => ['sysctls'],
        'configs-target' => ['configs'],
        'secrets-target' => ['secrets'],
        'blkio-keyed' => ['blkio_config'],
        'merge-tags' => ['ports', 'environment', 'dns'],
        'file-base' => ['image', 'user'],
        'path-fields' => ['build', 'develop'],
        'cross_file' => ['volumes'],
    ];

    private const MULTI_FILE_FIELDS = [
        ['app', 'environment'],
        ['app', 'command'],
        ['app', 'logging'],
        ['app', 'volumes'],
        ['app', 'ports'],
        ['override_only', 'image'],
    ];

    /** @var array<string, bool> */
    private static array $available = [];

    /** @var array<string, array<string, mixed>> */
    private static array $dockerCache = [];

    /** @var array<string, array<string, mixed>> */
    private static array $ourCache = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::dockerComposeAvailable()) {
            $this->markTestSkipped('docker compose is not available');
        }
    }

    public static function fixtureNames(): array
    {
        $cases = [];
        foreach (array_keys(self::FIELDS) as $name) {
            $cases[$name] = [$name];
        }
        return $cases;
    }

    public static function fieldCases(): array
    {
        $cases = [];
        foreach (self::FIELDS as $name => $fields) {
            foreach ($fields as $field) {
                $cases["{$name}: {$field}"] = [$name, $field];
            }
        }
        return $cases;
    }

    public static function invalidCases(): array
    {
        return [
            'extends cycle' => ['cycle', 'extends cycle'],
            'undefined volume' => ['undefined-volume', 'undefined volume'],
        ];
    }

    public static function multiFileCases(): array
    {
        $cases = [];
        foreach (self::MULTI_FILE_FIELDS as [$service, $field]) {
            $cases["{$service}: {$field}"] = [$service, $field];
        }
        return $cases;
    }

    #[DataProvider('fixtureNames')]
    #[TestDox('Docker Compose config service set matches fixture')]
    public function testExtendsServiceSetsMatchDockerComposeConfig(string $name): void
    {
        $docker = self::dockerFixture($name);
        $ours = self::ourFixture($name);

        $dockerServices = array_keys($docker['services'] ?? []);
        $ourServices = array_keys($ours['services'] ?? []);
        sort($dockerServices, SORT_STRING);
        sort($ourServices, SORT_STRING);

        self::assertSame($dockerServices, $ourServices, $name);
    }

    #[DataProvider('fieldCases')]
    #[TestDox('Docker Compose config field matches fixture')]
    public function testExtendsFieldMatchesDockerComposeConfig(string $name, string $field): void
    {
        $directory = __DIR__ . '/compose/extends/' . $name;
        $dockerService = self::dockerFixture($name)['services']['app'] ?? [];
        $ourService = self::ourFixture($name)['services']['app'] ?? [];

        if (!array_key_exists($field, $ourService)) {
            self::assertArrayNotHasKey(
                $field,
                $dockerService,
                "{$name}: docker compose has {$field}, local model does not"
            );
            return;
        }

        $dockerValue = $dockerService[$field] ?? null;
        if ($field !== 'blkio_config' && $field !== 'logging') {
            $dockerValue = Parity::filterLike($dockerValue, $ourService[$field]);
        }

        self::assertSame(
            Parity::sortMaps(Parity::canonical($field, $ourService[$field], $directory)),
            Parity::sortMaps(Parity::canonical($field, $dockerValue, $directory)),
            "{$name}: parity mismatch for {$field}\n"
            . 'local=' . json_encode($ourService[$field], JSON_PRETTY_PRINT) . "\n"
            . 'docker=' . json_encode($dockerService[$field] ?? null, JSON_PRETTY_PRINT)
        );
    }

    #[DataProvider('invalidCases')]
    #[TestDox('Invalid fixture fails in both implementations')]
    public function testInvalidFixtureFailsInBothImplementations(string $name, string $message): void
    {
        $directory = __DIR__ . '/compose/extends/' . $name;

        try {
            self::ourFixture($name);
            self::fail("{$name}: local model accepted an invalid fixture");
        } catch (ProjectError $error) {
            self::assertStringContainsString($message, $error->getMessage(), $name);
        }

        try {
            Parity::dockerConfig($directory);
            self::fail("{$name}: docker compose config accepted an invalid fixture");
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }
    }

    #[TestDox('Multi-file service set matches Docker Compose config')]
    public function testMultiFileServiceSetsMatch(): void
    {
        $directory = __DIR__ . '/compose/multi-file';
        $docker = Parity::dockerConfig($directory, ['compose.yaml', 'override.yaml']);

        $project = new Project(
            directory: $directory,
            composeFile: $directory . '/compose.yaml',
            projectName: 'multi-file',
            composeFiles: [$directory . '/compose.yaml', $directory . '/override.yaml'],
        );
        $ours = ProjectResolver::loadComposeDocument($project);

        $dockerServices = array_keys($docker['services'] ?? []);
        $ourServices = array_keys($ours['services'] ?? []);
        sort($dockerServices, SORT_STRING);
        sort($ourServices, SORT_STRING);

        self::assertSame($dockerServices, $ourServices);
    }

    #[DataProvider('multiFileCases')]
    #[TestDox('Multi-file merge field matches Docker Compose config')]
    public function testMultiFileMergeMatchesDocker(string $service, string $field): void
    {
        $directory = __DIR__ . '/compose/multi-file';
        $docker = Parity::dockerConfig($directory, ['compose.yaml', 'override.yaml']);

        $project = new Project(
            directory: $directory,
            composeFile: $directory . '/compose.yaml',
            projectName: 'multi-file',
            composeFiles: [$directory . '/compose.yaml', $directory . '/override.yaml'],
        );
        $ours = ProjectResolver::loadComposeDocument($project);

        $dockerValue = $docker['services'][$service][$field] ?? null;
        if ($field !== 'logging') {
            $dockerValue = Parity::filterLike($dockerValue, $ours['services'][$service][$field]);
        }

        self::assertSame(
            Parity::sortMaps(Parity::canonical($field, $ours['services'][$service][$field], $directory)),
            Parity::sortMaps(Parity::canonical($field, $dockerValue, $directory)),
            "multi-file: parity mismatch for {$service}.{$field}\n"
            . 'local=' . json_encode($ours['services'][$service][$field], JSON_PRETTY_PRINT) . "\n"
            . 'docker=' . json_encode($docker['services'][$service][$field] ?? null, JSON_PRETTY_PRINT)
        );
    }

    private static function dockerComposeAvailable(): bool
    {
        $key = 'docker-compose';
        if (array_key_exists($key, self::$available)) {
            return self::$available[$key];
        }
        try {
            $result = Process::run(['docker', 'compose', 'version'], null, null, true, 15.0);
            return self::$available[$key] = $result->exitCode === 0;
        } catch (\Throwable) {
            return self::$available[$key] = false;
        }
    }

    private static function dockerFixture(string $name): array
    {
        if (!array_key_exists($name, self::$dockerCache)) {
            self::$dockerCache[$name] = Parity::dockerConfig(
                __DIR__ . '/compose/extends/' . $name
            );
        }
        return self::$dockerCache[$name];
    }

    private static function ourFixture(string $name): array
    {
        if (!array_key_exists($name, self::$ourCache)) {
            $directory = __DIR__ . '/compose/extends/' . $name;
            $project = new Project(
                directory: $directory,
                composeFile: $directory . '/compose.yaml',
                projectName: 'demo',
            );
            self::$ourCache[$name] = ProjectResolver::loadComposeDocument($project);
        }
        return self::$ourCache[$name];
    }
}
