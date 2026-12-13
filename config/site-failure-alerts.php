<?php

return [

    /*
    | Who gets the alerts. Comma-separated. Without it, alerts go to the log only.
    */
    'recipients' => env('SITE_FAILURE_ALERTS_TO', ''),

    /*
    | Turn the whole watch off without removing the package.
    */
    'enabled' => env('SITE_FAILURE_ALERTS_ENABLED', true),

    /*
    | The checks and their thresholds. A check that cannot be measured in this application
    | (no database queue, no failed_jobs table, no APP_URL) is skipped, never alarmed.
    */
    'checks' => [
        'enabled' => [
            'scheduler' => true,
            'queue'     => true,
            'failed'    => true,
            'mail'      => true,
            'home'      => true,
        ],
        'scheduler_minutes' => 15,   // the scheduler has not run for this long
        'queue_minutes'     => 30,   // the oldest waiting job is this old (database queue)
        'queue_size'        => 1000, // this many jobs are waiting (any driver)
        'failed_24h'        => 1,    // this many jobs failed in the last 24 hours
        'mail_failed_min'   => 1,    // this many e-mails failed in the last 24 hours
    ],

    /*
    | Which queue to watch. Defaults to the default connection and its default queue.
    */
    'queue' => [
        'connection' => env('SITE_FAILURE_ALERTS_QUEUE_CONNECTION'),
        'name'       => env('SITE_FAILURE_ALERTS_QUEUE_NAME'),
    ],

    /*
    | The page to open for the "blank or not answering" check. Defaults to APP_URL.
    */
    'home_url'   => env('SITE_FAILURE_ALERTS_HOME_URL'),
    'verify_tls' => env('SITE_FAILURE_ALERTS_VERIFY_TLS', true),

    /*
    | If the scheduler itself stops, nothing scheduled can notice. So, at most once every this
    | many minutes, a normal web request looks at the scheduler's last heartbeat — after the
    | response — and runs the checks only when the scheduler has gone quiet. 0 turns it off.
    */
    'web_fallback_minutes' => 15,

    /*
    | Where the watch keeps its small files (state, heartbeat, lock). Nothing personal is stored.
    */
    'storage_path' => null, // null = storage/app/site-failure-alerts
];
