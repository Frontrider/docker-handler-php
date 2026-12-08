<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Log\LogPump;
use DockerHandler\Log\LogPumpFactory;
use DockerHandler\Log\PythonLogPump;
use DockerHandler\Log\RotatingWriter;
use PHPUnit\Framework\Attributes\DataProvider;

final class LogPumpTest extends TestCase
{
    public static function sizeCases(): array
    {
        return [
            'plain integer' => [10, 10],
            'numeric string' => ['10', 10],
            'bytes suffix' => ['10b', 10],
            'kibibyte suffix' => ['10k', 10 * 1024],
            'decimal mebibytes' => ['1.5m', (int) (1.5 * 1024 ** 2)],
            'megabyte suffix' => ['1mb', 1024 ** 2],
            'MiB casing' => ['1MiB', 1024 ** 2],
            'gigabyte suffix' => ['1g', 1024 ** 3],
        ];
    }

    #[DataProvider('sizeCases')]
    public function testParseSize(int|string $value, int $expected): void
    {
        self::assertSame($expected, LogPump::parseSize($value));
    }

    public function testParseSizeRejectsInvalidValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LogPump::parseSize('not-a-size');
    }

    public function testRotatingWriterKeepsConfiguredBackups(): void
    {
        $directory = $this->tempDir();
        $path = $directory . '/service.log';
        $writer = new RotatingWriter($path, maxBytes: 8, backupCount: 2);

        $writer->write('12345678');
        $writer->write('abcdefgh');
        $writer->write('ABCDEFGH');

        self::assertSame('ABCDEFGH', $this->read($path));
        self::assertSame('abcdefgh', $this->read($path . '.1'));
        self::assertSame('12345678', $this->read($path . '.2'));
        self::assertFileDoesNotExist($path . '.3');
    }

    public function testRotatingWriterSplitsOneOversizedWrite(): void
    {
        $directory = $this->tempDir();
        $path = $directory . '/service.log';
        $writer = new RotatingWriter($path, maxBytes: 8, backupCount: 2);

        $writer->write(str_repeat('a', 20));

        self::assertSame('aaaa', $this->read($path));
        self::assertSame('aaaaaaaa', $this->read($path . '.1'));
        self::assertSame('aaaaaaaa', $this->read($path . '.2'));
    }

    public function testRotatingWriterMaxFileOneDiscardsOldData(): void
    {
        $directory = $this->tempDir();
        $path = $directory . '/service.log';
        $writer = new RotatingWriter($path, maxBytes: 4, backupCount: 0);

        $writer->write('aaaa');
        $writer->write('bbbb');

        self::assertSame('bbbb', $this->read($path));
        self::assertFileDoesNotExist($path . '.1');
    }

    public function testBundledPythonLogPumpIsPresent(): void
    {
        $script = PythonLogPump::scriptPath();

        self::assertFileExists($script);
        self::assertStringContainsString('def pump', $this->read($script));
        self::assertStringContainsString('class RotatingWriter', $this->read($script));
    }

    public function testDockerBackendUsesNativeWriter(): void
    {
        $directory = $this->tempDir();
        $path = $directory . '/service.log';

        $sink = LogPumpFactory::forBackend('docker', $path, 8, 1);
        self::assertInstanceOf(RotatingWriter::class, $sink);
        $sink->write('hello');
        $sink->close();

        self::assertSame('hello', $this->read($path));
    }

    public function testUdockerBackendUsesBundledPythonPump(): void
    {
        try {
            PythonLogPump::findPython();
        } catch (\RuntimeException $error) {
            self::markTestSkipped($error->getMessage());
        }

        $directory = $this->tempDir();
        $path = $directory . '/service.log';

        $sink = LogPumpFactory::forBackend('udocker-compose', $path, 1024, 2);
        self::assertInstanceOf(\DockerHandler\Log\PythonLogPumpProcess::class, $sink);
        $sink->write('hello from python');
        $sink->close();

        usleep(100_000);
        self::assertSame('hello from python', $this->read($path));
    }

    public function testLogsCommandReadsRotatedHistoryOldestFirst(): void
    {
        $project = $this->project(
            $this->tempDir(),
            "services:\n  web:\n    image: busybox\n",
            'demo'
        );
        $engine = new UdockerCompose(
            [$project->composeFile],
            null,
            null,
            null,
            $project->directory
        );
        $logDir = $project->directory . '/.udocker-compose/logs';
        mkdir($logDir, 0777, true);
        $this->write($logDir . '/web.log', "new\n");
        $this->write($logDir . '/web.log.1', "old\n");
        $this->write($logDir . '/web.log.tmp', "temporary\n");

        ob_start();
        $engine->cmdLogs(['web'], false, 0);
        $output = (string) ob_get_clean();

        self::assertStringContainsString('old', $output);
        self::assertStringContainsString('new', $output);
        self::assertStringNotContainsString('temporary', $output);
        self::assertLessThan(strpos($output, 'new'), strpos($output, 'old'));
    }

    public function testLogHistoryReadsRotatedFilesOldestFirst(): void
    {
        $project = $this->project(
            $this->tempDir(),
            "services:\n  web:\n    image: busybox\n",
            'demo'
        );
        $engine = new UdockerCompose(
            [$project->composeFile],
            null,
            null,
            null,
            $project->directory
        );
        $logDir = $project->directory . '/.udocker-compose/logs';
        mkdir($logDir, 0777, true);
        $this->write($logDir . '/web.log', "newest\n");
        $this->write($logDir . '/web.log.1', "middle\n");
        $this->write($logDir . '/web.log.2', "oldest\n");

        ob_start();
        $engine->cmdLogs(['web'], false, 0);
        $output = (string) ob_get_clean();

        self::assertSame(
            ['oldest', 'middle', 'newest'],
            array_values(array_filter(
                array_map('trim', preg_split('/\R/', $output) ?: []),
                static fn (string $line): bool => $line !== '' && !str_starts_with($line, '===')
            ))
        );
    }

    public function testLogHistoryIgnoresNonNumericBackups(): void
    {
        $project = $this->project(
            $this->tempDir(),
            "services:\n  web:\n    image: busybox\n",
            'demo'
        );
        $engine = new UdockerCompose(
            [$project->composeFile],
            null,
            null,
            null,
            $project->directory
        );
        $logDir = $project->directory . '/.udocker-compose/logs';
        mkdir($logDir, 0777, true);
        $this->write($logDir . '/web.log', "current\n");
        $this->write($logDir . '/web.log.1', "rotated\n");
        $this->write($logDir . '/web.log.tmp', "temporary\n");
        $this->write($logDir . '/web.log.old', "stale\n");

        ob_start();
        $engine->cmdLogs(['web'], false, 0);
        $output = (string) ob_get_clean();

        self::assertStringContainsString('rotated', $output);
        self::assertStringContainsString('current', $output);
        self::assertStringNotContainsString('temporary', $output);
        self::assertStringNotContainsString('stale', $output);
    }

    public function testLogsCommandHonorsTailAcrossRotatedHistory(): void
    {
        $project = $this->project(
            $this->tempDir(),
            "services:\n  web:\n    image: busybox\n",
            'demo'
        );
        $engine = new UdockerCompose(
            [$project->composeFile],
            null,
            null,
            null,
            $project->directory
        );
        $logDir = $project->directory . '/.udocker-compose/logs';
        mkdir($logDir, 0777, true);
        $this->write($logDir . '/web.log', "new\n");
        $this->write($logDir . '/web.log.1', "old\n");

        ob_start();
        $engine->cmdLogs(['web'], false, 1);
        $output = (string) ob_get_clean();

        self::assertStringContainsString('new', $output);
        self::assertStringNotContainsString('old', $output);
    }
}
