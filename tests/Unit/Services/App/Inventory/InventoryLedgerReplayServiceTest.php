<?php

declare(strict_types=1);

namespace Tests\Unit\Services\App\Inventory;

use App\DTOs\Inventory\LedgerState;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Services\App\Inventory\InventoryLedgerReplayService;
use PHPUnit\Framework\TestCase;

class InventoryLedgerReplayServiceTest extends TestCase
{
    private InventoryLedgerReplayService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new InventoryLedgerReplayService;
    }

    public function test_apply_movement_step_recalculates_incoming_moving_average(): void
    {
        $state = new LedgerState(stock: 20.0, averageCost: 10000.0, lastCost: 10000.0, totalValue: 200000.0);

        $row = (object) [
            'id' => 'mov-1',
            'movement_type' => InventoryMovementType::Purchase->value,
            'accounting_impact' => InventoryAccountingImpact::Neutral->value,
            'qty_change' => 10.0,
            'stock_before' => 10.0, // Stale
            'stock_after' => 20.0,  // Stale
            'cost' => 20000.0,
            'unit_cost' => 20000.0,
            'total_cost' => 200000.0,
            'pnl_effect_amount' => 0.0,
            'balance_value_after' => 300000.0, // Stale
        ];

        $result = $this->service->applyMovementStep($state, $row);

        $this->assertEqualsWithDelta(30.0, $result['state']->stock, 0.0001);
        $this->assertEqualsWithDelta(13333.3333, $result['state']->averageCost, 0.001);
        $this->assertEqualsWithDelta(400000.0, $result['state']->totalValue, 0.01);

        $this->assertNotNull($result['changes']);
        $this->assertEqualsWithDelta(20.0, $result['changes']['stock_before'], 0.0001);
        $this->assertEqualsWithDelta(30.0, $result['changes']['stock_after'], 0.0001);
        $this->assertEqualsWithDelta(400000.0, $result['changes']['balance_value_after'], 0.01);
    }

    public function test_apply_movement_step_recalculates_outgoing_cogs_and_operating_pnl(): void
    {
        $state = new LedgerState(stock: 30.0, averageCost: 13333.3333, lastCost: 20000.0, totalValue: 400000.0);

        $row = (object) [
            'id' => 'mov-2',
            'movement_type' => InventoryMovementType::Waste->value,
            'accounting_impact' => InventoryAccountingImpact::OperatingPnl->value,
            'qty_change' => -3.0,
            'stock_before' => 20.0,
            'stock_after' => 17.0,
            'cost' => 15000.0,
            'unit_cost' => 15000.0,
            'total_cost' => 45000.0,
            'pnl_effect_amount' => 45000.0,
            'balance_value_after' => 255000.0,
        ];

        $result = $this->service->applyMovementStep($state, $row);

        $this->assertEqualsWithDelta(27.0, $result['state']->stock, 0.0001);
        $this->assertEqualsWithDelta(360000.0, $result['state']->totalValue, 0.5);
        $this->assertNotNull($result['changes']);
        $this->assertEqualsWithDelta(13333.3333, $result['changes']['unit_cost'], 0.001);
        $this->assertEqualsWithDelta(40000.0, $result['changes']['total_cost'], 0.01);
        $this->assertEqualsWithDelta(40000.0, $result['changes']['pnl_effect_amount'], 0.01);
    }

    public function test_apply_movement_step_unwinds_purchase_return_at_original_cost(): void
    {
        $state = new LedgerState(stock: 20.0, averageCost: 15000.0, lastCost: 20000.0, totalValue: 300000.0);

        $row = (object) [
            'id' => 'mov-3',
            'movement_type' => InventoryMovementType::PurchaseReturn->value,
            'accounting_impact' => InventoryAccountingImpact::Neutral->value,
            'qty_change' => -5.0,
            'stock_before' => 20.0,
            'stock_after' => 15.0,
            'cost' => 20000.0,
            'unit_cost' => 20000.0,
            'total_cost' => 100000.0,
            'pnl_effect_amount' => 0.0,
            'balance_value_after' => 200000.0,
        ];

        $result = $this->service->applyMovementStep($state, $row);

        // Unwinding 5 @ 20,000 from 300,000 leaves 200,000 over 15 units = 13,333.3333 avg cost
        $this->assertEqualsWithDelta(15.0, $result['state']->stock, 0.0001);
        $this->assertEqualsWithDelta(13333.3333, $result['state']->averageCost, 0.001);
        $this->assertEqualsWithDelta(200000.0, $result['state']->totalValue, 0.01);
        $this->assertNull($result['changes']);
    }

    public function test_apply_movement_step_handles_cost_revaluation_and_landed_cost_capitalization(): void
    {
        $state = new LedgerState(stock: 10.0, averageCost: 10000.0, lastCost: 10000.0, totalValue: 100000.0);

        $revalRow = (object) [
            'id' => 'mov-4',
            'movement_type' => InventoryMovementType::CostRevaluation->value,
            'accounting_impact' => InventoryAccountingImpact::OpeningEquity->value,
            'qty_change' => 0.0,
            'stock_before' => 5.0, // Stale
            'stock_after' => 5.0,  // Stale
            'cost' => 12000.0,
            'unit_cost' => 12000.0,
            'total_cost' => 10000.0, // Stale
            'pnl_effect_amount' => 0.0,
            'balance_value_after' => 60000.0, // Stale
        ];

        $step1 = $this->service->applyMovementStep($state, $revalRow);
        $this->assertEqualsWithDelta(12000.0, $step1['state']->averageCost, 0.0001);
        $this->assertEqualsWithDelta(120000.0, $step1['state']->totalValue, 0.01);
        $this->assertEqualsWithDelta(20000.0, $step1['changes']['total_cost'], 0.01);

        $landedRow = (object) [
            'id' => 'mov-5',
            'movement_type' => InventoryMovementType::LandedCostCapitalization->value,
            'accounting_impact' => InventoryAccountingImpact::Neutral->value,
            'qty_change' => 0.0,
            'stock_before' => 10.0,
            'stock_after' => 10.0,
            'cost' => 13000.0,
            'unit_cost' => 13000.0,
            'total_cost' => 30000.0, // Capitalized amount
            'pnl_effect_amount' => 0.0,
            'balance_value_after' => 130000.0,
        ];

        $step2 = $this->service->applyMovementStep($step1['state'], $landedRow);
        $this->assertEqualsWithDelta(15000.0, $step2['state']->averageCost, 0.0001);
        $this->assertEqualsWithDelta(150000.0, $step2['state']->totalValue, 0.01);
    }
}
