<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    // Queue NAME for background agent turns (ADR-0024 §4) — the `agents`
    // connection below carries it; agent jobs read this instead of a literal.
    'agents_queue' => env('AGENTS_QUEUE', 'agents'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION', 'mysql'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 90),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        // Default app queue once QUEUE_CONNECTION=redis (Horizon `supervisor-1`
        // + `provisioning`). retry_after MUST exceed the longest job timeout on
        // this connection (default queue max 600s; provisioning 600s) so a job
        // still running is never re-reserved by a second Horizon worker and run
        // twice. 720 leaves a margin above 600.
        'redis' => [
            // Driver is env-overridable (like `bulk`/`agents` below) so the test
            // suite can force the lane connections to `sync` — a laned Crucial/
            // Interactive/Provisioning job then runs inline exactly as it did on
            // the default `sync` connection before ADR-0041 pinned it to a lane.
            'driver' => env('REDIS_QUEUE_DRIVER', 'redis'),
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 720),
            'block_for' => null,
            'after_commit' => false,
        ],

        // Bulk lane (ADR-0041 §F, gatekeeper round): its own Redis connection
        // because it inherits the deterministic-pipeline fan-out jobs
        // (RunSubjectResearch/RunConceptDevelopment/RunFirstPlanPipeline/
        // RunTrendResearch, ≤1800s, no explicit $timeout). On the shared `redis`
        // connection (retry_after 720) any of them running past 720s would be
        // re-reserved and double-run mid-flight — an expensive side-effecting
        // research turn twice. retry_after 1860 mirrors `agents` and sits above
        // the Bulk supervisor timeout (1800).
        'bulk' => [
            'driver' => env('BULK_QUEUE_DRIVER', 'redis'),
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('BULK_QUEUE', 'bulk'),
            'retry_after' => (int) env('BULK_QUEUE_RETRY_AFTER', 1860),
            'block_for' => null,
            'after_commit' => false,
        ],

        // Background agent turns (ADR-0024 §4): a dedicated Redis-backed
        // queue, Horizon-supervised (config/horizon.php `agents` supervisor).
        // retry_after sits above the 30-min queued-turn ceiling (PRD Pinned
        // defaults) so a still-running turn is never handed to a second
        // worker. Jobs opt in explicitly via ->onConnection('agents').
        'agents' => [
            'driver' => env('AGENTS_QUEUE_DRIVER', 'redis'),
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'table' => 'jobs', // used by the database driver only (local dev)
            'queue' => env('AGENTS_QUEUE', 'agents'),
            'retry_after' => (int) env('AGENTS_QUEUE_RETRY_AFTER', 1860),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => 'failed_jobs',
    ],

];
