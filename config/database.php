<?php

use Illuminate\Support\Str;

$dbEmulatePreparesEnv = env('DB_EMULATE_PREPARES');
$pgsqlEmulatePrepares = ($dbEmulatePreparesEnv !== null && $dbEmulatePreparesEnv !== '')
    ? filter_var($dbEmulatePreparesEnv, FILTER_VALIDATE_BOOLEAN)
    : ! filter_var(env('DB_PREPARED', false), FILTER_VALIDATE_BOOLEAN);

$dbTimeout = max(1, (int) env('DB_TIMEOUT', 15));
$dbDirectTimeout = max(1, (int) env('DB_DIRECT_TIMEOUT', 30));
$dbStatementTimeoutEnv = env('DB_STATEMENT_TIMEOUT_MS');
$dbLockTimeoutEnv = env('DB_LOCK_TIMEOUT_MS');
$pgsqlStatementTimeoutMs = ($dbStatementTimeoutEnv !== null && $dbStatementTimeoutEnv !== '')
    ? max(0, (int) $dbStatementTimeoutEnv)
    : null;
$pgsqlLockTimeoutMs = ($dbLockTimeoutEnv !== null && $dbLockTimeoutEnv !== '')
    ? max(0, (int) $dbLockTimeoutEnv)
    : null;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => env('DB_SCHEMA', 'public'),
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'statement_timeout_ms' => $pgsqlStatementTimeoutMs,
            'lock_timeout_ms' => $pgsqlLockTimeoutMs,
            'options' => extension_loaded('pdo_pgsql') ? [
                PDO::ATTR_EMULATE_PREPARES => $pgsqlEmulatePrepares,
                PDO::ATTR_TIMEOUT => $dbTimeout,
            ] : [],
        ],

        'pgsql_direct' => [
            'driver' => 'pgsql',
            'url' => env('DB_DIRECT_URL'),
            'host' => env('DB_DIRECT_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('DB_DIRECT_PORT', '5432'),
            'database' => env('DB_DIRECT_DATABASE', env('DB_DATABASE', 'laravel')),
            'username' => env('DB_DIRECT_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('DB_DIRECT_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_DIRECT_SSLMODE', env('DB_SSLMODE', 'prefer')),
            'options' => extension_loaded('pdo_pgsql') ? [
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => $dbDirectTimeout,
            ] : [],
        ],

        'telescope' => [
            'driver' => env('DB_TELESCOPE_DRIVER', env('DB_CONNECTION', 'pgsql')),
            'url' => env('DB_TELESCOPE_URL', env('DB_URL')),
            'host' => env('DB_TELESCOPE_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('DB_TELESCOPE_PORT', env('DB_PORT', '5432')),
            'database' => env('DB_TELESCOPE_DATABASE', env('DB_DATABASE', 'laravel')),
            'username' => env('DB_TELESCOPE_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('DB_TELESCOPE_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => env('DB_TELESCOPE_SCHEMA', 'telescope'),
            'sslmode' => env('DB_TELESCOPE_SSLMODE', env('DB_SSLMODE', 'prefer')),
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'options' => extension_loaded('pdo_pgsql') && env('DB_TELESCOPE_DRIVER', env('DB_CONNECTION', 'pgsql')) === 'pgsql' ? [
                PDO::ATTR_EMULATE_PREPARES => $pgsqlEmulatePrepares,
                PDO::ATTR_TIMEOUT => $dbTimeout,
            ] : [],
        ],

        'pulse' => [
            'driver' => env('DB_PULSE_DRIVER', env('DB_CONNECTION', 'pgsql')),
            'url' => env('DB_PULSE_URL', env('DB_URL')),
            'host' => env('DB_PULSE_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('DB_PULSE_PORT', env('DB_PORT', '5432')),
            'database' => env('DB_PULSE_DATABASE', env('DB_DATABASE', 'laravel')),
            'username' => env('DB_PULSE_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('DB_PULSE_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => env('DB_PULSE_SCHEMA', 'sollu_pulse'),
            'sslmode' => env('DB_PULSE_SSLMODE', env('DB_SSLMODE', 'prefer')),
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'options' => extension_loaded('pdo_pgsql') && env('DB_PULSE_DRIVER', env('DB_CONNECTION', 'pgsql')) === 'pgsql' ? [
                PDO::ATTR_EMULATE_PREPARES => $pgsqlEmulatePrepares,
                PDO::ATTR_TIMEOUT => $dbTimeout,
            ] : [],
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_database_'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_CACHE_URL', env('REDIS_URL')),
            'host' => env('REDIS_CACHE_HOST', env('REDIS_HOST', '127.0.0.1')),
            'username' => env('REDIS_CACHE_USERNAME', env('REDIS_USERNAME')),
            'password' => env('REDIS_CACHE_PASSWORD', env('REDIS_PASSWORD')),
            'port' => env('REDIS_CACHE_PORT', env('REDIS_PORT', '6379')),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],

];
