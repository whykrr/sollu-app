<?php

declare(strict_types=1);

namespace Tests\Integration\Services\App\User;

use App\Enums\BusinessStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Services\App\Outlet\OutletProvisioningService;
use App\Services\App\User\RegisterBusinessService;
use Database\Seeders\Production\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class RegisterBusinessServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_it_registers_business_outlet_and_unverified_owner_without_subscription_or_invoice(): void
    {
        $type = BusinessType::factory()->forType('coffee_shop')->create();

        /** @var RegisterBusinessService $service */
        $service = app(RegisterBusinessService::class);

        $data = [
            'name' => 'Kopi Maju Jaya',
            'owner_name' => 'Budi Santoso',
            'outlet_name' => 'Outlet Sudirman',
            'email' => 'budi@kopimaju.test',
            'phone' => '081234567890',
            'business_type_id' => $type->id,
            'password' => 'secret123',
        ];

        $result = $service->execute($data);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('user', $result);
        $this->assertArrayHasKey('business', $result);
        $this->assertArrayHasKey('outlet', $result);
        $this->assertArrayNotHasKey('subscription', $result);
        $this->assertArrayNotHasKey('invoice', $result);

        $business = $result['business'];
        $outlet = $result['outlet'];
        $user = $result['user'];

        $this->assertInstanceOf(Business::class, $business);
        $this->assertEquals('Kopi Maju Jaya', $business->name);
        $this->assertFalse($business->has_used_trial);
        $this->assertEquals(BusinessStatus::Active, $business->status);

        $this->assertInstanceOf(Outlet::class, $outlet);
        $this->assertTrue((bool) $outlet->is_main_outlet);
        $this->assertTrue((bool) $outlet->is_active);

        $this->assertTrue((bool) $user->is_root_user);
        $this->assertNull($user->email_verified_at);
        $this->assertDatabaseHas('outlet_user', [
            'outlet_id' => $outlet->id,
            'user_id' => $user->id,
        ]);

        // Registration must NOT create any subscription or invoice
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_it_rolls_back_database_transaction_on_failure(): void
    {
        $type = BusinessType::factory()->forType('minimarket')->create();

        $provisioningMock = Mockery::mock(OutletProvisioningService::class);
        $provisioningMock->shouldReceive('provisionAll')
            ->once()
            ->andThrow(new RuntimeException('Provisioning failed unexpectedly'));

        $service = new RegisterBusinessService($provisioningMock);

        $data = [
            'name' => 'Toko Serba Ada',
            'owner_name' => 'Siti Aminah',
            'outlet_name' => 'Toko Cabang 1',
            'email' => 'siti@tokoserba.test',
            'phone' => '081298765432',
            'business_type_id' => $type->id,
            'password' => 'password123',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Provisioning failed unexpectedly');

        try {
            $service->execute($data);
        } finally {
            $this->assertDatabaseCount('businesses', 0);
            $this->assertDatabaseCount('outlets', 0);
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('outlet_user', 0);
            $this->assertDatabaseCount('subscriptions', 0);
            $this->assertDatabaseCount('invoices', 0);
        }
    }
}
