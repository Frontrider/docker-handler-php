<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\ComposeConfig;
use DockerHandler\Util\Paths;

final class EngineComposeConfigTest extends TestCase
{
    /**
     * @param array<string, string> $files
     * @param list<string>|null $profiles
     */
    private function config(
        string $directory,
        string $compose,
        array $files = [],
        ?array $profiles = null
    ): ComposeConfig {
        $path = $this->write($directory . '/compose.yaml', $compose);
        foreach ($files as $name => $text) {
            $this->write($directory . '/' . $name, $text);
        }
        return new ComposeConfig(
            [$path],
            projectName: 'demo',
            profiles: $profiles,
            projectDirectory: Paths::resolve($directory),
        );
    }

    private function serviceEnv(string $directory, string $compose, array $files = []): array
    {
        return $this->config($directory, $compose, $files)->services['app']['environment'];
    }

    private function fixtureConfig(string $name): ComposeConfig
    {
        $directory = $this->stageFixture('udocker_env/' . $name);
        return new ComposeConfig(
            [$directory . '/compose.yaml'],
            projectName: 'demo',
            projectDirectory: $directory,
        );
    }

    private function fixtureEnv(string $name): array
    {
        return $this->fixtureConfig($name)->services['app']['environment'];
    }

    public function testShortEnvFilesMergeInOrder(): void
    {
        $directory = $this->tempDir();
        $env = $this->serviceEnv($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file:
      - ./a.env
      - ./b.env
YAML, [
            'a.env' => "A=1\nB=one\n",
            'b.env' => "B=two\nC=three\n",
        ]);

        self::assertSame(['A' => '1', 'B' => 'two', 'C' => 'three'], $env);
    }

    public function testLongEnvFileSyntaxWithOptionalMissingFile(): void
    {
        $directory = $this->tempDir();
        $env = $this->serviceEnv($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file:
      - path: ./missing.env
        required: false
      - path: ./a.env
        required: true
YAML, ['a.env' => "A=1\n"]);

        self::assertSame(['A' => '1'], $env);
    }

    public function testMissingRequiredEnvFileErrors(): void
    {
        $directory = $this->tempDir();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('env_file not found');
        $this->config($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file: ./missing.env
YAML);
    }

    public function testEnvFileFormattingAndInterpolation(): void
    {
        $this->setEnv('WHO', 'world');
        $directory = $this->tempDir();
        $env = $this->serviceEnv($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file: ./a.env
YAML, [
            'a.env' => <<<'ENV'
# a comment
PLAIN=value
COLON: colon
QUOTED="some value"
SINGLE='$HOME'
SINGLE_ESCAPE='Let\'s go!'
DOUBLE_ESCAPE="line\tbreak"
INTERP="hello ${WHO}"
UNQUOTED=hello $WHO
SINGLE_INTERP='hello ${WHO}'
COMMENTED=value # comment
HASH=value#keep
EMPTY=
FIRST=old
FIRST
ENV,
        ]);

        self::assertSame('value', $env['PLAIN']);
        self::assertSame('colon', $env['COLON']);
        self::assertSame('some value', $env['QUOTED']);
        self::assertSame('$HOME', $env['SINGLE']);
        self::assertSame("Let's go!", $env['SINGLE_ESCAPE']);
        self::assertSame("line\tbreak", $env['DOUBLE_ESCAPE']);
        self::assertSame('hello world', $env['INTERP']);
        self::assertSame('hello world', $env['UNQUOTED']);
        self::assertSame('hello ${WHO}', $env['SINGLE_INTERP']);
        self::assertSame('value', $env['COMMENTED']);
        self::assertSame('value#keep', $env['HASH']);
        self::assertSame('', $env['EMPTY']);
        self::assertArrayNotHasKey('FIRST', $env);
    }

    public function testRawEnvFilePreservesValues(): void
    {
        $directory = $this->tempDir();
        $env = $this->serviceEnv($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file:
      - path: ./raw.env
        format: raw
YAML, [
            'raw.env' => <<<'ENV'
RAW=$HOME
QUOTED="value"
SPACED=  value  
ENV,
        ]);

        self::assertSame('$HOME', $env['RAW']);
        self::assertSame('"value"', $env['QUOTED']);
        self::assertSame('  value  ', $env['SPACED']);
    }

    public function testEnvironmentOverridesAndUnsetsEnvFileValues(): void
    {
        $directory = $this->tempDir();
        $this->unsetEnv('B');
        $env = $this->serviceEnv($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file: ./a.env
    environment:
      A: from-environment
      B:
YAML, ['a.env' => "A=from-file\nB=from-file\n"]);

        self::assertSame('from-environment', $env['A']);
        self::assertArrayNotHasKey('B', $env);
    }

    public function testBareEnvironmentNameUsesProcessEnvironment(): void
    {
        $this->setEnv('FROM_HOST', 'host');
        $directory = $this->tempDir();
        $env = $this->serviceEnv($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file: ./a.env
    environment:
      - FROM_HOST
YAML, ['a.env' => "FROM_HOST=file\n"]);

        self::assertSame('host', $env['FROM_HOST']);
    }

    public function testEnvFileStringFormAndRelativeSubfolder(): void
    {
        $directory = $this->tempDir();
        $env = $this->serviceEnv($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file: config/a.env
YAML, ['config/a.env' => "A=1\n"]);

        self::assertSame(['A' => '1'], $env);
    }

    public function testLaterEnvFileCanUnsetAValue(): void
    {
        $directory = $this->tempDir();
        $env = $this->serviceEnv($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file:
      - ./a.env
      - ./b.env
YAML, [
            'a.env' => "A=1\nB=2\n",
            'b.env' => "A\n",
        ]);

        self::assertSame(['B' => '2'], $env);
    }

    public function testInvalidEnvFileFormatErrors(): void
    {
        $directory = $this->tempDir();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unsupported format');
        $this->config($directory, <<<'YAML'
services:
  app:
    image: busybox
    env_file:
      - path: ./a.env
        format: yaml
YAML, ['a.env' => "A=1\n"]);
    }

    public function testInterpolationEscapesLiteralDollar(): void
    {
        $this->setEnv('HOST_VALUE', 'host');
        $directory = $this->tempDir();
        $config = $this->config($directory, <<<'YAML'
services:
  app:
    image: busybox
    command:
      - sh
      - -c
      - "echo $$HOST_VALUE $HOST_VALUE $${HOST_VALUE}"
YAML);

        self::assertSame(
            ['sh', '-c', 'echo $HOST_VALUE host ${HOST_VALUE}'],
            $config->services['app']['command']
        );
    }

    public function testInterpolationDefaultsAndAlternates(): void
    {
        $this->setEnv('SET', 'value');
        $this->setEnv('EMPTY', '');
        $this->unsetEnv('MISSING');
        $this->unsetEnv('OTHER');

        $cases = [
            '${MISSING:-fallback}' => 'fallback',
            '${MISSING-fallback}' => 'fallback',
            '${EMPTY:-fallback}' => 'fallback',
            '${EMPTY-fallback}' => '',
            '${MISSING+alt}' => '',
            '${SET+alt}' => 'alt',
            '${EMPTY+alt}' => 'alt',
            '${EMPTY:+alt}' => '',
            '${MISSING:-${OTHER:-deep}}' => 'deep',
        ];

        foreach ($cases as $expression => $expected) {
            $directory = $this->tempDir();
            $compose = 'services:' . "\n"
                . '  app:' . "\n"
                . '    image: busybox' . "\n"
                . '    command: ["sh", "-c", "' . $expression . '"]' . "\n";
            $config = $this->config($directory, $compose);
            self::assertSame($expected, $config->services['app']['command'][2], $expression);
        }
    }

    public function testInterpolationRequiredErrors(): void
    {
        $this->unsetEnv('MISSING');
        $directory = $this->tempDir();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('required variable MISSING');
        $this->config($directory, <<<'YAML'
services:
  app:
    image: busybox
    command: ["sh", "-c", "${MISSING:?boom}"]
YAML);
    }

    public function testProfiles(): void
    {
        $directory = $this->tempDir();
        $compose = <<<'YAML'
services:
  base:
    image: busybox
  debug:
    image: busybox
    profiles:
      - debug
YAML;

        $disabled = $this->config($directory, $compose);
        self::assertSame(['base'], array_keys($disabled->services));

        $enabled = $this->config($directory, $compose, profiles: ['debug']);
        self::assertSame(['base', 'debug'], array_keys($enabled->services));
    }

    public function testStartupOrder(): void
    {
        $directory = $this->tempDir();
        $config = $this->config($directory, <<<'YAML'
services:
  web:
    image: busybox
    depends_on:
      - db
  cache:
    image: busybox
    depends_on:
      - db
  db:
    image: busybox
YAML);

        self::assertSame(['db', 'cache', 'web'], $config->getStartupOrder());
    }

    public function testCircularDependencyIsRejected(): void
    {
        $directory = $this->tempDir();
        $config = $this->config($directory, <<<'YAML'
services:
  a:
    image: busybox
    depends_on:
      - b
  b:
    image: busybox
    depends_on:
      - a
YAML);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Circular dependency');
        $config->getStartupOrder();
    }

    public function testUnknownDependencyIsRejected(): void
    {
        $directory = $this->tempDir();
        $config = $this->config($directory, <<<'YAML'
services:
  web:
    image: busybox
    depends_on:
      - missing
YAML);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("depends on non-existent service 'missing'");
        $config->getStartupOrder();
    }

    public function testParseDuration(): void
    {
        self::assertSame(10.0, ComposeConfig::parseDuration('10s'));
        self::assertSame(60.0, ComposeConfig::parseDuration('1m'));
        self::assertSame(3600.0, ComposeConfig::parseDuration('1h'));
        self::assertSame(0.5, ComposeConfig::parseDuration('500ms'));
        self::assertSame(5.0, ComposeConfig::parseDuration(5));
    }

    public function testPortsAndVolumesAreNormalized(): void
    {
        $directory = $this->tempDir();
        $config = $this->config($directory, <<<'YAML'
services:
  app:
    image: busybox
    ports:
      - "127.0.0.1:8080:80/udp"
      - "8000-8001:9000-9001"
    volumes:
      - data:/data:ro
      - /anon
      - named:/named
volumes:
  data: {}
  named: {}
YAML);

        $service = $config->services['app'];
        self::assertSame([
            ['host' => '8080', 'container' => '80', 'protocol' => 'udp'],
            ['host' => '8000', 'container' => '9000', 'protocol' => 'tcp'],
            ['host' => '8001', 'container' => '9001', 'protocol' => 'tcp'],
        ], $service['ports']);
        self::assertSame([
            ['host' => 'data', 'container' => '/data', 'mode' => 'ro'],
            ['host' => null, 'container' => '/anon', 'mode' => 'rw'],
            ['host' => 'named', 'container' => '/named', 'mode' => 'rw'],
        ], $service['volumes']);
    }

    public function testFixtureShortEnvFilesMergeInOrder(): void
    {
        self::assertSame(
            ['A' => '1', 'B' => 'two', 'C' => 'three'],
            $this->fixtureEnv('short_env_files')
        );
    }

    public function testFixtureLongEnvFileSyntaxWithOptionalMissingFile(): void
    {
        self::assertSame(['A' => '1'], $this->fixtureEnv('long_env_file'));
    }

    public function testFixtureMissingRequiredEnvFileErrors(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('env_file not found');
        $this->fixtureConfig('missing_required_env');
    }

    public function testFixtureEnvFileFormattingAndInterpolation(): void
    {
        $previous = getenv('WHO');
        putenv('WHO=world');
        try {
            $env = $this->fixtureEnv('env_file_formatting');
        } finally {
            $previous === false ? putenv('WHO') : putenv('WHO=' . $previous);
        }

        self::assertSame('value', $env['PLAIN']);
        self::assertSame('colon', $env['COLON']);
        self::assertSame('some value', $env['QUOTED']);
        self::assertSame('$HOME', $env['SINGLE']);
        self::assertSame("Let's go!", $env['SINGLE_ESCAPE']);
        self::assertSame("line\tbreak", $env['DOUBLE_ESCAPE']);
        self::assertSame('hello world', $env['INTERP']);
        self::assertSame('hello world', $env['UNQUOTED']);
        self::assertSame('hello ${WHO}', $env['SINGLE_INTERP']);
        self::assertSame('value', $env['COMMENTED']);
        self::assertSame('value#keep', $env['HASH']);
        self::assertSame('', $env['EMPTY']);
        self::assertArrayNotHasKey('FIRST', $env);
    }

    public function testFixtureRawEnvFilePreservesValues(): void
    {
        $env = $this->fixtureEnv('raw_env');

        self::assertSame('$HOME', $env['RAW']);
        self::assertSame('"value"', $env['QUOTED']);
        self::assertSame('  value  ', $env['SPACED']);
    }

    public function testFixtureEnvironmentOverridesAndUnsetsEnvFileValues(): void
    {
        $previous = getenv('B');
        putenv('B');
        try {
            $env = $this->fixtureEnv('environment_overrides');
        } finally {
            $previous === false ? putenv('B') : putenv('B=' . $previous);
        }

        self::assertSame('from-environment', $env['A']);
        self::assertArrayNotHasKey('B', $env);
    }

    public function testFixtureBareEnvironmentNameUsesProcessEnvironment(): void
    {
        $previous = getenv('FROM_HOST');
        putenv('FROM_HOST=host');
        try {
            $env = $this->fixtureEnv('bare_environment');
        } finally {
            $previous === false ? putenv('FROM_HOST') : putenv('FROM_HOST=' . $previous);
        }

        self::assertSame('host', $env['FROM_HOST']);
    }

    public function testFixtureEnvFileStringFormAndRelativeSubfolder(): void
    {
        self::assertSame(['A' => '1'], $this->fixtureEnv('relative_subfolder'));
    }

    public function testFixtureLaterEnvFileCanUnsetAValue(): void
    {
        self::assertSame(['B' => '2'], $this->fixtureEnv('later_unset'));
    }

    public function testFixtureInvalidEnvFileFormatErrors(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unsupported format');
        $this->fixtureConfig('invalid_env_format');
    }
}
