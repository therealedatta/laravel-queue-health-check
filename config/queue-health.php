<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Monitoring Switch
    |--------------------------------------------------------------------------
    |
    | Set to false and the scheduled check is never registered and never runs.
    | The manual commands, queue-health:status and queue-health:test, keep
    | working so you can still inspect and probe the queue by hand.
    |
    */
    'enabled' => env('QUEUE_HEALTH_ENABLED', true),

    'alert_email' => env('QUEUE_HEALTH_ALERT_EMAIL'),
    'check_interval_minutes' => env('QUEUE_HEALTH_CHECK_INTERVAL', 5),

    /*
    |--------------------------------------------------------------------------
    | Delayed Queue Threshold (minutes)
    |--------------------------------------------------------------------------
    |
    | The heartbeat waits its turn behind every other job. While the worker keeps
    | finishing jobs, a late heartbeat means a busy queue and not a dead worker,
    | so the alert waits until the queue is this far behind.
    |
    */
    'delayed_after_minutes' => env('QUEUE_HEALTH_DELAYED_AFTER', 60),

    /*
    |--------------------------------------------------------------------------
    | State Directory
    |--------------------------------------------------------------------------
    |
    | Where the heartbeat, the last activity and the alert flag are kept. Defaults to
    | storage/app/queue-health, deliberately away from storage/logs: anything
    | that prunes logs would take the heartbeat with it, and a missing
    | heartbeat reads as a queue that never started.
    |
    */
    'storage_path' => env('QUEUE_HEALTH_STORAGE_PATH'),

    /*
    |--------------------------------------------------------------------------
    | Monitored Connection And Queue
    |--------------------------------------------------------------------------
    |
    | The heartbeat is sent through the application default connection and queue
    | unless these are set. Set them to monitor a specific worker.
    |
    */
    'connection' => env('QUEUE_HEALTH_CONNECTION'),
    'queue' => env('QUEUE_HEALTH_QUEUE'),

    /*
    |--------------------------------------------------------------------------
    | Alert Repeat Interval (minutes)
    |--------------------------------------------------------------------------
    |
    | Controls how often alerts are re-sent while the queue remains down.
    |
    | - null: send only one alert per incident (default)
    | - integer: re-send every N minutes (e.g. 60 = every hour)
    | - comma-separated string: backoff schedule in minutes (e.g. "5,15,30,60")
    |   The first alert is always immediate. Subsequent alerts follow the
    |   schedule, and the last value repeats indefinitely.
    |
    */
    'alert_repeat_interval' => env('QUEUE_HEALTH_ALERT_REPEAT_INTERVAL'),
];
