<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug((string) env('APP_NAME', 'maildun'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Instance Operators
    |--------------------------------------------------------------------------
    |
    | Accounts with one of these verified addresses may open Horizon outside
    | local development and the System Check settings page, which shows the
    | deployment diagnostics and the Maildun update status.
    |
    */

    'allowed_emails' => array_values(array_filter(array_map(
        fn (string $email): string => Str::lower(trim($email)),
        explode(',', (string) env('HORIZON_ALLOWED_EMAILS', '')),
    ))),

    'notifications' => [
        'mail' => env('HORIZON_NOTIFICATION_EMAIL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => (int) env('HORIZON_DEFAULT_WAIT_SECONDS', 60),
        'redis:'.env('MAIL_TRACKING_QUEUE', 'tracking') => (int) env('HORIZON_TRACKING_WAIT_SECONDS', 15),
        'redis:'.env('MAIL_TRANSACTIONAL_QUEUE', 'transactional') => (int) env('HORIZON_TRANSACTIONAL_WAIT_SECONDS', 30),
        'redis:'.env('MAIL_CAMPAIGN_QUEUE', 'campaigns') => (int) env('HORIZON_CAMPAIGN_WAIT_SECONDS', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => (int) env('HORIZON_METRICS_SNAPSHOTS', 288),
            'queue' => (int) env('HORIZON_METRICS_SNAPSHOTS', 288),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        // Everything but campaign and transactional sends: automations
        // (including their email sends), media, segment syncing.
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 1000,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // First-party tracking is latency-sensitive and recoverable from its
        // durable database event, so it gets a small dedicated worker pool.
        'supervisor-tracking' => [
            'connection' => 'redis',
            'queue' => [env('MAIL_TRACKING_QUEUE', 'tracking')],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 1000,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 30,
            'nice' => 0,
        ],

        // Transactional mail is user-facing and latency-sensitive, so it gets
        // its own pool rather than queueing behind a campaign.
        //
        // An idle worker checks its queue every "sleep" seconds, and the
        // default of 3 left a password reset waiting up to 3 s on a quiet
        // pool. "maxJobs" is high because each restart drops the worker's
        // reused SES connection; "memory" still recycles a leaking worker.
        'supervisor-transactional' => [
            'connection' => 'redis',
            'queue' => [env('MAIL_TRANSACTIONAL_QUEUE', 'transactional')],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 20000,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'sleep' => 0.5,
            'nice' => 0,
        ],

        // Campaign sends. Scale this pool to your provider's quota; raising it
        // above what MAIL_RATE_LIMIT_PER_SECOND allows just adds workers that
        // wait for a slot.
        //
        // A worker sends about 8 to 15 messages a second, so at 1,000 jobs it
        // restarted every minute or two, paying for a framework boot and a
        // new SES connection each time. "memory" still recycles a leaking one.
        'supervisor-campaigns' => [
            'connection' => 'redis',
            'queue' => [env('MAIL_CAMPAIGN_QUEUE', 'campaigns')],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 20000,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'sleep' => 1,
            'nice' => 5,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => (int) env('HORIZON_DEFAULT_MAX_PROCESSES', 6),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],

            'supervisor-tracking' => [
                'minProcesses' => 1,
                'maxProcesses' => (int) env('HORIZON_TRACKING_MAX_PROCESSES', 4),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],

            'supervisor-transactional' => [
                'minProcesses' => 1,
                'maxProcesses' => (int) env('HORIZON_TRANSACTIONAL_MAX_PROCESSES', 6),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],

            // A campaign arrives as a burst. Adding three workers per step
            // reaches ten in about nine seconds instead of twenty-seven.
            'supervisor-campaigns' => [
                'maxProcesses' => (int) env('HORIZON_CAMPAIGN_MAX_PROCESSES', 10),
                'balanceMaxShift' => 3,
                'balanceCooldown' => 3,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],

            'supervisor-tracking' => [
                'maxProcesses' => 2,
            ],

            'supervisor-transactional' => [
                'maxProcesses' => 2,
            ],

            'supervisor-campaigns' => [
                'maxProcesses' => 3,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
