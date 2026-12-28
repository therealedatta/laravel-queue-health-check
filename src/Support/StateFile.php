<?php

namespace TheRealEdatta\QueueHealthCheck\Support;

use Illuminate\Support\Facades\File;
use TheRealEdatta\QueueHealthCheck\Exceptions\QueueHealthException;

abstract class StateFile
{
    abstract protected function filename(): string;

    /**
     * The name this file carried before 1.4, when both files also lived in
     * storage/logs by default. It is adopted once so upgrading keeps the state
     * instead of reading as a queue that never started. Null for files that never
     * had one. Can go away in 2.0.
     */
    protected function legacyFilename(): ?string
    {
        return null;
    }

    public function path(): string
    {
        return rtrim(Settings::storagePath(), '/').'/'.$this->filename();
    }

    public function exists(): bool
    {
        return file_exists($this->path());
    }

    public function delete(): void
    {
        if ($this->exists()) {
            unlink($this->path());
        }
    }

    protected function contents(): string
    {
        $this->adoptLegacyFile();

        if (! $this->exists()) {
            return '';
        }

        return trim((string) file_get_contents($this->path()));
    }

    protected function put(string $contents): void
    {
        File::ensureDirectoryExists(dirname($this->path()));

        file_put_contents($this->path(), $contents, LOCK_EX);
    }

    private function adoptLegacyFile(): void
    {
        if ($this->legacyFilename() === null || $this->exists()) {
            return;
        }

        // a pre-1.4 file can sit under its old name in the configured directory,
        // or in storage/logs, which is where the default used to point.
        foreach ([dirname($this->path()), storage_path('logs')] as $directory) {
            $legacy = rtrim($directory, '/').'/'.$this->legacyFilename();

            if (file_exists($legacy)) {
                $this->adopt($legacy);

                return;
            }
        }
    }

    private function adopt(string $legacy): void
    {
        File::ensureDirectoryExists(dirname($this->path()));

        if (@rename($legacy, $this->path())) {
            return;
        }

        // rename cannot move across filesystems, which a relocated state
        // directory may well be. Copying keeps the state either way.
        if (@copy($legacy, $this->path())) {
            @unlink($legacy);

            return;
        }

        report(new QueueHealthException(
            "queue-health could not adopt {$legacy}: the monitoring state will be rebuilt from scratch"
        ));
    }
}
