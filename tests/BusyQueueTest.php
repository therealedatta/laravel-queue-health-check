<?php

namespace TheRealEdatta\QueueHealthCheck\Tests;

use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use TheRealEdatta\QueueHealthCheck\Enums\HealthIssue;
use TheRealEdatta\QueueHealthCheck\Events\QueueHealthy;
use TheRealEdatta\QueueHealthCheck\Events\QueueUnhealthy;
use TheRealEdatta\QueueHealthCheck\Exceptions\QueueHealthException;
use TheRealEdatta\QueueHealthCheck\Support\AlertFlag;
use TheRealEdatta\QueueHealthCheck\Support\AlertState;
use TheRealEdatta\QueueHealthCheck\Support\Heartbeat;
use TheRealEdatta\QueueHealthCheck\Support\WorkerActivity;

class BusyQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('queue-health.alert_email', 'test@example.com');
        config()->set('queue-health.check_interval_minutes', 5);
        Queue::fake();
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

    public function test_does_not_alert_while_a_busy_worker_keeps_the_heartbeat_waiting(): void
    {
        $this->heartbeatWas(59);
        $this->lastJobWas(1);

        Mail::shouldReceive('raw')->never();

        $this->artisan('queue-health:check')->assertSuccessful();

        $this->assertNull((new AlertFlag)->read());
    }

    public function test_alerts_when_the_worker_stopped_finishing_jobs_too(): void
    {
        $this->heartbeatWas(30);
        $this->lastJobWas(10);
        Event::fake([QueueUnhealthy::class]);
        $this->expectsReport(QueueHealthException::class);

        Mail::shouldReceive('raw')->once();

        $this->artisan('queue-health:check')->assertSuccessful();

        Event::assertDispatched(QueueUnhealthy::class, fn ($event) => $event->issue === HealthIssue::Down);
    }

    public function test_alerts_once_when_the_heartbeat_has_waited_too_long(): void
    {
        $this->heartbeatWas(60);
        $this->lastJobWas(1);
        Event::fake([QueueUnhealthy::class]);
        $this->expectsReport(QueueHealthException::class);

        Mail::shouldReceive('raw')->once()->withArgs(function (string $text) {
            $this->assertStringContainsString('is running 60 minutes behind', $text);
            $this->assertStringContainsString('Last finished job: 2024-01-15T09:59:00', $text);

            return true;
        });

        $this->artisan('queue-health:check')->assertSuccessful();
        $this->artisan('queue-health:check')->assertSuccessful();

        Event::assertDispatchedTimes(QueueUnhealthy::class, 1);
        $this->assertSame(HealthIssue::Delayed, (new AlertFlag)->read()->issue);
    }

    #[DataProvider('thresholds')]
    public function test_the_delayed_threshold_can_be_configured(mixed $threshold, bool $alerts): void
    {
        config()->set('queue-health.delayed_after_minutes', $threshold);
        $this->heartbeatWas(30);
        $this->lastJobWas(1);
        $this->expectsReport(...($alerts ? [QueueHealthException::class] : []));

        Mail::shouldReceive('raw')->times($alerts ? 1 : 0);

        $this->artisan('queue-health:check')->assertSuccessful();
    }

    public static function thresholds(): array
    {
        return [
            'reached' => ['20', true],
            'not reached' => ['45', false],
            'empty falls back to the default' => ['', false],
        ];
    }

    public function test_tells_when_a_delayed_queue_has_caught_up(): void
    {
        $this->heartbeatWas(1);
        $this->incidentIs(HealthIssue::Delayed);
        Event::fake([QueueHealthy::class]);

        Mail::shouldReceive('raw')->once()->withArgs(fn (string $text) => str_contains($text, 'back under the delay threshold'));

        $this->artisan('queue-health:check')->assertSuccessful();

        Event::assertDispatched(QueueHealthy::class, fn ($event) => $event->previousIssue === HealthIssue::Delayed);
        $this->assertNull((new AlertFlag)->read());
    }

    public function test_keeps_an_outage_open_and_quiet_while_the_worker_catches_up(): void
    {
        config()->set('queue-health.alert_repeat_interval', '5');
        $this->heartbeatWas(180);
        $this->lastJobWas(1);
        $this->incidentIs(HealthIssue::Down);

        Mail::shouldReceive('raw')->never();

        $this->artisan('queue-health:check')->assertSuccessful();

        $this->assertSame(HealthIssue::Down, (new AlertFlag)->read()->issue);
    }

    public function test_escalates_when_the_worker_dies_during_a_delay(): void
    {
        $this->heartbeatWas(90);
        $this->lastJobWas(15);
        $this->incidentIs(HealthIssue::Delayed);
        $this->expectsReport(QueueHealthException::class);

        Mail::shouldReceive('raw')->once()->withArgs(fn (string $text) => str_contains($text, 'unresponsive'));

        $this->artisan('queue-health:check')->assertSuccessful();

        $this->assertSame(HealthIssue::Down, (new AlertFlag)->read()->issue);
    }

    public function test_status_passes_while_busy_and_fails_once_delayed(): void
    {
        $this->heartbeatWas(30);
        $this->lastJobWas(1);

        $this->artisan('queue-health:status')
            ->expectsOutputToContain('busy, jobs are finishing')
            ->expectsOutputToContain('2024-01-15T09:59:00+00:00')
            ->expectsOutputToContain('60 minutes, while jobs keep finishing')
            ->assertSuccessful();

        $this->heartbeatWas(60);

        $this->artisan('queue-health:status')
            ->expectsOutputToContain('delayed, jobs are finishing')
            ->assertFailed();
    }

    public function test_alerts_when_heartbeats_land_but_waited_too_long(): void
    {
        $this->heartbeatWas(1, waited: 120);
        $this->lastJobWas(1);
        $this->expectsReport(QueueHealthException::class);

        Mail::shouldReceive('raw')->once()->withArgs(fn (string $text) => str_contains($text, 'running 120 minutes behind'));

        $this->artisan('queue-health:check')->assertSuccessful();
        $this->artisan('queue-health:status')
            ->expectsOutputToContain('delayed, jobs are finishing')
            ->assertFailed();
    }

    public function test_a_delay_stays_open_until_the_wait_drops(): void
    {
        $this->incidentIs(HealthIssue::Delayed);
        $this->heartbeatWas(1, waited: 60);

        Mail::shouldReceive('raw')->once()->withArgs(fn (string $text) => str_contains($text, 'back under the delay threshold'));

        $this->artisan('queue-health:check')->assertSuccessful();
        $this->assertSame(HealthIssue::Delayed, (new AlertFlag)->read()->issue);

        $this->heartbeatWas(1, waited: 59);

        $this->artisan('queue-health:check')->assertSuccessful();
        $this->assertNull((new AlertFlag)->read());
    }

    public function test_an_outage_becomes_a_delay_when_the_heartbeat_lands_too_late(): void
    {
        $this->incidentIs(HealthIssue::Down);
        $this->heartbeatWas(1, waited: 120);
        $this->expectsReport(QueueHealthException::class);

        Mail::shouldReceive('raw')->once()->withArgs(fn (string $text) => str_contains($text, 'behind'));

        $this->artisan('queue-health:check')->assertSuccessful();
        $this->assertSame(HealthIssue::Delayed, (new AlertFlag)->read()->issue);
    }

    public function test_a_busy_queue_without_any_heartbeat_is_delayed_and_not_missing_a_worker(): void
    {
        $this->expectsReport(QueueHealthException::class);
        $mails = [];
        Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$mails) {
            $mails[] = $text;
        });

        $this->lastJobWas(0);
        $this->artisan('queue-health:check')->assertSuccessful();

        Carbon::setTestNow('2024-01-15 10:55:00');
        $this->lastJobWas(1);
        $this->artisan('queue-health:check')->assertSuccessful();
        $this->artisan('queue-health:status')->expectsOutputToContain('busy, jobs are finishing')->assertSuccessful();
        $this->assertSame([], $mails);

        Carbon::setTestNow('2024-01-15 11:00:00');
        $this->artisan('queue-health:check')->assertSuccessful();
        $this->artisan('queue-health:check')->assertSuccessful();
        $this->artisan('queue-health:status')->expectsOutputToContain('delayed, jobs are finishing')->assertFailed();
        $this->assertCount(1, $mails);
        $this->assertStringContainsString('running 60 minutes behind', $mails[0]);
    }

    public function test_alerts_at_once_when_the_worker_dies_before_the_first_heartbeat_of_a_delayed_queue(): void
    {
        $this->incidentIs(HealthIssue::Delayed);
        $this->lastJobWas(10);
        $this->expectsReport(QueueHealthException::class);

        Mail::shouldReceive('raw')->once()->withArgs(fn (string $text) => str_contains($text, 'any heartbeat in 20 minutes'));

        $this->artisan('queue-health:check')->assertSuccessful();
        $this->assertSame(HealthIssue::NoHeartbeat, (new AlertFlag)->read()->issue);
    }

    private function heartbeatWas(int $minutesAgo, int $waited = 0): void
    {
        $this->minutesAgo($minutesAgo, fn () => (new Heartbeat)->write(now()->subMinutes($waited)));
    }

    private function lastJobWas(int $minutesAgo): void
    {
        $this->minutesAgo($minutesAgo, fn () => (new WorkerActivity)->write());
    }

    private function incidentIs(HealthIssue $issue): void
    {
        (new AlertFlag)->write(new AlertState($issue, now()->subMinutes(20), now()->subMinutes(20), 1));
    }

    private function minutesAgo(int $minutes, callable $callback): void
    {
        $now = Carbon::now();
        Carbon::setTestNow($now->copy()->subMinutes($minutes));
        $callback();
        Carbon::setTestNow($now);
    }
}
