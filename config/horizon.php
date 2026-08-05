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
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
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
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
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
            'job' => 24,
            'queue' => 24,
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
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            // Fallback timeout for default-queue jobs that don't set their own
            // $timeout; matches the retired `queue:work database` daemon's
            // --timeout=300. Must stay < the redis connection retry_after (720).
            'timeout' => 300,
            'nice' => 0,
        ],

        // Employee provisioning (ProvisionEmployee, ->onQueue('provisioning')).
        // Its own supervisor so a slow VM provision can't starve default-queue
        // work, and vice versa. tries = 2 matches the retired provisioning
        // `queue:work database` daemon; timeout 600 = the job's own $timeout and
        // stays < the redis connection retry_after (720).
        'provisioning' => [
            'connection' => 'redis',
            'queue' => ['provisioning'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'size',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 2,
            'timeout' => 600,
            'nice' => 0,
        ],

        // Agent turns under admission control (ADR-0024 §4; ADR-0041 §C/§F).
        // ONE supervisor spanning TWO band queues drained in priority order —
        // `agents-interactive` before `agents-scheduled` — so a user-awaited turn
        // beats a scheduled one for a free worker (the reserved floors on top of
        // this live in the TurnAdmission seam, not here).
        //
        // balance = false (fixed processes) is mandatory, not a tuning choice
        // (ENG-810/819): `auto`/`simple` can force-kill an in-progress worker on
        // scale-down — fatal for a 30-min non-preemptible turn — AND split the
        // queue list into per-queue pools that ignore order, so only `false`
        // both keeps every worker alive and honours the band priority.
        //
        // timeout = the 30-min queued-turn ceiling (< agents connection
        // retry_after 1860, so a still-running turn is never re-reserved); the
        // in-process band wall clocks (chat 600 / scheduled 1800) are enforced by
        // the runner's TurnClock. tries = 1 because a failed turn fails visibly
        // (ADR §3) — retries are decided inside the runtime (side-effect-aware,
        // ADR §4), never by blind job re-runs.
        'agents' => [
            'connection' => 'agents',
            'queue' => ['agents-interactive', 'agents-scheduled'],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 1800,
            'nice' => 0,
        ],

        // ADR-0041 §F lanes. Shipped before any job routes to them (Build 1
        // plumbing). Interactive/Crucial ride the shared `redis` connection
        // (retry_after 720) — their jobs are short and fast recovery is
        // preferred — so their timeouts stay well under 720. Bulk rides its own
        // `bulk` connection (retry_after 1860) because it inherits the ≤1800s
        // pipeline fan-out; timeout 1800 < 1860 keeps the no-double-run rail.
        // maxProcesses + timeout are env knobs, tuned live after cutover.
        'interactive' => [
            'connection' => 'redis',
            'queue' => ['interactive'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'size',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => (int) env('INTERACTIVE_QUEUE_TIMEOUT', 300),
            'nice' => 0,
        ],

        'crucial' => [
            'connection' => 'redis',
            'queue' => ['crucial'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'size',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => (int) env('CRUCIAL_QUEUE_TIMEOUT', 300),
            'nice' => 0,
        ],

        'bulk' => [
            'connection' => 'bulk',
            'queue' => ['bulk'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'size',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => (int) env('BULK_QUEUE_TIMEOUT', 1800),
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'provisioning' => [
                'maxProcesses' => (int) env('PROVISIONING_QUEUE_MAX_PROCESSES', 3),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'agents' => [
                'maxProcesses' => (int) env('AGENTS_QUEUE_MAX_PROCESSES', 8),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            // ADR-0041 §F provisional prod allocation (env knobs; tuned live).
            'interactive' => [
                'maxProcesses' => (int) env('INTERACTIVE_QUEUE_MAX_PROCESSES', 4),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'crucial' => [
                'maxProcesses' => (int) env('CRUCIAL_QUEUE_MAX_PROCESSES', 4),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'bulk' => [
                'maxProcesses' => (int) env('BULK_QUEUE_MAX_PROCESSES', 8),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
            'provisioning' => [
                'maxProcesses' => 1,
            ],
            'agents' => [
                'maxProcesses' => 2,
            ],
            'interactive' => [
                'maxProcesses' => 1,
            ],
            'crucial' => [
                'maxProcesses' => 1,
            ],
            'bulk' => [
                'maxProcesses' => 2,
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
