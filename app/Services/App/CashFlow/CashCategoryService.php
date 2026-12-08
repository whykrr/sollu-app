<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Enums\CashFlowTypeEnum;
use App\Models\Transactions\CashCategory;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashCategoryService
{
    /**
     * Ensure default UMKM Indonesia cash categories exist for the business (1 check query + 1 bulk insert).
     */
    public function ensureDefaultCategories(string $businessId, ?string $userId = null, bool $skipExistsCheck = false): void
    {
        if (! $skipExistsCheck && CashCategory::where('business_id', $businessId)->exists()) {
            return;
        }

        $now = now();
        $defaults = [
            // Kas Keluar
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'OPR', 'name' => 'Operasional Toko', 'sort_order' => 10],
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'UTIL', 'name' => 'Listrik, Air & Internet', 'sort_order' => 20],
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'RENT', 'name' => 'Sewa Tempat & Gedung', 'sort_order' => 30],
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'PAYROLL', 'name' => 'Gaji, Upah & Lembur', 'sort_order' => 40],
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'SUPPLIES', 'name' => 'Perlengkapan & ATK', 'sort_order' => 50],
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'LOGISTIC', 'name' => 'Transportasi & Pengiriman', 'sort_order' => 60],
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'MAINT', 'name' => 'Perawatan & Perbaikan', 'sort_order' => 70],
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'MKTG', 'name' => 'Biaya Pemasaran & Iklan', 'sort_order' => 80],
            ['type' => CashFlowTypeEnum::CashOut->value, 'code' => 'OUT_OTHER', 'name' => 'Pengeluaran Lain-lain', 'sort_order' => 90],

            // Kas Masuk
            ['type' => CashFlowTypeEnum::CashIn->value, 'code' => 'CAPITAL', 'name' => 'Tambahan Modal / Kas Awal', 'sort_order' => 100],
            ['type' => CashFlowTypeEnum::CashIn->value, 'code' => 'REFUND', 'name' => 'Pengembalian Dana Supplier', 'sort_order' => 110],
            ['type' => CashFlowTypeEnum::CashIn->value, 'code' => 'RENT_IN', 'name' => 'Pendapatan Sewa / Komisi', 'sort_order' => 120],
            ['type' => CashFlowTypeEnum::CashIn->value, 'code' => 'IN_OTHER', 'name' => 'Pemasukan Lain-lain', 'sort_order' => 130],
        ];

        $rows = array_map(fn (array $item) => [
            'id' => (string) Str::uuid(),
            'business_id' => $businessId,
            'type' => $item['type'],
            'code' => $item['code'],
            'name' => $item['name'],
            'description' => null,
            'is_system' => true,
            'is_active' => true,
            'sort_order' => $item['sort_order'],
            'created_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $defaults);

        CashCategory::insert($rows);
    }

    /**
     * @return Collection<int, CashCategory>
     */
    public function listForBusiness(string $businessId, ?string $userId = null, bool $onlyActive = false): Collection
    {
        $categories = CashCategory::query()
            ->where('business_id', $businessId)
            ->select(['id', 'business_id', 'type', 'name', 'code', 'description', 'is_system', 'is_active', 'sort_order'])
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        if ($categories->isEmpty()) {
            $this->ensureDefaultCategories($businessId, $userId, skipExistsCheck: true);

            $categories = CashCategory::query()
                ->where('business_id', $businessId)
                ->select(['id', 'business_id', 'type', 'name', 'code', 'description', 'is_system', 'is_active', 'sort_order'])
                ->orderBy('type')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();
        }

        return $onlyActive
            ? $categories->where('is_active', true)->values()
            : $categories;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): CashCategory
    {
        $exists = CashCategory::where('business_id', $actor->business_id)
            ->where('type', $data['type'])
            ->whereRaw('LOWER(name) = ?', [strtolower(trim((string) $data['name']))])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => 'Kategori kas dengan nama dan tipe tersebut sudah ada.',
            ]);
        }

        return CashCategory::create([
            'business_id' => $actor->business_id,
            'type' => $data['type'],
            'name' => trim((string) $data['name']),
            'code' => ! empty($data['code']) ? strtoupper(trim((string) $data['code'])) : null,
            'description' => $data['description'] ?? null,
            'is_system' => false,
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => (int) ($data['sort_order'] ?? 200),
            'created_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(CashCategory $category, array $data, User $actor): CashCategory
    {
        if ($category->business_id !== $actor->business_id) {
            abort(403, 'Anda tidak memiliki akses ke kategori ini.');
        }

        if (isset($data['name'])) {
            $duplicate = CashCategory::where('business_id', $actor->business_id)
                ->where('type', $category->type?->value ?? $category->type)
                ->where('id', '!=', $category->id)
                ->whereRaw('LOWER(name) = ?', [strtolower(trim((string) $data['name']))])
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'name' => 'Kategori kas dengan nama tersebut sudah ada.',
                ]);
            }
        }

        $category->update([
            'name' => isset($data['name']) ? trim((string) $data['name']) : $category->name,
            'code' => array_key_exists('code', $data) ? ($data['code'] ? strtoupper(trim((string) $data['code'])) : null) : $category->code,
            'description' => $data['description'] ?? $category->description,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $category->is_active,
        ]);

        return $category->fresh();
    }

    public function delete(CashCategory $category, User $actor): void
    {
        if ($category->business_id !== $actor->business_id) {
            abort(403, 'Anda tidak memiliki akses ke kategori ini.');
        }

        if ($category->is_system) {
            throw ValidationException::withMessages([
                'category' => 'Kategori bawaan sistem tidak dapat dihapus, namun dapat dinonaktifkan.',
            ]);
        }

        if ($category->transactions()->exists()) {
            throw ValidationException::withMessages([
                'category' => 'Kategori sudah digunakan pada transaksi kas sehingga tidak dapat dihapus.',
            ]);
        }

        $category->delete();
    }
}
