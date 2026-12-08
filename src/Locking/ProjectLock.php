<?php

declare(strict_types=1);

namespace DockerHandler\Locking;

use DockerHandler\Exception\LockError;
use DockerHandler\Util\Paths;

final class ProjectLock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(public readonly string $path)
    {
    }

    public static function forProject(string $directory): self
    {
        $uid = function_exists('posix_getuid') ? (string) posix_getuid() : 'user';
        $digest = substr(sha1(Paths::resolve($directory)), 0, 16);
        $lockDir = rtrim(sys_get_temp_dir(), '/') . "/compose-overlay-{$uid}/locks";
        return new self($lockDir . '/' . $digest . '.lock');
    }

    public function acquire(): self
    {
        try {
            Paths::ensureDirectory(dirname($this->path));
            $handle = @fopen($this->path, 'a+');
            if ($handle === false) {
                throw new LockError("cannot open lock file {$this->path}");
            }
        } catch (LockError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new LockError("cannot open lock file {$this->path}: {$error->getMessage()}", 0, $error);
        }

        $this->handle = $handle;
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "compose-overlay: waiting for another process to finish...\n");
            if (!flock($handle, LOCK_EX)) {
                $this->close();
                throw new LockError("cannot lock {$this->path}");
            }
        }

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, 'pid=' . getmypid() . "\n");
        fflush($handle);
        return $this;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        @flock($this->handle, LOCK_UN);
        $this->close();
    }

    private function close(): void
    {
        $handle = $this->handle;
        $this->handle = null;
        if (is_resource($handle)) {
            fclose($handle);
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
