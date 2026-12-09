<?php

use App\Http\Middleware\AuthenticatePulse;
use Laravel\Pulse\Http\Middleware\Authorize;
use Laravel\Pulse\Pulse;
use Laravel\Pulse\Recorders;
use Laravel\Reverb\Pulse\Recorders\ReverbConnections;
use Laravel\Reverb\Pulse\Recorders\ReverbMessages;

$isProduction = env('APP_ENV', 'production') === 'production';

return [

    /*
    |--------------------------------------------------------------------------
    | Pulse Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain which the Pulse dashboard will be accessible from.
    | When set to null, the dashboard will reside under the same domain as
    | the application. Remember to configure your DNS entries correctly.
    |
    */

    'domain' => env('PULSE_DOMAIN', env('DOMAIN_COCKPIT', 'cockpit.sollu.test')),

    /*
    |--------------------------------------------------------------------------
    | Pulse Path
    |--------------------------------------------------------------------------
    |
    | This is the path which the Pulse dashboard will be accessible from. Feel
    | free to change this path to anything you'd like. Note that this won't
    | affect the path of the internal API that is never exposed to users.
    |
    */

    'path' => env('PULSE_PATH', 'pulse'),

    /*
    |--------------------------------------------------------------------------
    | Pulse Master Switch
    |--------------------------------------------------------------------------
    |
    | This configuration option may be used to completely disable all Pulse
    | data recorders regardless of their individual configurations. This
    | provides a single option to quickly disable all Pulse recording.
    |
    */

    'enabled' => env('PULSE_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Pulse Storage Driver
    |--------------------------------------------------------------------------
    |
    | This configuration option determines which storage driver will be used
    | while storing entries from Pulse's recorders. In addition, you also
    | may provide any options to configure the selected storage driver.
    |
    */

    'storage' => [
        'driver' => env('PULSE_STORAGE_DRIVER', 'database'),

        'trim' => [
            'keep' => env('PULSE_STORAGE_KEEP', '14 days'),
        ],

        'database' => [
            'connection' => env('PULSE_DB_CONNECTION', 'pulse'),
            'chunk' => 1000,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pulse Ingest Driver
    |--------------------------------------------------------------------------
    |
    | This configuration options determines the ingest driver that will be used
    | to capture entries from Pulse's recorders. Ingest drivers are great to
    | free up your request workers quickly by offloading the data storage.
    |
    */

    'ingest' => [
        'driver' => env('PULSE_INGEST_DRIVER', 'storage'),

        'buffer' => env('PULSE_INGEST_BUFFER', 5_000),

        'trim' => [
            'lottery' => [1, 1_000],
            'keep' => env('PULSE_INGEST_KEEP', '14 days'),
        ],

        'redis' => [
            'connection' => env('PULSE_REDIS_CONNECTION'),
            'chunk' => 1000,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pulse Cache Driver
    |--------------------------------------------------------------------------
    |
    | This configuration option determines the cache driver that will be used
    | for various tasks, including caching dashboard results, establishing
    | locks for events that should only occur on one server and signals.
    |
    */

    'cache' => env('PULSE_CACHE_DRIVER'),

    /*
    |--------------------------------------------------------------------------
    | Pulse Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will be assigned to every Pulse route, giving you the
    | chance to add your own middleware to this list or change any of the
    | existing middleware. Of course, reasonable defaults are provided.
    |
    */

    'middleware' => [
        'web',
        AuthenticatePulse::class,
        Authorize::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pulse Recorders
    |--------------------------------------------------------------------------
    |
    | The following array lists the "recorders" that will be registered with
    | Pulse, along with their configuration. Recorders gather application
    | event data from requests and tasks to pass to your ingest driver.
    |
    */

    'recorders' => [
        Recorders\CacheInteractions::class => [
            'enabled' => filter_var(env('PULSE_CACHE_INTERACTIONS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_CACHE_INTERACTIONS_SAMPLE_RATE', 0.2),
            'ignore' => [
                ...Pulse::defaultVendorCacheKeys(),
                '/^livewire-checksum-failures:.*/',
            ],
            'groups' => [
                '/^job-exceptions:.*/' => 'job-exceptions:*',
                // '/:\d+/' => ':*',
            ],
        ],

        Recorders\Exceptions::class => [
            'enabled' => filter_var(env('PULSE_EXCEPTIONS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_EXCEPTIONS_SAMPLE_RATE', 1),
            'location' => env('PULSE_EXCEPTIONS_LOCATION', true),
            'ignore' => [
                // '/^Package\\\\Exceptions\\\\/',
            ],
        ],

        Recorders\Queues::class => [
            'enabled' => filter_var(env('PULSE_QUEUES_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_QUEUES_SAMPLE_RATE', 1),
            'ignore' => [
                // '/^Package\\\\Jobs\\\\/',
            ],
        ],

        Recorders\Servers::class => [
            'enabled' => filter_var(env('PULSE_SERVERS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
            'server_name' => env('PULSE_SERVER_NAME', gethostname()),
            'directories' => explode(':', env('PULSE_SERVER_DIRECTORIES', '/')),
        ],

        Recorders\SlowJobs::class => [
            'enabled' => filter_var(env('PULSE_SLOW_JOBS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_SLOW_JOBS_SAMPLE_RATE', 1),
            'threshold' => env('PULSE_SLOW_JOBS_THRESHOLD', 1000),
            'ignore' => [
                // '/^Package\\\\Jobs\\\\/',
            ],
        ],

        Recorders\SlowOutgoingRequests::class => [
            'enabled' => filter_var(env('PULSE_SLOW_OUTGOING_REQUESTS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_SLOW_OUTGOING_REQUESTS_SAMPLE_RATE', 1),
            'threshold' => env('PULSE_SLOW_OUTGOING_REQUESTS_THRESHOLD', 1000),
            'ignore' => [
                // '#^http://127\.0\.0\.1:13714#', // Inertia SSR...
            ],
            'groups' => [
                // '#^https://api\.github\.com/repos/.*$#' => 'api.github.com/repos/*',
                // '#^https?://([^/]*).*$#' => '\1',
                // '#/\d+#' => '/*',
            ],
        ],

        Recorders\SlowQueries::class => [
            'enabled' => filter_var(env('PULSE_SLOW_QUERIES_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_SLOW_QUERIES_SAMPLE_RATE', 1),
            'threshold' => env('PULSE_SLOW_QUERIES_THRESHOLD', 500),
            'location' => env('PULSE_SLOW_QUERIES_LOCATION', true),
            'max_query_length' => env('PULSE_SLOW_QUERIES_MAX_QUERY_LENGTH'),
            'ignore' => [
                '/(["`])pulse_[\w]+?\1/', // Pulse tables...
                '/(["`])telescope_[\w]+?\1/', // Telescope tables...
            ],
        ],

        Recorders\SlowRequests::class => [
            'enabled' => filter_var(env('PULSE_SLOW_REQUESTS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_SLOW_REQUESTS_SAMPLE_RATE', 1),
            'threshold' => env('PULSE_SLOW_REQUESTS_THRESHOLD', 3000),
            'ignore' => [
                '#^/'.env('PULSE_PATH', 'pulse').'(/.*)?$#', // Pulse dashboard & auth...
                '#^/telescope#', // Telescope dashboard...
            ],
        ],

        Recorders\UserJobs::class => [
            'enabled' => filter_var(env('PULSE_USER_JOBS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_USER_JOBS_SAMPLE_RATE', 0.2),
            'ignore' => [
                // '/^Package\\\\Jobs\\\\/',
            ],
        ],

        Recorders\UserRequests::class => [
            'enabled' => filter_var(env('PULSE_USER_REQUESTS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_USER_REQUESTS_SAMPLE_RATE', 0.2),
            'ignore' => [
                '#^/'.env('PULSE_PATH', 'pulse').'(/.*)?$#', // Pulse dashboard & auth...
                '#^/telescope#', // Telescope dashboard...
            ],
        ],

        ReverbConnections::class => [
            'enabled' => filter_var(env('PULSE_REVERB_CONNECTIONS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_REVERB_CONNECTIONS_SAMPLE_RATE', 1),
        ],

        ReverbMessages::class => [
            'enabled' => filter_var(env('PULSE_REVERB_MESSAGES_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
            'sample_rate' => env('PULSE_REVERB_MESSAGES_SAMPLE_RATE', 1),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pulse Dashboard Cards
    |--------------------------------------------------------------------------
    |
    | Control visibility of each Livewire card on the Pulse dashboard via
    | environment variables without modifying Blade templates.
    |
    */

    'cards' => [
        'servers' => filter_var(env('PULSE_CARD_SERVERS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
        'usage' => filter_var(env('PULSE_CARD_USAGE_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
        'queues' => filter_var(env('PULSE_CARD_QUEUES_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
        'cache' => filter_var(env('PULSE_CARD_CACHE_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
        'slow_queries' => filter_var(env('PULSE_CARD_SLOW_QUERIES_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'reverb_connections' => filter_var(env('PULSE_CARD_REVERB_CONNECTIONS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
        'reverb_messages' => filter_var(env('PULSE_CARD_REVERB_MESSAGES_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
        'exceptions' => filter_var(env('PULSE_CARD_EXCEPTIONS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'slow_requests' => filter_var(env('PULSE_CARD_SLOW_REQUESTS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'slow_jobs' => filter_var(env('PULSE_CARD_SLOW_JOBS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'slow_outgoing_requests' => filter_var(env('PULSE_CARD_SLOW_OUTGOING_REQUESTS_ENABLED', ! $isProduction), FILTER_VALIDATE_BOOLEAN),
    ],
];
