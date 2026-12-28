<?php

namespace TheRealEdatta\QueueHealthCheck\Jobs;

use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use TheRealEdatta\QueueHealthCheck\Support\Heartbeat;

class QueueHealthCheckJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 5;

    // not promoted: jobs queued by an older version need the null default.
    private ?string $dispatchedAt = null;

    public function __construct()
    {
        $this->dispatchedAt = now()->toIso8601String();
    }

    public function handle(Heartbeat $heartbeat): void
    {
        $heartbeat->write($this->dispatchedAt === null ? null : Carbon::parse($this->dispatchedAt));
    }
}
