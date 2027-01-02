<?php

return [
    'queue' => [
        // The default store to use (redis, database, sqs, null)
        'default' => $_ENV['QUEUE_DEFAULT'] ?? 'redis',

        // Core queue behavior
        'settings' => [
            'default_queue'      => $_ENV['QUEUE_DEFAULT_QUEUE'] ?? 'default',
            'failed_queue'       => $_ENV['QUEUE_FAILED_QUEUE'] ?? 'failed',
            'queue_prefix'       => $_ENV['QUEUE_PREFIX'] ?? 'ml_queue',
            'retry_after'        => $_ENV['QUEUE_RETRY_AFTER'] ?? 90,
            'visibility_timeout' => $_ENV['QUEUE_VISIBILITY_TIMEOUT'] ?? 300,
            'max_attempts'       => $_ENV['QUEUE_MAX_ATTEMPTS'] ?? 3,
            'path'     => $_ENV['QUEUE_VIEW_PATH'] ?? 'ml-queue',
        ],

        // Queue drivers
        'stores' => [
            'redis' => [
                'host'     => $_ENV['REDIS_HOST'] ?? '127.0.0.1',
                'port'     => $_ENV['REDIS_PORT'] ?? 6379,
                'username' => $_ENV['REDIS_USERNAME'] ?? null,
                'password' => $_ENV['REDIS_PASSWORD'] ?? null,
                'database' => $_ENV['REDIS_DATABASE'] ?? 0,
                'timeout'  => $_ENV['REDIS_TIMEOUT'] ?? 2.0,
            ],

            'null' => [],

            'database' => [
                'table' => $_ENV['QUEUE_DATABASE_TABLE'] ?? 'jobs',
                'failed_table' => $_ENV['QUEUE_DATABASE_FAILED_TABLE'] ?? 'failed_jobs',
            ],

            // Needs aws/aws-sdk-php. Leave the keys empty to use the role of the server.
            'sqs' => [
                'region'     => $_ENV['AWS_DEFAULT_REGION'] ?? 'us-east-1',
                'key'        => $_ENV['AWS_ACCESS_KEY_ID'] ?? null,
                'secret'     => $_ENV['AWS_SECRET_ACCESS_KEY'] ?? null,
                'token'      => $_ENV['AWS_SESSION_TOKEN'] ?? null,
                'endpoint'   => $_ENV['QUEUE_SQS_ENDPOINT'] ?? null,
                'url_prefix' => $_ENV['QUEUE_SQS_URL_PREFIX'] ?? null,
                'wait_time'  => $_ENV['QUEUE_SQS_WAIT_TIME'] ?? 1,
            ],
        ],
    ]
];
