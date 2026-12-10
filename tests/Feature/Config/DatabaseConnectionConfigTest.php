<?php

namespace Tests\Feature\Config;

use Illuminate\Database\Connectors\PostgresConnector;
use PDO;
use Tests\TestCase;

class DatabaseConnectionConfigTest extends TestCase
{
    /**
     * @var array<string, array{env: mixed, server: mixed, putenv: string|false}>
     */
    private array $originalEnv = [];

    /**
     * @var list<string>
     */
    private array $trackedKeys = [
        'DB_CONNECTION',
        'DB_URL',
        'DB_HOST',
        'DB_PORT',
        'DB_DATABASE',
        'DB_USERNAME',
        'DB_PASSWORD',
        'DB_SSLMODE',
        'DB_PREPARED',
        'DB_EMULATE_PREPARES',
        'DB_DIRECT_URL',
        'DB_DIRECT_HOST',
        'DB_DIRECT_PORT',
        'DB_DIRECT_DATABASE',
        'DB_DIRECT_USERNAME',
        'DB_DIRECT_PASSWORD',
        'DB_DIRECT_SSLMODE',
        'DB_TELESCOPE_DRIVER',
        'DB_PULSE_DRIVER',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ($this->trackedKeys as $key) {
            $this->originalEnv[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'putenv' => getenv($key),
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $snapshot) {
            if ($snapshot['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $snapshot['env'];
            }

            if ($snapshot['server'] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $snapshot['server'];
            }

            if ($snapshot['putenv'] === false) {
                putenv($key);
            } else {
                putenv("{$key}={$snapshot['putenv']}");
            }
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, string|null>  $overrides
     * @return array<string, mixed>
     */
    private function loadDatabaseConfig(array $overrides = []): array
    {
        foreach ($overrides as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv("{$key}={$value}");
            }
        }

        /** @var array<string, mixed> $config */
        $config = require base_path('config/database.php');

        return $config;
    }

    public function test_pgsql_pooler_connections_enable_emulate_prepares_by_default_and_when_db_prepared_is_false(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql extension is not loaded.');
        }

        $config = $this->loadDatabaseConfig([
            'DB_CONNECTION' => 'pgsql',
            'DB_PREPARED' => null,
            'DB_EMULATE_PREPARES' => null,
            'DB_TELESCOPE_DRIVER' => 'pgsql',
            'DB_PULSE_DRIVER' => 'pgsql',
        ]);

        foreach (['pgsql', 'telescope', 'pulse'] as $connectionName) {
            $connection = $config['connections'][$connectionName];
            $this->assertArrayNotHasKey('prepared', $connection);
            $this->assertTrue($connection['options'][PDO::ATTR_EMULATE_PREPARES]);

            $resolvedOptions = (new PostgresConnector)->getOptions($connection);
            $this->assertTrue($resolvedOptions[PDO::ATTR_EMULATE_PREPARES]);
        }

        $configPreparedFalse = $this->loadDatabaseConfig([
            'DB_CONNECTION' => 'pgsql',
            'DB_PREPARED' => 'false',
            'DB_EMULATE_PREPARES' => null,
        ]);

        $this->assertTrue($configPreparedFalse['connections']['pgsql']['options'][PDO::ATTR_EMULATE_PREPARES]);
    }

    public function test_pgsql_emulate_prepares_can_be_disabled_via_env_overrides(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql extension is not loaded.');
        }

        $configPreparedTrue = $this->loadDatabaseConfig([
            'DB_CONNECTION' => 'pgsql',
            'DB_PREPARED' => 'true',
            'DB_EMULATE_PREPARES' => null,
        ]);

        $this->assertFalse($configPreparedTrue['connections']['pgsql']['options'][PDO::ATTR_EMULATE_PREPARES]);

        $configExplicitOverride = $this->loadDatabaseConfig([
            'DB_CONNECTION' => 'pgsql',
            'DB_PREPARED' => 'false',
            'DB_EMULATE_PREPARES' => 'false',
        ]);

        $this->assertFalse($configExplicitOverride['connections']['pgsql']['options'][PDO::ATTR_EMULATE_PREPARES]);
    }

    public function test_pgsql_direct_uses_native_prepared_statements_and_isolated_direct_env_overrides(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql extension is not loaded.');
        }

        $fallbackConfig = $this->loadDatabaseConfig([
            'DB_URL' => 'postgresql://pooler.supabase.com:6543/postgres',
            'DB_HOST' => 'aws-1-ap-southeast-1.pooler.supabase.com',
            'DB_PORT' => '6543',
            'DB_DATABASE' => 'postgres',
            'DB_USERNAME' => 'postgres.projectref',
            'DB_PASSWORD' => 'pooler-secret',
            'DB_SSLMODE' => 'require',
            'DB_DIRECT_URL' => null,
            'DB_DIRECT_HOST' => null,
            'DB_DIRECT_PORT' => null,
            'DB_DIRECT_DATABASE' => null,
            'DB_DIRECT_USERNAME' => null,
            'DB_DIRECT_PASSWORD' => null,
            'DB_DIRECT_SSLMODE' => null,
        ]);

        $directFallback = $fallbackConfig['connections']['pgsql_direct'];
        $this->assertNull($directFallback['url']);
        $this->assertSame('aws-1-ap-southeast-1.pooler.supabase.com', $directFallback['host']);
        $this->assertSame('5432', $directFallback['port']);
        $this->assertSame('postgres', $directFallback['database']);
        $this->assertSame('postgres.projectref', $directFallback['username']);
        $this->assertSame('pooler-secret', $directFallback['password']);
        $this->assertSame('require', $directFallback['sslmode']);
        $this->assertFalse($directFallback['options'][PDO::ATTR_EMULATE_PREPARES]);

        $resolvedOptions = (new PostgresConnector)->getOptions($directFallback);
        $this->assertFalse($resolvedOptions[PDO::ATTR_EMULATE_PREPARES]);

        $overrideConfig = $this->loadDatabaseConfig([
            'DB_DIRECT_URL' => 'postgresql://postgres:direct@db.projectref.supabase.co:5432/postgres',
            'DB_DIRECT_HOST' => 'db.projectref.supabase.co',
            'DB_DIRECT_PORT' => '5432',
            'DB_DIRECT_DATABASE' => 'sollu_prod',
            'DB_DIRECT_USERNAME' => 'postgres',
            'DB_DIRECT_PASSWORD' => 'direct-secret',
            'DB_DIRECT_SSLMODE' => 'verify-full',
        ]);

        $directOverride = $overrideConfig['connections']['pgsql_direct'];
        $this->assertSame('postgresql://postgres:direct@db.projectref.supabase.co:5432/postgres', $directOverride['url']);
        $this->assertSame('db.projectref.supabase.co', $directOverride['host']);
        $this->assertSame('5432', $directOverride['port']);
        $this->assertSame('sollu_prod', $directOverride['database']);
        $this->assertSame('postgres', $directOverride['username']);
        $this->assertSame('direct-secret', $directOverride['password']);
        $this->assertSame('verify-full', $directOverride['sslmode']);
        $this->assertFalse($directOverride['options'][PDO::ATTR_EMULATE_PREPARES]);
    }
}
