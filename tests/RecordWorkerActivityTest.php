<?php

namespace TheRealEdatta\QueueHealthCheck\Tests;

use Carbon\Carbon;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use TheRealEdatta\QueueHealthCheck\Support\AlertFlag;
use TheRealEdatta\QueueHealthCheck\Support\Heartbeat;
use TheRealEdatta\QueueHealthCheck\Support\WorkerActivity;

class RecordWorkerActivityTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('queue-health.alert_email', 'test@example.com');
        $app['config']->set('queue-health.check_interval_minutes', 5);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Carbon::setTestNow('2024-01-15 10:00:00');
    }

    protected function tearDown(): void
    {
        foreach ([new Heartbeat, new WorkerActivity, new AlertFlag] as $file) {
            $file->delete();
        }

        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_long_backlog_does_not_raise_an_alert_while_the_worker_gets_through_it(): void
    {
        (new Heartbeat)->write();

        foreach (range(1, 6) as $ignored) {
            dispatch(fn () => Carbon::setTestNow(now()->addMinutes(4)));
        }

        Mail::shouldReceive('raw')->never();

        foreach (range(1, 6) as $ignored) {
            $this->artisan('queue-health:check')->assertSuccessful();
            $this->work();
        }

        // 24 minutes of backlog later the first heartbeat finally gets its turn.
        $this->assertSame('2024-01-15T10:00:00+00:00', (new Heartbeat)->lastSeenAt()->toIso8601String());
        $this->work();
        $this->assertSame('2024-01-15T10:24:00+00:00', (new Heartbeat)->lastSeenAt()->toIso8601String());

        $this->artisan('queue-health:check')->assertSuccessful();
        $this->assertNull((new AlertFlag)->read());
    }

    public function test_a_failing_job_still_proves_the_worker_is_alive(): void
    {
        dispatch(fn () => throw new RuntimeException('broken job'));
        $this->expectsReport(RuntimeException::class);

        $this->work();

        $this->assertTrue((new WorkerActivity)->isRecent());
    }

    public function test_ignores_jobs_from_other_queues_and_connections(): void
    {
        $this->finishJob('database', 'emails');
        $this->finishJob('redis', 'default');

        $this->assertNull((new WorkerActivity)->lastSeenAt());

        config()->set('queue-health.queue', 'emails');
        $this->finishJob('database', 'emails');

        $this->assertNotNull((new WorkerActivity)->lastSeenAt());
    }

    public function test_recognises_a_queue_the_driver_names_by_its_url(): void
    {
        config()->set('queue.default', 'sqs');
        config()->set('queue.connections.sqs', [
            'driver' => 'null',
            'queue' => 'default',
        ]);
        $this->app['queue']->extend('null', fn () => new class implements ConnectorInterface
        {
            public function connect(array $config)
            {
                return new class extends NullQueue
                {
                    public function getQueue($queue)
                    {
                        return 'https://sqs.example.com/1/'.$queue;
                    }
                };
            }
        });

        $this->finishJob('sqs', 'https://sqs.example.com/1/emails');
        $this->assertNull((new WorkerActivity)->lastSeenAt());

        $this->finishJob('sqs', 'https://sqs.example.com/1/default');
        $this->assertNotNull((new WorkerActivity)->lastSeenAt());
    }

    public function test_writes_at_most_once_every_few_seconds(): void
    {
        $this->finishJob('database', 'default');

        Carbon::setTestNow('2024-01-15 10:00:09');
        $this->finishJob('database', 'default');
        $this->assertSame('10:00:00', (new WorkerActivity)->lastSeenAt()->toTimeString());

        Carbon::setTestNow('2024-01-15 10:00:10');
        $this->finishJob('database', 'default');
        $this->assertSame('10:00:10', (new WorkerActivity)->lastSeenAt()->toTimeString());
    }

    public function test_records_nothing_when_monitoring_is_off(): void
    {
        config()->set('queue-health.enabled', false);
        $this->finishJob('database', 'default');

        config()->set('queue-health.enabled', true);
        config()->set('queue-health.alert_email', null);
        $this->finishJob('database', 'default');

        $this->assertNull((new WorkerActivity)->lastSeenAt());
    }

    public function test_a_failed_write_is_reported_once_and_never_reaches_the_worker(): void
    {
        $this->expectsReport(RuntimeException::class);
        File::partialMock()->shouldReceive('replace')->twice()->andThrow(new RuntimeException('disk full'));

        $this->finishJob('database', 'default');
        Carbon::setTestNow('2024-01-15 10:01:00');
        $this->finishJob('database', 'default');
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->run();
    }

    private function finishJob(string $connection, string $queue): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('getQueue')->andReturn($queue);

        event(new JobProcessed($connection, $job));
    }
}
