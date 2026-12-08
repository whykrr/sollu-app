<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Models\Outlet;
use App\Models\OutletSetting;

class CashFlowSettingResolver
{
    /**
     * @var array<string, array<string, mixed>>
     */
    protected static array $cache = [];

    public static function clearCache(?string $outletId = null): void
    {
        if ($outletId !== null) {
            unset(static::$cache[$outletId]);

            return;
        }

        static::$cache = [];
    }

    /**
     * @return array{
     *   cash_flow_prefix: string,
     *   cash_flow_number_format: string,
     *   sync_shift_cash_logs: bool,
     *   sync_shift_deposits: bool,
     *   allow_link_to_active_shift: bool,
     *   require_attachment: bool,
     *   attachment_threshold_amount: float,
     *   require_approval: bool,
     *   approval_threshold_amount: float
     * }
     */
    public function resolve(Outlet $outlet): array
    {
        if (isset(static::$cache[$outlet->id])) {
            return static::$cache[$outlet->id];
        }

        $defaults = $this->defaults();

        $settings = $outlet->relationLoaded('settings')
            ? $outlet->settings->where('category', 'cash_flow')
            : $outlet->settings()->where('category', 'cash_flow')->get(['key', 'value']);

        $this->applyRows($defaults, $settings);

        return static::$cache[$outlet->id] = $defaults;
    }

    /**
     * Preload cash_flow settings for multiple outlets in 1 query.
     *
     * @param  array<int, string>  $outletIds
     * @return array<string, array<string, mixed>>
     */
    public function resolveMany(array $outletIds): array
    {
        $missing = array_values(array_diff($outletIds, array_keys(static::$cache)));

        if (! empty($missing)) {
            $grouped = OutletSetting::query()
                ->whereIn('outlet_id', $missing)
                ->where('category', 'cash_flow')
                ->get(['outlet_id', 'key', 'value'])
                ->groupBy('outlet_id');

            foreach ($missing as $outletId) {
                $defaults = $this->defaults();
                if ($grouped->has($outletId)) {
                    $this->applyRows($defaults, $grouped->get($outletId));
                }
                static::$cache[$outletId] = $defaults;
            }
        }

        $result = [];
        foreach ($outletIds as $outletId) {
            $result[$outletId] = static::$cache[$outletId] ?? $this->defaults();
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        return [
            'cash_flow_prefix' => 'KAS',
            'cash_flow_number_format' => '{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}',
            'sync_shift_cash_logs' => true,
            'sync_shift_deposits' => false,
            'allow_link_to_active_shift' => true,
            'require_attachment' => false,
            'attachment_threshold_amount' => 0.0,
            'require_approval' => false,
            'approval_threshold_amount' => 0.0,
        ];
    }

    private function applyRows(array &$defaults, iterable $rows): void
    {
        $booleanKeys = [
            'sync_shift_cash_logs',
            'sync_shift_deposits',
            'allow_link_to_active_shift',
            'require_attachment',
            'require_approval',
        ];

        foreach ($rows as $row) {
            if (in_array($row->key, $booleanKeys, true)) {
                $defaults[$row->key] = filter_var($row->value, FILTER_VALIDATE_BOOLEAN);
            } elseif (in_array($row->key, ['attachment_threshold_amount', 'approval_threshold_amount'], true)) {
                $defaults[$row->key] = max(0.0, (float) $row->value);
            } elseif (array_key_exists($row->key, $defaults)) {
                $defaults[$row->key] = (string) ($row->value ?? $defaults[$row->key]);
            }
        }
    }
}
