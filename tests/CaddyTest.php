<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Caddy\Caddy;
use DockerHandler\Exception\CaddyError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;

final class CaddyTest extends TestCase
{
    private function writeProject(string $directory, string $compose, string $name = 'demo'): Project
    {
        $file = $this->write($directory . '/compose.yaml', $compose);
        return new Project(ProjectResolver::resolveProject($file)->directory, $file, $name);
    }

    public function testBasicSiteAndExplicitUpstream(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: 127.0.0.1:9000
YAML);
        $target = $directory . '/caddy/blog.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target);
        $text = $this->read($target);

        self::assertSame(['blog.example.com'], $plan->sites);
        self::assertSame([], $plan->warnings);
        self::assertStringStartsWith(Caddy::MARKER, $text);
        self::assertStringContainsString('blog.example.com {', $text);
        self::assertStringContainsString("\treverse_proxy 127.0.0.1:9000", $text);
    }

    public function testUpstreamsUsesPublishedPort(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    ports:
      - "8080:80"
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: "{{upstreams 80}}"
YAML);
        $target = $directory . '/blog.caddy';

        Caddy::prepareCaddyConfig($project, $target);

        self::assertStringContainsString('reverse_proxy 127.0.0.1:8080', $this->read($target));
    }

    public function testUpstreamsWithoutPortUsesAllPorts(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    ports:
      - "8080:80"
      - "8443:443"
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: "{{upstreams}}"
YAML);
        $target = $directory . '/blog.caddy';

        Caddy::prepareCaddyConfig($project, $target);
        $text = $this->read($target);

        self::assertStringContainsString('127.0.0.1:8080', $text);
        self::assertStringContainsString('127.0.0.1:8443', $text);
    }

    public function testMultipleIndexedSites(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    ports:
      - "8080:80"
    labels:
      caddy_0: blog.example.com
      caddy_0.reverse_proxy: "{{upstreams 80}}"
      caddy_1: api.example.com
      caddy_1.reverse_proxy: 127.0.0.1:9000
YAML);
        $target = $directory . '/sites.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target);
        $text = $this->read($target);

        self::assertSame(['blog.example.com', 'api.example.com'], $plan->sites);
        self::assertStringContainsString('blog.example.com {', $text);
        self::assertStringContainsString('api.example.com {', $text);
        self::assertStringContainsString("\treverse_proxy 127.0.0.1:8080", $text);
        self::assertStringContainsString("\treverse_proxy 127.0.0.1:9000", $text);
    }

    public function testListLabelsAreSupported(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    labels:
      - "caddy=blog.example.com"
      - "caddy.reverse_proxy=127.0.0.1:9000"
YAML);
        $target = $directory . '/blog.caddy';

        Caddy::prepareCaddyConfig($project, $target);
        $text = $this->read($target);

        self::assertStringContainsString('blog.example.com {', $text);
        self::assertStringContainsString("\treverse_proxy 127.0.0.1:9000", $text);
    }

    public function testLabelsInIncludedFile(): void
    {
        $directory = $this->tempDir();
        $this->write($directory . '/base.yml', <<<'YAML'
services:
  app:
    image: app
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: 127.0.0.1:9000
YAML);
        $project = $this->writeProject($directory, "include:\n  - base.yml\nservices: {}\n");
        $target = $directory . '/blog.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target);

        self::assertSame(['blog.example.com'], $plan->sites);
        self::assertStringContainsString('reverse_proxy 127.0.0.1:9000', $this->read($target));
    }

    public function testDirectiveWithoutSiteWarns(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    labels:
      caddy.reverse_proxy: 127.0.0.1:9000
YAML);
        $target = $directory . '/blog.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target);

        self::assertSame([], $plan->sites);
        self::assertTrue($this->anyContains($plan->warnings, 'need a site address'));
        self::assertStringContainsString('No caddy labels found', $this->read($target));
    }

    public function testLastDirectiveWins(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  first:
    image: first
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: 127.0.0.1:9000
  second:
    image: second
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: 127.0.0.1:9001
YAML);
        $target = $directory . '/blog.caddy';

        Caddy::prepareCaddyConfig($project, $target);
        $text = $this->read($target);

        self::assertStringContainsString('127.0.0.1:9001', $text);
        self::assertStringNotContainsString('127.0.0.1:9000', $text);
    }

    public function testNoLabelsStillWritesHeader(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, "services:\n  app:\n    image: app\n");
        $target = $directory . '/empty.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target);
        $text = $this->read($target);

        self::assertSame([], $plan->sites);
        self::assertStringStartsWith(Caddy::MARKER, $text);
        self::assertStringContainsString('No caddy labels found', $text);
    }

    public function testDryRunDoesNotWrite(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: 127.0.0.1:9000
YAML);
        $target = $directory . '/blog.caddy';

        $plan = Caddy::prepareCaddyConfig($project, $target, write: false);

        self::assertSame(['blog.example.com'], $plan->sites);
        self::assertFileDoesNotExist($target);
    }

    public function testUpstreamsWithoutPortsErrors(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: "{{upstreams}}"
YAML);

        $this->expectException(CaddyError::class);
        $this->expectExceptionMessage('publishes no ports');
        Caddy::prepareCaddyConfig($project, $directory . '/blog.caddy');
    }

    public function testRemoveGeneratedConfig(): void
    {
        $directory = $this->tempDir();
        $project = $this->writeProject($directory, <<<'YAML'
services:
  app:
    image: app
    labels:
      caddy: blog.example.com
      caddy.reverse_proxy: 127.0.0.1:9000
YAML);
        $target = $directory . '/blog.caddy';
        Caddy::prepareCaddyConfig($project, $target);

        $warnings = Caddy::removeCaddyConfig($target);

        self::assertSame([], $warnings);
        self::assertFileDoesNotExist($target);
    }

    public function testRemoveLeavesForeignConfig(): void
    {
        $directory = $this->tempDir();
        $target = $this->write($directory . '/blog.caddy', "# my own config\n");

        $warnings = Caddy::removeCaddyConfig($target);

        self::assertFileExists($target);
        self::assertTrue($this->anyContains($warnings, 'not written by compose-overlay'));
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
