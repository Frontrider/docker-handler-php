<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

final class ResolverSettingsTest extends TestCase
{
    public function testDockerEmbeddedDnsUsesExtServers(): void
    {
        $settings = Parity::resolverSettings(<<<'TXT'
nameserver 127.0.0.11
options ndots:0
# ExtServers: [1.1.1.1 8.8.8.8]
TXT);

        self::assertSame([['1.1.1.1', '8.8.8.8'], [], ['ndots:0']], $settings);
    }

    public function testDirectResolverFileIsReadAsIs(): void
    {
        $settings = Parity::resolverSettings(<<<'TXT'
nameserver 1.1.1.1
nameserver 8.8.8.8
search example.test
options ndots:2
TXT);

        self::assertSame([
            ['1.1.1.1', '8.8.8.8'],
            ['example.test'],
            ['ndots:2'],
        ], $settings);
    }

    public function testEmbeddedDnsWithoutExtServersHasNoUpstreams(): void
    {
        $settings = Parity::resolverSettings(<<<'TXT'
nameserver 127.0.0.11
search example.test
options ndots:0
TXT);

        self::assertSame([[], ['example.test'], ['ndots:0']], $settings);
    }

    public function testBlankLinesAndCommentsAreIgnored(): void
    {
        $settings = Parity::resolverSettings("\n# comment\n\nnameserver 9.9.9.9\n");

        self::assertSame([['9.9.9.9'], [], []], $settings);
    }
}
