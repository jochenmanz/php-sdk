<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Keeps what a kernel dumps in the folder for temporary files, one folder for each environment.
 */
trait TemporaryKernel
{
    #[\Override]
    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    #[\Override]
    public function getCacheDir(): string
    {
        $temporary = realpath(sys_get_temp_dir()) ?: throw new \RuntimeException('Cannot resolve the test temp directory.');

        return $temporary . '/dapr-kernel-' . getmypid() . '/' . $this->environment;
    }

    #[\Override]
    public function getLogDir(): string
    {
        return $this->getCacheDir();
    }

    public function cleanUp(): void
    {
        $this->shutdown();
        new Filesystem()->remove($this->getCacheDir());
        // Remove the parent directory only if empty; another kernel in this run may still use it.
        @rmdir(dirname($this->getCacheDir()));
    }
}
