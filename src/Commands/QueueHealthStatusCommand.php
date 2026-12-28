<?php

namespace TheRealEdatta\QueueHealthCheck\Commands;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use TheRealEdatta\QueueHealthCheck\Enums\HealthIssue;
use TheRealEdatta\QueueHealthCheck\Support\AlertFlag;
use TheRealEdatta\QueueHealthCheck\Support\AlertState;
use TheRealEdatta\QueueHealthCheck\Support\Heartbeat;
use TheRealEdatta\QueueHealthCheck\Support\Settings;
use TheRealEdatta\QueueHealthCheck\Support\WorkerActivity;

class QueueHealthStatusCommand extends Command
{
    protected $signature = 'queue-health:status';

    protected $description = 'Show what the queue health monitor currently knows, without sending or queueing anything';

    public function __construct(
        private Heartbeat $heartbeat,
        private AlertFlag $flag,
        private WorkerActivity $activity,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $recipients = Settings::recipients();
        $lastSeenAt = $this->heartbeat->lastSeenAt();
        $state = $this->flag->read();
        $disabled = ! Settings::enabled();
        $issue = $disabled ? null : $this->currentIssue($lastSeenAt);
        $unhealthy = ! $disabled && $this->isUnhealthy($issue, $state, $lastSeenAt);

        $this->table(['Item', 'Value'], [
            ['Status', $disabled ? 'monitoring is disabled' : $this->statusLabel($issue, $unhealthy)],
            ['Recipients', $recipients === [] ? 'not configured, alerting is disabled' : implode(', ', $recipients)],
            ['Connection', Settings::connectionName().' ('.(Settings::connectionDriver() ?? 'unknown driver').')'],
            ['Queue', Settings::queueName()],
            ['State directory', Settings::storagePath()],
            ['Last heartbeat', $this->moment($lastSeenAt)],
            ['Last heartbeat waited', intdiv($this->heartbeat->waitedSeconds(), 60).' minutes in the queue'],
            ['Last finished job', $this->moment($this->activity->lastSeenAt())],
            ['Considered down after', (Settings::checkIntervalMinutes() * 2).' minutes without a heartbeat'],
            ['Considered delayed after', Settings::delayedAfterMinutes().' minutes, while jobs keep finishing'],
            ['Open incident', $this->incidentLabel($state)],
            ['Next alert', $this->nextAlertLabel($state)],
        ]);

        return $unhealthy ? self::FAILURE : self::SUCCESS;
    }

    /**
     * A missing heartbeat is still normal on a fresh install, so the command only
     * fails once the grace period the check command itself waits has passed. That
     * keeps it usable as a deploy gate on the very first run. A busy queue is given
     * the same margin the check command gives it before alerting.
     */
    private function isUnhealthy(?HealthIssue $issue, ?AlertState $state, ?CarbonInterface $lastSeenAt): bool
    {
        if ($issue === null) {
            return false;
        }

        if ($issue === HealthIssue::Delayed) {
            return $this->secondsBehind($state, $lastSeenAt) >= Settings::delayedThresholdSeconds();
        }

        if ($issue !== HealthIssue::NoHeartbeat) {
            return true;
        }

        if ($state === null || $state->issue !== HealthIssue::NoHeartbeat) {
            return false;
        }

        return $state->alertCount > 0
            || $state->detectedAt->diffInSeconds(now()) >= Settings::downThresholdSeconds();
    }

    private function currentIssue(?CarbonInterface $lastSeenAt): ?HealthIssue
    {
        if (Settings::connectionDriver() === 'sync') {
            return HealthIssue::SyncDriver;
        }

        if ($lastSeenAt === null) {
            return $this->activity->isRecent() ? HealthIssue::Delayed : HealthIssue::NoHeartbeat;
        }

        if ($lastSeenAt->diffInSeconds(now()) >= Settings::downThresholdSeconds()) {
            return $this->activity->isRecent() ? HealthIssue::Delayed : HealthIssue::Down;
        }

        return $this->heartbeat->waitedSeconds() >= Settings::delayedThresholdSeconds()
            ? HealthIssue::Delayed
            : null;
    }

    /**
     * Before the first heartbeat, the wait counts from when the check first missed it.
     */
    private function secondsBehind(?AlertState $state, ?CarbonInterface $lastSeenAt): int
    {
        if ($lastSeenAt !== null) {
            return max((int) $lastSeenAt->diffInSeconds(now()), $this->heartbeat->waitedSeconds());
        }

        return in_array($state?->issue, [HealthIssue::NoHeartbeat, HealthIssue::Delayed], true)
            ? (int) $state->detectedAt->diffInSeconds(now())
            : 0;
    }

    private function statusLabel(?HealthIssue $issue, bool $unhealthy): string
    {
        return match ($issue) {
            null => 'healthy',
            HealthIssue::NoHeartbeat => $unhealthy
                ? 'no heartbeat, the worker is not running'
                : 'no heartbeat yet, still within the grace period',
            HealthIssue::Down => 'unresponsive',
            HealthIssue::Delayed => $unhealthy
                ? 'delayed, jobs are finishing but the queue is running behind'
                : 'busy, jobs are finishing and the heartbeat is waiting its turn',
            HealthIssue::SyncDriver => 'not monitored, the connection uses the sync driver',
        };
    }

    private function incidentLabel(?AlertState $state): string
    {
        if ($state === null) {
            return 'none';
        }

        return $state->issue->value.' since '.$this->moment($state->detectedAt)
            .', '.$state->alertCount.' alert(s) sent';
    }

    private function nextAlertLabel(?AlertState $state): string
    {
        if ($state === null) {
            return 'nothing to alert about';
        }

        if ($state->alertCount === 0) {
            $seconds = $this->activity->isRecent()
                ? Settings::delayedThresholdSeconds()
                : Settings::downThresholdSeconds();

            return $this->moment($state->detectedAt->copy()->addSeconds($seconds));
        }

        $minutes = Settings::nextAlertIntervalMinutes($state->alertCount);

        if ($minutes === null) {
            return 'none, one alert per incident';
        }

        return $this->moment($state->alertedAt->copy()->addMinutes($minutes));
    }

    private function moment(?CarbonInterface $moment): string
    {
        if ($moment === null) {
            return 'never';
        }

        return $moment->toIso8601String().' ('.$moment->diffForHumans().')';
    }
}
