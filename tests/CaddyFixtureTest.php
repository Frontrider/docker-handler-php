<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Caddy\Caddy;
use DockerHandler\Exception\CaddyError;
use DockerHandler\Project\Project;
use PHPUnit\Framework\Attributes\DataProvider;

final class CaddyFixtureTest extends TestCase
{
    public static function fixtureCases(): array
    {
        return [
            'basic site' => ['caddy/basic_site', ['blog.example.com'], [], []],
            'published port upstream' => ['caddy/published_port', ['blog.example.com'], [], ['reverse_proxy 127.0.0.1:8080']],
            'all ports upstream' => ['caddy/all_ports', ['blog.example.com'], [], ['127.0.0.1:8080', '127.0.0.1:8443']],
            'multiple indexed sites' => ['caddy/multiple_indexed_sites', ['blog.example.com', 'api.example.com'], [], ['reverse_proxy 127.0.0.1:9000']],
            'list labels' => ['caddy/list_labels', ['blog.example.com'], [], []],
            'directive without site' => ['caddy/directive_without_site', [], ['need a site address'], []],
            'last directive wins' => ['caddy/last_directive_wins', ['blog.example.com'], [], ['127.0.0.1:9001']],
            'no labels' => ['caddy/no_labels', [], [], ['No caddy labels found']],
        ];
    }

    #[DataProvider('fixtureCases')]
    public function testCaddyFixture(
        string $fixture,
        array $expectedSites,
        array $expectedWarnings,
        array $expectedContent
    ): void {
        $directory = $this->stageFixture($fixture);
        $project = new Project($directory, $directory . '/compose.yaml', 'demo');
        $target = $directory . '/blog.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target);

        self::assertSame($expectedSites, $plan->sites);
        foreach ($expectedWarnings as $warning) {
            self::assertTrue(
                $this->anyContains($plan->warnings, $warning),
                "missing warning: {$warning}"
            );
        }
        $text = $this->read($target);
        foreach ($expectedContent as $content) {
            self::assertStringContainsString($content, $text);
        }
    }

    public function testBasicSiteFromFixture(): void
    {
        $directory = $this->stageFixture('caddy/basic_site');
        $project = new Project($directory, $directory . '/compose.yaml', 'demo');
        $target = $directory . '/blog.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target);

        self::assertSame(['blog.example.com'], $plan->sites);
    }

    public function testFixtureIncludeIsStagedAndRendered(): void
    {
        $directory = $this->stageFixture('caddy/include');
        $project = new Project($directory, $directory . '/compose.yaml', 'demo');
        $target = $directory . '/blog.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target);

        self::assertSame(['blog.example.com'], $plan->sites);
        self::assertStringContainsString('reverse_proxy 127.0.0.1:9000', $this->read($target));
    }

    public function testFixtureMissingPortsFails(): void
    {
        $directory = $this->stageFixture('caddy/missing_ports');
        $project = new Project($directory, $directory . '/compose.yaml', 'demo');

        $this->expectException(CaddyError::class);
        $this->expectExceptionMessage('publishes no ports');
        Caddy::prepareCaddyConfig($project, $directory . '/blog.caddy');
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
