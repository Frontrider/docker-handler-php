<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\ComposeConfig;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Port of upstream tests/test_all_features_docker_parity.py.
 */
final class AllFeaturesParityTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/integration/all-features';

    private const CASES = [
        ['command', 'command'],
        ['entrypoint', 'entrypoint'],
        ['environment', 'environment'],
        ['environment_list', 'environment'],
        ['dotenv', 'command'],
        ['dotenv', 'environment'],
        ['working_dir', 'working_dir'],
        ['user', 'user'],
        ['hostname', 'hostname'],
        ['extra_hosts', 'extra_hosts'],
        ['external_links', 'external_links'],
        ['depends_second', 'depends_on'],
        ['bind', 'volumes'],
        ['named', 'volumes'],
        ['named_container', 'container_name'],
        ['secret', 'secrets'],
        ['config', 'configs'],
        ['network_server', 'ports'],
        ['network_client', 'command'],
        ['resolver', 'dns'],
        ['resolver', 'dns_search'],
        ['resolver', 'dns_opt'],
        ['ulimits', 'ulimits'],
        ['logging', 'logging'],
        ['tmpfs_service', 'tmpfs'],
        ['anonymous', 'volumes'],
        ['local_tmpfs', 'volumes'],
        ['local_bind', 'volumes'],
        ['completed_after', 'depends_on'],
        ['health_source', 'healthcheck'],
        ['health_dep', 'depends_on'],
        ['restart', 'restart'],
        ['stop', 'stop_signal'],
        ['stop', 'stop_grace_period'],
        ['extends_app', 'environment'],
        ['extends_app', 'command'],
        ['profile_extra', 'profiles'],
        ['included', 'command'],
    ];

    /** @var array<string, bool> */
    private static array $available = [];

    /** @var array{0: array<string, mixed>, 1: array<string, mixed>, 2: ComposeConfig}|null */
    private static ?array $configs = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::dockerComposeAvailable()) {
            $this->markTestSkipped('docker compose is not available');
        }
        putenv('HTTP_PORT=18080');
        putenv('COMPOSE_PROFILES=extra');
    }

    public static function featureCases(): array
    {
        $cases = [];
        foreach (self::CASES as [$service, $field]) {
            $cases["{$service}: {$field}"] = [$service, $field];
        }
        return $cases;
    }

    #[TestDox('all-features service set matches Docker Compose config')]
    public function testServiceSetsMatch(): void
    {
        [$docker, $ours] = $this->configs();
        $dockerServices = array_keys($docker['services'] ?? []);
        $ourServices = array_keys($ours['services'] ?? []);
        sort($dockerServices, SORT_STRING);
        sort($ourServices, SORT_STRING);

        self::assertSame($dockerServices, $ourServices);
    }

    #[DataProvider('featureCases')]
    #[TestDox('all-features field matches Docker Compose config')]
    public function testFeatureMatchesDockerComposeConfig(string $service, string $field): void
    {
        [$docker, $ours] = $this->configs();
        $dockerService = $docker['services'][$service] ?? [];
        $ourService = $ours['services'][$service] ?? [];

        self::assertArrayHasKey($field, $ourService, "{$service}.{$field} missing locally");

        $dockerValue = $dockerService[$field] ?? null;
        if ($field !== 'logging') {
            $dockerValue = Parity::filterLike($dockerValue, $ourService[$field]);
        }

        self::assertSame(
            Parity::sortMaps(Parity::canonical($field, $ourService[$field], self::FIXTURE)),
            Parity::sortMaps(Parity::canonical($field, $dockerValue, self::FIXTURE)),
            "all-features parity mismatch for {$service}.{$field}\n"
            . 'local=' . json_encode($ourService[$field], JSON_PRETTY_PRINT) . "\n"
            . 'docker=' . json_encode($dockerService[$field] ?? null, JSON_PRETTY_PRINT)
        );
    }

    public function testEnvFileEnvironmentMatchesDocker(): void
    {
        [$docker, , $engine] = $this->configs();

        self::assertSame(
            'from-file',
            $engine->services['env_file']['environment']['FROM_FILE']
        );
        self::assertSame(
            'from-file',
            $docker['services']['env_file']['environment']['FROM_FILE']
        );
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: ComposeConfig}
     */
    private function configs(): array
    {
        if (self::$configs !== null) {
            return self::$configs;
        }

        $docker = Parity::dockerConfig(
            self::FIXTURE,
            ['compose.yaml'],
            ['HTTP_PORT' => '18080', 'COMPOSE_PROFILES' => 'extra']
        );

        $project = ProjectResolver::expandIncludes(
            ProjectResolver::resolveProject(self::FIXTURE)
        );
        $ours = ProjectResolver::loadComposeDocument($project);
        $engine = new ComposeConfig(
            [...$project->includedFiles, $project->composeFile],
            $project->projectName ?? basename($project->directory),
            null,
            null,
            $project->directory
        );

        return self::$configs = [$docker, $ours, $engine];
    }

    private static function dockerComposeAvailable(): bool
    {
        if (array_key_exists('docker-compose', self::$available)) {
            return self::$available['docker-compose'];
        }
        try {
            $result = Process::run(['docker', 'compose', 'version'], null, null, true, 15.0);
            return self::$available['docker-compose'] = $result->exitCode === 0;
        } catch (\Throwable) {
            return self::$available['docker-compose'] = false;
        }
    }
}
