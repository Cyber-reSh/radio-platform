<?php

declare(strict_types=1);

namespace App\Tests\Recordings;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Component\Filesystem\Filesystem;

/** Eigener Ordner für Mitschnitte je Test, danach wieder weg. */
trait RecordingDirectory
{
    protected string $directory;

    #[Before]
    protected function createRecordingDirectory(): void
    {
        $this->directory = sys_get_temp_dir().'/recordings-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    #[After]
    protected function removeRecordingDirectory(): void
    {
        (new Filesystem())->remove($this->directory);
    }
}
