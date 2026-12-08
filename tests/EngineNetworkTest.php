<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\NetworkManager;
use DockerHandler\Engine\StateManager;
use DockerHandler\Util\Paths;

final class EngineNetworkTest extends TestCase
{
    private function network(
        string $directory,
        array $service,
        callable $hostResolver
    ): array {
        $state = new StateManager($directory, 'demo');
        $config = (object) ['services' => ['web' => $service]];
        return [new NetworkManager($state, $config, $hostResolver), $state];
    }

    public function testNoDnsOptionsLeaveTheDefaultResolver(): void
    {
        $directory = $this->tempDir();
        [$network] = $this->network($directory, [], static fn (): array => [['1.1.1.1'], ['host.test'], ['ndots:5']]);

        self::assertSame([], $network->getResolvArgs('web'));
        self::assertFileDoesNotExist($directory . '/.udocker-compose/network/web.resolv.conf');
    }

    public function testExplicitDnsOptionsAreWrittenAndMounted(): void
    {
        $directory = $this->tempDir();
        [$network, $state] = $this->network($directory, [
            'dns' => ['1.1.1.1', '8.8.8.8'],
            'dns_search' => ['example.test'],
            'dns_opt' => ['ndots:2'],
        ], static fn (): array => [['9.9.9.9'], ['host.test'], ['ndots:5']]);

        $args = $network->getResolvArgs('web');

        $path = $state->getResolvConfPath('web');
        self::assertSame(
            "nameserver 1.1.1.1\nnameserver 8.8.8.8\nsearch example.test\noptions ndots:2\n",
            $this->read($path)
        );
        self::assertSame(['-v', $path . ':/etc/resolv.conf', '--novol=/etc/resolv.conf'], $args);
    }

    public function testMissingDnsFieldsFallBackToTheHost(): void
    {
        $directory = $this->tempDir();
        [$network, $state] = $this->network(
            $directory,
            ['dns' => ['9.9.9.9']],
            static fn (): array => [['1.1.1.1'], ['host.test', 'lan.test'], ['ndots:5', 'timeout:1']]
        );

        $network->getResolvArgs('web');

        self::assertSame(
            "nameserver 9.9.9.9\nsearch host.test lan.test\noptions ndots:5 timeout:1\n",
            $this->read($state->getResolvConfPath('web'))
        );
    }

    public function testHostResolverParserReadsNameserversSearchAndOptions(): void
    {
        $settings = NetworkManager::hostResolverSettings(static fn (): string => <<<'RESOLV'
# generated
nameserver 1.1.1.1
nameserver 8.8.8.8
search example.test lan.test
options ndots:2 timeout:1
RESOLV);

        self::assertSame([
            ['1.1.1.1', '8.8.8.8'],
            ['example.test', 'lan.test'],
            ['ndots:2', 'timeout:1'],
        ], $settings);
    }

    public function testHostResolverParserTreatsDomainAsSearch(): void
    {
        $settings = NetworkManager::hostResolverSettings(static fn (): string => "domain example.test\n");

        self::assertSame([[], ['example.test'], []], $settings);
    }

    public function testHostResolverParserToleratesAMissingFile(): void
    {
        $settings = NetworkManager::hostResolverSettings(static fn (): bool => false);

        self::assertSame([[], [], []], $settings);
    }
}
