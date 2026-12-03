<?php

namespace Tests\Integration\Services\App\Invoice;

use App\Enums\SubscriptionInvoice\Status;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Invoice;
use App\Models\User;
use App\Services\App\Invoice\CancelInvoiceService;
use App\Services\App\Outlet\ManageOutletStatusService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class CancelInvoiceServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ManageOutletStatusService $manageOutletStatusServiceMock;

    protected CancelInvoiceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manageOutletStatusServiceMock = Mockery::mock(ManageOutletStatusService::class);
        $this->service = new CancelInvoiceService($this->manageOutletStatusServiceMock);
    }

    public function test_it_cancels_regular_invoice_successfully(): void
    {
        $userMock = Mockery::mock(User::class)->makePartial();
        $invoiceMock = Mockery::mock(Invoice::class)->makePartial();
        $businessMock = Mockery::mock(Business::class)->makePartial();
        $invoiceMock->business = $businessMock;

        DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());

        $invoiceMock->shouldReceive('update')
            ->once()
            ->with(['status' => Status::Void])
            ->andReturnTrue();

        $itemsQueryMock = Mockery::mock(HasMany::class);
        $invoiceMock->shouldReceive('items')->andReturn($itemsQueryMock);

        $outletAdditionQuery = Mockery::mock(HasMany::class);
        $outletAdditionQuery->shouldReceive('first')->andReturn(null);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'outlet_addition')->andReturn($outletAdditionQuery);

        $recurringPlanQuery = Mockery::mock(HasMany::class);
        $recurringPlanQuery->shouldReceive('first')->andReturn(null);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'recurring_plan')->andReturn($recurringPlanQuery);

        $planRenewalQuery = Mockery::mock(HasMany::class);
        $planRenewalQuery->shouldReceive('exists')->andReturn(false);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'plan_renewal')->andReturn($planRenewalQuery);

        $result = $this->service->execute($invoiceMock, $userMock);

        $this->assertFalse($result['is_outlet_addition']);
        $this->assertFalse($result['outlet_deleted']);
        $this->assertSame($invoiceMock, $result['invoice']);
    }

    public function test_it_cancels_deferred_outlet_addition_invoice_without_touching_outlets(): void
    {
        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => 'Cancel Biz',
            'owner_name' => 'Owner',
            'email' => 'cancel_'.uniqid().'@test.test',
            'phone' => '08123456789',
            'status' => 'active',
            'business_type_id' => $type->id,
        ]);

        $user = User::create([
            'business_id' => $business->id,
            'name' => 'Owner',
            'email' => 'owner_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'invoice_number' => 'INV-CANCEL-DEFERRED',
            'status' => Status::Open,
            'subtotal' => 50000,
            'tax_amount' => 0,
            'total_amount' => 50000,
            'due_date' => Carbon::now()->addDays(3),
        ]);

        $invoice->items()->create([
            'item_type' => 'outlet_addition',
            'description' => 'Tagihan prorated untuk outlet baru: Cabang Batal',
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 50000,
            'metadata' => [
                'outlet_payload' => ['name' => 'Cabang Batal'],
                'outlet_name' => 'Cabang Batal',
            ],
        ]);

        $this->manageOutletStatusServiceMock->shouldNotReceive('delete');

        $result = $this->service->execute($invoice, $user);

        $this->assertTrue($result['is_outlet_addition']);
        $this->assertFalse($result['outlet_deleted']);
        $this->assertEquals(Status::Void, $invoice->fresh()->status);
        $this->assertDatabaseCount('outlets', 0);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
