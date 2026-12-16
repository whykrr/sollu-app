<?php

namespace Tests\Feature\Config;

use App\Database\PostgresConnection;
use Carbon\Carbon;
use Illuminate\Database\Connectors\PostgresConnector;
use Mockery;
use PDO;
use PDOStatement;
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
        'DB_TIMEOUT',
        'DB_DIRECT_TIMEOUT',
        'DB_STATEMENT_TIMEOUT_MS',
        'DB_LOCK_TIMEOUT_MS',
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

    public function test_custom_postgres_connection_preserves_and_binds_booleans_when_emulating_prepares(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $emulatedConnection = new PostgresConnection($pdo, 'postgres', '', [
            'driver' => 'pgsql',
            'options' => [
                PDO::ATTR_EMULATE_PREPARES => true,
            ],
        ]);

        $timestamp = Carbon::parse('2026-12-10 18:30:17');
        $prepared = $emulatedConnection->prepareBindings([
            'active',
            false,
            true,
            null,
            42,
            $timestamp,
        ]);

        $this->assertSame('active', $prepared[0]);
        $this->assertFalse($prepared[1]);
        $this->assertTrue($prepared[2]);
        $this->assertNull($prepared[3]);
        $this->assertSame(42, $prepared[4]);
        $this->assertSame('2026-12-10 18:30:17', $prepared[5]);

        $statement = Mockery::mock(PDOStatement::class);
        $statement->shouldReceive('bindValue')->once()->with(1, 'active', PDO::PARAM_STR);
        $statement->shouldReceive('bindValue')->once()->with(2, false, PDO::PARAM_BOOL);
        $statement->shouldReceive('bindValue')->once()->with(3, true, PDO::PARAM_BOOL);
        $statement->shouldReceive('bindValue')->once()->with(4, null, PDO::PARAM_NULL);
        $statement->shouldReceive('bindValue')->once()->with(5, 42, PDO::PARAM_INT);
        $statement->shouldReceive('bindValue')->once()->with(6, '2026-12-10 18:30:17', PDO::PARAM_STR);

        $emulatedConnection->bindValues($statement, $prepared);
    }

    public function test_custom_postgres_connection_uses_standard_bindings_when_native_prepares_are_active(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $nativeConnection = new PostgresConnection($pdo, 'postgres', '', [
            'driver' => 'pgsql',
            'options' => [
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        ]);

        $prepared = $nativeConnection->prepareBindings([false, true]);
        $this->assertSame([0, 1], $prepared);

        $statement = Mockery::mock(PDOStatement::class);
        $statement->shouldReceive('bindValue')->once()->with(1, 0, PDO::PARAM_INT);
        $statement->shouldReceive('bindValue')->once()->with(2, 1, PDO::PARAM_INT);

        $nativeConnection->bindValues($statement, $prepared);
    }

    public function test_pgsql_connections_configure_pdo_timeout_and_optional_transaction_timeouts(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql extension is not loaded.');
        }

        $defaultConfig = $this->loadDatabaseConfig([
            'DB_TIMEOUT' => null,
            'DB_DIRECT_TIMEOUT' => null,
            'DB_STATEMENT_TIMEOUT_MS' => null,
            'DB_LOCK_TIMEOUT_MS' => null,
        ]);

        $this->assertSame(15, $defaultConfig['connections']['pgsql']['options'][PDO::ATTR_TIMEOUT]);
        $this->assertSame(30, $defaultConfig['connections']['pgsql_direct']['options'][PDO::ATTR_TIMEOUT]);
        $this->assertNull($defaultConfig['connections']['pgsql']['statement_timeout_ms']);
        $this->assertNull($defaultConfig['connections']['pgsql']['lock_timeout_ms']);

        $overrideConfig = $this->loadDatabaseConfig([
            'DB_TIMEOUT' => '10',
            'DB_DIRECT_TIMEOUT' => '45',
            'DB_STATEMENT_TIMEOUT_MS' => '25000',
            'DB_LOCK_TIMEOUT_MS' => '4000',
        ]);

        $this->assertSame(10, $overrideConfig['connections']['pgsql']['options'][PDO::ATTR_TIMEOUT]);
        $this->assertSame(45, $overrideConfig['connections']['pgsql_direct']['options'][PDO::ATTR_TIMEOUT]);
        $this->assertSame(25000, $overrideConfig['connections']['pgsql']['statement_timeout_ms']);
        $this->assertSame(4000, $overrideConfig['connections']['pgsql']['lock_timeout_ms']);

        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
        $pdo->shouldReceive('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->once()->andReturn('pgsql');
        $pdo->shouldReceive('exec')->once()->with("SET LOCAL lock_timeout = '4000ms'")->andReturn(0);
        $pdo->shouldReceive('exec')->once()->with("SET LOCAL statement_timeout = '25000ms'")->andReturn(0);

        $pgConn = new PostgresConnection($pdo, 'postgres', '', $overrideConfig['connections']['pgsql']);
        $pgConn->beginTransaction();
    }
}
