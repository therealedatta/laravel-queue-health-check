<?php

namespace TheRealEdatta\QueueHealthCheck\Support;

use Carbon\CarbonInterface;

class Heartbeat extends TimestampFile
{
    /**
     * The second line, when the job was dispatched, tells how long it waited. It is
     * missing in files and queued jobs that come from older versions.
     */
    public function write(?CarbonInterface $dispatchedAt = null): void
    {
        $this->put(now()->toIso8601String().($dispatchedAt ? "\n".$dispatchedAt->toIso8601String() : ''));
    }

    /**
     * How long the last heartbeat waited in the queue, 0 when unknown.
     */
    public function waitedSeconds(): int
    {
        $lastSeenAt = $this->lastSeenAt();
        $dispatchedAt = $this->timestampOnLine(1);

        if ($lastSeenAt === null || $dispatchedAt === null) {
            return 0;
        }

        return max($lastSeenAt->getTimestamp() - $dispatchedAt->getTimestamp(), 0);
    }

    protected function filename(): string
    {
        return 'heartbeat';
    }

    protected function legacyFilename(): string
    {
        return 'queue-health.log';
    }
}
