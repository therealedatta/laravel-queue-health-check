<?php

namespace TheRealEdatta\QueueHealthCheck\Support;

use Illuminate\Support\Facades\File;

/**
 * When the monitored queue last finished a job of any kind. It tells a worker
 * that is busy with a backlog from one that is not running at all.
 */
class WorkerActivity extends TimestampFile
{
    public function isRecent(): bool
    {
        $lastSeenAt = $this->lastSeenAt();

        return $lastSeenAt !== null
            && $lastSeenAt->diffInSeconds(now()) < Settings::downThresholdSeconds();
    }

    protected function filename(): string
    {
        return 'last-activity';
    }

    /**
     * Rewritten constantly while the queue is busy, so it is swapped in whole: a
     * check reading a half-written file would take a busy worker for a dead one.
     */
    protected function put(string $contents): void
    {
        File::ensureDirectoryExists(dirname($this->path()));
        File::replace($this->path(), $contents, 0644);
    }
}
