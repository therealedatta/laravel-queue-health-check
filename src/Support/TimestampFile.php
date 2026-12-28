<?php

namespace TheRealEdatta\QueueHealthCheck\Support;

use Carbon\Carbon;
use Throwable;

abstract class TimestampFile extends StateFile
{
    public function write(): void
    {
        $this->put(now()->toIso8601String());
    }

    public function lastSeenAt(): ?Carbon
    {
        return $this->timestampOnLine(0);
    }

    protected function timestampOnLine(int $line): ?Carbon
    {
        $timestamp = trim(explode("\n", $this->contents())[$line] ?? '');

        if ($timestamp === '') {
            return null;
        }

        try {
            return Carbon::parse($timestamp);
        } catch (Throwable) {
            return null;
        }
    }
}
