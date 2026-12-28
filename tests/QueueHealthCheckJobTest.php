<?php

namespace TheRealEdatta\QueueHealthCheck\Tests;

use Carbon\Carbon;
use TheRealEdatta\QueueHealthCheck\Jobs\QueueHealthCheckJob;
use TheRealEdatta\QueueHealthCheck\Support\Heartbeat;

class QueueHealthCheckJobTest extends TestCase
{
    protected function tearDown(): void
    {
        (new Heartbeat)->delete();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_job_writes_heartbeat_file(): void
    {
        Carbon::setTestNow('2024-01-15 10:00:00');

        (new QueueHealthCheckJob)->handle($heartbeat = new Heartbeat);

        $this->assertFileExists($heartbeat->path());
        $this->assertStringContainsString('2024-01-15', file_get_contents($heartbeat->path()));
    }

    public function test_job_records_how_long_it_waited_in_the_queue(): void
    {
        Carbon::setTestNow('2024-01-15 10:00:00');
        $payload = serialize(new QueueHealthCheckJob);

        Carbon::setTestNow('2024-01-15 10:30:00');
        unserialize($payload)->handle($heartbeat = new Heartbeat);

        $this->assertSame('2024-01-15T10:30:00+00:00', $heartbeat->lastSeenAt()->toIso8601String());
        $this->assertSame(1800, $heartbeat->waitedSeconds());
    }

    public function test_a_job_queued_by_an_older_version_still_writes_the_heartbeat(): void
    {
        $payload = 'O:'.strlen(QueueHealthCheckJob::class).':"'.QueueHealthCheckJob::class.'":0:{}';

        unserialize($payload)->handle($heartbeat = new Heartbeat);

        $this->assertNotNull($heartbeat->lastSeenAt());
        $this->assertSame(0, $heartbeat->waitedSeconds());
    }
}
