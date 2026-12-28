<?php

namespace TheRealEdatta\QueueHealthCheck\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use TheRealEdatta\QueueHealthCheck\Enums\HealthIssue;
use TheRealEdatta\QueueHealthCheck\Events\QueueHealthy;
use TheRealEdatta\QueueHealthCheck\Events\QueueUnhealthy;
use TheRealEdatta\QueueHealthCheck\Exceptions\QueueHealthException;
use TheRealEdatta\QueueHealthCheck\Jobs\QueueHealthCheckJob;
use TheRealEdatta\QueueHealthCheck\Support\AlertFlag;
use TheRealEdatta\QueueHealthCheck\Support\AlertState;
use TheRealEdatta\QueueHealthCheck\Support\Heartbeat;
use TheRealEdatta\QueueHealthCheck\Support\Settings;
use TheRealEdatta\QueueHealthCheck\Support\WorkerActivity;
use Throwable;

class QueueHealthCheckCommand extends Command
{
    protected $signature = 'queue-health:check';

    protected $description = 'Check queue health via heartbeat and alert if unresponsive';

    public function __construct(
        private Heartbeat $heartbeat,
        private AlertFlag $flag,
        private WorkerActivity $activity,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! Settings::enabled() || Settings::recipients() === []) {
            return self::SUCCESS;
        }

        if (Settings::connectionDriver() === 'sync') {
            $this->error('queue-health cannot monitor anything: the queue connection uses the sync driver.');

            // only the run that raises the alert fails, so a lasting misconfiguration
            // does not turn every scheduled run red once it has been reported.
            return $this->handleIssue(HealthIssue::SyncDriver) ? self::FAILURE : self::SUCCESS;
        }

        $this->checkLastHeartbeat();

        QueueHealthCheckJob::dispatch()
            ->onConnection(Settings::connection())
            ->onQueue(Settings::queue());

        return self::SUCCESS;
    }

    private function checkLastHeartbeat(): void
    {
        $lastHeartbeat = $this->heartbeat->lastSeenAt();

        if ($lastHeartbeat === null) {
            $this->checkMissingHeartbeat();

            return;
        }

        $secondsSince = (int) $lastHeartbeat->diffInSeconds(now());

        // heartbeats keep landing every few minutes on a queue that is hours behind,
        // so the age of the last one says nothing about how long it had to wait.
        $secondsBehind = max($secondsSince, $this->heartbeat->waitedSeconds());
        $isDelayed = $secondsBehind >= Settings::delayedThresholdSeconds();
        $minutesBehind = intdiv($secondsBehind, 60);

        if ($secondsSince < Settings::downThresholdSeconds()) {
            $isDelayed
                ? $this->handleIssue(HealthIssue::Delayed, $minutesBehind)
                : $this->handleRecovery();

            return;
        }

        if (! $this->activity->isRecent()) {
            $this->handleIssue(HealthIssue::Down, intdiv($secondsSince, 60));

            return;
        }

        // the worker came back and is catching up: the incident stays open, without
        // repeating its alert, until a heartbeat lands.
        if ($this->flag->read()?->issue === HealthIssue::Down) {
            return;
        }

        if ($isDelayed) {
            $this->handleIssue(HealthIssue::Delayed, $minutesBehind);
        }
    }

    /**
     * Without a heartbeat to measure from, the open incident keeps the time: it is
     * carried over when the issue changes so the wait is not counted from zero.
     */
    private function checkMissingHeartbeat(): void
    {
        $state = $this->flag->read();

        if (! $this->activity->isRecent()) {
            if ($state?->issue === HealthIssue::Delayed) {
                $this->flag->write(new AlertState(HealthIssue::NoHeartbeat, $state->detectedAt, null, 0));
            }

            $this->handleIssue(HealthIssue::NoHeartbeat);

            return;
        }

        if ($state?->issue === HealthIssue::Delayed) {
            $this->handleIssue(HealthIssue::Delayed);

            return;
        }

        if ($state?->issue !== HealthIssue::NoHeartbeat) {
            $this->handleIssue(HealthIssue::NoHeartbeat);

            return;
        }

        // already alerted: the worker started late and is catching up.
        if ($state->alertCount > 0) {
            return;
        }

        if ($state->detectedAt->diffInSeconds(now()) >= Settings::delayedThresholdSeconds()) {
            $this->raiseAlert(new AlertState(HealthIssue::Delayed, $state->detectedAt, null, 0), null);
        }
    }

    private function handleIssue(HealthIssue $issue, ?int $minutesSince = null): bool
    {
        $state = $this->flag->read();

        if ($state === null || $state->issue !== $issue) {
            $state = new AlertState($issue, now(), null, 0);

            if ($issue->needsGracePeriod()) {
                $this->flag->write($state);

                return false;
            }

            $this->raiseAlert($state, $minutesSince);

            return true;
        }

        if ($state->alertCount === 0) {
            if ($state->detectedAt->diffInSeconds(now()) < Settings::downThresholdSeconds()) {
                return false;
            }

            $this->raiseAlert($state, $minutesSince);

            return true;
        }

        $nextAlertInMinutes = Settings::nextAlertIntervalMinutes($state->alertCount);

        if ($nextAlertInMinutes === null) {
            return false;
        }

        $thresholdSecondsForRepeat = ($nextAlertInMinutes * 60) - 30;

        if ($state->alertedAt->diffInSeconds(now()) < $thresholdSecondsForRepeat) {
            return false;
        }

        $this->raiseAlert($state, $minutesSince);

        return true;
    }

    private function handleRecovery(): void
    {
        $state = $this->flag->read();

        $this->flag->delete();

        if ($state === null) {
            return;
        }

        $downtimeMinutes = (int) floor($state->detectedAt->diffInSeconds(now()) / 60);

        event(new QueueHealthy($state->issue, $downtimeMinutes, $this->hostname()));

        $this->sendRecoveryMail($state->issue, $downtimeMinutes);
    }

    private function raiseAlert(AlertState $state, ?int $minutesSince): void
    {
        $minutes = $minutesSince ?? (int) floor($state->detectedAt->diffInSeconds(now()) / 60);

        report(new QueueHealthException(
            $this->alertMessage($state->issue, $minutes).' on '.$this->hostname()
        ));

        $this->flag->write(new AlertState(
            $state->issue,
            $state->detectedAt,
            now(),
            $state->alertCount + 1,
        ));

        event(new QueueUnhealthy($state->issue, $minutes, $state->alertCount + 1, $this->hostname()));

        $this->sendAlertMail($state->issue, $minutes);
    }

    private function alertMessage(HealthIssue $issue, int $minutes): string
    {
        return match ($issue) {
            HealthIssue::NoHeartbeat => "Queue worker has not written any heartbeat in {$minutes} minutes",
            HealthIssue::Down => "Queue worker has been unresponsive for {$minutes} minutes",
            HealthIssue::Delayed => "Queue worker is processing jobs but is running {$minutes} minutes behind",
            HealthIssue::SyncDriver => 'Queue health cannot be monitored because the queue connection uses the sync driver',
        };
    }

    private function sendAlertMail(HealthIssue $issue, int $minutes): void
    {
        $subject = match ($issue) {
            HealthIssue::NoHeartbeat => 'ALERT: Queue worker is not running',
            HealthIssue::Down => 'ALERT: Queue worker unresponsive',
            HealthIssue::Delayed => 'WARNING: Queue is running behind',
            HealthIssue::SyncDriver => 'WARNING: Queue health is not being monitored',
        };

        $detail = $issue === HealthIssue::SyncDriver
            ? 'Point the monitored connection at a real queue driver and run a worker.'
            : 'Last heartbeat: '.($this->heartbeat->lastSeenAt()?->toIso8601String() ?? 'never')
                ."\nLast finished job: ".($this->activity->lastSeenAt()?->toIso8601String() ?? 'never');

        $this->sendMail($subject, '⚠️ '.$this->alertMessage($issue, $minutes).".\n\n"
            .$detail."\nServer: ".$this->hostname());
    }

    private function sendRecoveryMail(HealthIssue $issue, int $downtimeMinutes): void
    {
        [$subject, $status] = match ($issue) {
            HealthIssue::NoHeartbeat => ['OK: Queue worker is running', '✅ Queue worker is running and health monitoring is now active.'],
            HealthIssue::Down => ['RECOVERED: Queue worker is back', '✅ Queue worker has recovered and is working normally.'],
            HealthIssue::Delayed => ['RECOVERED: Queue is no longer delayed', '✅ The queue is back under the delay threshold.'],
            HealthIssue::SyncDriver => ['OK: Queue health is being monitored again', '✅ The queue connection no longer uses the sync driver.'],
        };

        $downtime = $issue === HealthIssue::Down
            ? "Downtime: {$downtimeMinutes} minutes\n"
            : '';

        $this->sendMail($subject, $status."\n\n".$downtime.'Server: '.$this->hostname());
    }

    private function sendMail(string $subject, string $body): void
    {
        $recipients = Settings::recipients();

        try {
            Mail::raw($body, function ($message) use ($recipients, $subject) {
                $message->to($recipients)
                    ->subject('['.config('app.name').'] '.$subject);
            });
        } catch (Throwable $e) {
            report($e);
            $this->error('queue-health could not send the email: '.$e->getMessage());
        }
    }

    private function hostname(): string
    {
        return gethostname() ?: 'unknown';
    }
}
