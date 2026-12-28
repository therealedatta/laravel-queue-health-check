<?php

namespace TheRealEdatta\QueueHealthCheck\Listeners;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use TheRealEdatta\QueueHealthCheck\Support\Settings;
use TheRealEdatta\QueueHealthCheck\Support\WorkerActivity;
use Throwable;

/**
 * Registered as a singleton: a worker is one long process, so the time of the
 * last write is enough to avoid touching the disk on every job.
 */
class RecordWorkerActivity
{
    private const SECONDS_BETWEEN_WRITES = 10;

    private ?CarbonInterface $recordedAt = null;

    private bool $failureReported = false;

    public function __construct(
        private WorkerActivity $activity,
        private QueueFactory $queues,
    ) {}

    /**
     * Runs inside the worker right after somebody else's job, so nothing that goes
     * wrong here may escape: the worker would count it as a failure of that job.
     */
    public function handle(JobProcessed|JobExceptionOccurred $event): void
    {
        if ($this->recordedAt !== null && $this->recordedAt->diffInSeconds(now()) < self::SECONDS_BETWEEN_WRITES) {
            return;
        }

        try {
            if (! Settings::enabled() || Settings::recipients() === [] || ! $this->isMonitored($event)) {
                return;
            }

            $this->recordedAt = now();
            $this->activity->write();
        } catch (Throwable $e) {
            if (! $this->failureReported) {
                $this->failureReported = true;
                report($e);
            }
        }
    }

    private function isMonitored(JobProcessed|JobExceptionOccurred $event): bool
    {
        if ($event->connectionName !== Settings::connectionName()) {
            return false;
        }

        $queue = Settings::queueName();

        if ($event->job->getQueue() === $queue) {
            return true;
        }

        // some drivers name the queue their own way on the job, SQS by its full URL.
        $connection = $this->queues->connection($event->connectionName);

        return method_exists($connection, 'getQueue')
            && $event->job->getQueue() === $connection->getQueue($queue);
    }
}
