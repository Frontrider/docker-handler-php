<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\ServiceManager;
use DockerHandler\Util\ProcessResult;
use PHPUnit\Framework\Attributes\DataProvider;

final class EngineServiceManagerTest extends TestCase
{
    /**
     * @param array<string, int> $responses
     * @param list<list<string>> $calls
     */
    private function manager(array $service, array $responses, array &$calls): ServiceManager
    {
        return new ServiceManager(
            (object) ['services' => ['app' => $service]],
            udocker: static function (array $args) use (&$calls, $responses): ProcessResult {
                $calls[] = $args;
                return new ProcessResult($responses[$args[0]] ?? 1);
            },
        );
    }

    public function testEnsureImageDoesNotPullACachedImage(): void
    {
        $calls = [];
        $manager = $this->manager(
            ['image' => 'busybox:latest', 'build' => null],
            ['inspect' => 0],
            $calls
        );

        self::assertTrue($manager->ensureImage('app'));
        self::assertSame([['inspect', 'busybox:latest']], $calls);
    }

    public function testEnsureImagePullsAMissingImage(): void
    {
        $calls = [];
        $manager = $this->manager(
            ['image' => 'busybox:latest', 'build' => null],
            ['inspect' => 1, 'pull' => 0],
            $calls
        );

        self::assertTrue($manager->ensureImage('app'));
        self::assertSame([['inspect', 'busybox:latest'], ['pull', 'busybox:latest']], $calls);
    }

    public function testEnsureImageReportsAFailedPull(): void
    {
        $calls = [];
        $manager = $this->manager(
            ['image' => 'busybox:latest', 'build' => null],
            ['inspect' => 1, 'pull' => 1],
            $calls
        );

        self::assertFalse($manager->ensureImage('app'));
        self::assertSame(['inspect', 'pull'], array_map(static fn (array $call): string => $call[0], $calls));
    }

    public function testEnsureImageDoesNotPullABuildOnlyService(): void
    {
        $calls = [];
        $manager = $this->manager(
            ['image' => 'demo_app:latest', 'build' => ['context' => '.']],
            ['inspect' => 1],
            $calls
        );

        self::assertFalse($manager->ensureImage('app'));
        self::assertSame(['inspect'], array_map(static fn (array $call): string => $call[0], $calls));
    }

    public function testRotationSettingsReadsMaxSizeAndMaxFile(): void
    {
        $calls = [];
        $manager = $this->manager([
            'logging' => [
                'driver' => 'json-file',
                'options' => ['max-size' => '1k', 'max-file' => '3'],
            ],
        ], [], $calls);

        self::assertSame([1024, 2], $manager->rotationSettings('app'));
    }

    public function testRotationSettingsDefaultsToOneFile(): void
    {
        $calls = [];
        $manager = $this->manager([
            'logging' => ['driver' => 'json-file', 'options' => ['max-size' => '10m']],
        ], [], $calls);

        self::assertSame([10 * 1024 ** 2, 0], $manager->rotationSettings('app'));
    }

    public function testRotationSettingsIgnoresUnsupportedDriver(): void
    {
        $calls = [];
        $manager = $this->manager([
            'logging' => [
                'driver' => 'syslog',
                'options' => ['max-size' => '1k', 'max-file' => '2'],
            ],
        ], [], $calls);

        self::assertNull($manager->rotationSettings('app'));
    }

    public function testRotationSettingsRequiresMaxSize(): void
    {
        $calls = [];
        $manager = $this->manager([
            'logging' => ['driver' => 'json-file', 'options' => ['max-file' => '2']],
        ], [], $calls);

        self::assertNull($manager->rotationSettings('app'));
    }

    public static function invalidLoggingCases(): array
    {
        return [
            'missing logging' => [null],
            'logging string' => ['json-file'],
            'logging list' => [[]],
            'driver without options' => [['driver' => 'json-file']],
            'invalid max-size' => [['driver' => 'json-file', 'options' => ['max-size' => 'nope']]],
            'zero max-size' => [['driver' => 'json-file', 'options' => ['max-size' => '0']]],
            'invalid max-file' => [['driver' => 'json-file', 'options' => ['max-size' => '1k', 'max-file' => 'nope']]],
            'zero max-file' => [['driver' => 'json-file', 'options' => ['max-size' => '1k', 'max-file' => '0']]],
            'malformed options' => [['driver' => 'json-file', 'options' => ['max-size=1k']]],
        ];
    }

    #[DataProvider('invalidLoggingCases')]
    public function testRotationSettingsRejectsInvalidValues(mixed $logging): void
    {
        $calls = [];
        $manager = $this->manager(['logging' => $logging], [], $calls);
        self::assertNull($manager->rotationSettings('app'));
    }

    public function testLimitValueAcceptsNumbersAndUnlimited(): void
    {
        self::assertSame(256, ServiceManager::limitValue(256));
        self::assertSame(256, ServiceManager::limitValue('256'));
        self::assertSame(-1, ServiceManager::limitValue('unlimited'));
        self::assertSame(-1, ServiceManager::limitValue('infinity'));
        self::assertSame(-1, ServiceManager::limitValue('-1'));
    }

    public function testLimitValueRejectsInvalidValues(): void
    {
        self::assertNull(ServiceManager::limitValue(null));
        self::assertNull(ServiceManager::limitValue(true));
        self::assertNull(ServiceManager::limitValue('not-a-number'));
    }

    public function testUlimitValuesSupportSoftHardAndScalarForms(): void
    {
        $calls = [];
        $manager = $this->manager([
            'ulimits' => [
                'nofile' => ['soft' => 128, 'hard' => 256],
                'core' => 0,
                'nproc' => ['soft' => 64],
                'stack' => ['hard' => 512],
            ],
        ], [], $calls);

        $id = static fn (string $name): int|string => defined($name) ? constant($name) : $name;
        $limits = $manager->ulimitValues('app');

        self::assertEqualsCanonicalizing([
            [$id('RLIMIT_NOFILE'), 128, 256],
            [$id('RLIMIT_CORE'), 0, 0],
            [$id('RLIMIT_NPROC'), 64, 64],
            [$id('RLIMIT_STACK'), 512, 512],
        ], $limits);
    }

    public function testUlimitValuesIgnoreUnknownNames(): void
    {
        $calls = [];
        $manager = $this->manager([
            'ulimits' => ['does_not_exist' => 1, 'nofile' => 16],
        ], [], $calls);

        $id = static fn (string $name): int|string => defined($name) ? constant($name) : $name;

        self::assertSame([[$id('RLIMIT_NOFILE'), 16, 16]], $manager->ulimitValues('app'));
    }

    public function testUlimitValuesIgnoreMissingConfiguration(): void
    {
        $calls = [];
        self::assertSame([], $this->manager(['ulimits' => null], [], $calls)->ulimitValues('app'));
        self::assertSame([], $this->manager(['ulimits' => []], [], $calls)->ulimitValues('app'));
    }
}
