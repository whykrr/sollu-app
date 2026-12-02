<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $this->upPostgreSql();
        } else {
            $this->upSqlite();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $this->downPostgreSql();
        } else {
            $this->downSqlite();
        }
    }

    /**
     * PostgreSQL 16 Declarative Co-Partitioning & Table Swap.
     */
    protected function upPostgreSql(): void
    {
        // 1. Bersihkan tabel partitioned sisa jika ada kegagalan sebelumnya
        DB::statement('DROP TABLE IF EXISTS transaction_items_partitioned CASCADE;');
        DB::statement('DROP TABLE IF EXISTS transactions_partitioned CASCADE;');

        // 2. Buat master table transactions_partitioned
        DB::statement('
            CREATE TABLE transactions_partitioned (
                id UUID NOT NULL,
                business_id UUID NOT NULL,
                outlet_id UUID NOT NULL,
                customer_id UUID NULL,
                shift_id UUID NULL,
                channel VARCHAR(50) NOT NULL DEFAULT \'wholesale\',
                type VARCHAR(50) NOT NULL DEFAULT \'walk_in\',
                transaction_number VARCHAR(100) NOT NULL,
                transaction_date TIMESTAMP WITHOUT TIME ZONE NOT NULL,
                subtotal NUMERIC(15, 4) NOT NULL DEFAULT 0,
                discount_amount NUMERIC(15, 4) NOT NULL DEFAULT 0,
                discount_type VARCHAR(20) NULL,
                discount_value NUMERIC(15, 4) NOT NULL DEFAULT 0,
                promo_name VARCHAR(255) NULL,
                tax_amount NUMERIC(15, 4) NOT NULL DEFAULT 0,
                shipping_fee NUMERIC(15, 4) NOT NULL DEFAULT 0,
                service_charge_amount NUMERIC(15, 4) NOT NULL DEFAULT 0,
                total NUMERIC(15, 4) NOT NULL DEFAULT 0,
                total_paid NUMERIC(15, 4) NOT NULL DEFAULT 0,
                balance_due NUMERIC(15, 4) NOT NULL DEFAULT 0,
                payment_status VARCHAR(20) NOT NULL DEFAULT \'draft\',
                status VARCHAR(20) NOT NULL DEFAULT \'draft\',
                notes TEXT NULL,
                offline_id VARCHAR(100) NULL,
                created_by UUID NULL,
                updated_by UUID NULL,
                voided_by UUID NULL,
                voided_at TIMESTAMP WITHOUT TIME ZONE NULL,
                void_reason TEXT NULL,
                created_at TIMESTAMP WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id, transaction_date)
            ) PARTITION BY RANGE (transaction_date);
        ');

        // 3. Buat master table transaction_items_partitioned (co-partitioned)
        DB::statement('
            CREATE TABLE transaction_items_partitioned (
                id UUID NOT NULL,
                transaction_id UUID NOT NULL,
                transaction_date TIMESTAMP WITHOUT TIME ZONE NOT NULL,
                business_id UUID NOT NULL,
                product_id UUID NOT NULL,
                product_item_id UUID NULL,
                inventory_item_id UUID NULL,
                product_name VARCHAR(255) NOT NULL,
                sku VARCHAR(100) NULL,
                uom_name VARCHAR(50) NULL,
                price NUMERIC(15, 4) NOT NULL DEFAULT 0,
                qty NUMERIC(15, 4) NOT NULL DEFAULT 1,
                discount_amount NUMERIC(15, 4) NOT NULL DEFAULT 0,
                subtotal NUMERIC(15, 4) NOT NULL DEFAULT 0,
                unit_cogs NUMERIC(15, 4) NOT NULL DEFAULT 0,
                cogs_amount NUMERIC(15, 4) NOT NULL DEFAULT 0,
                promo_name VARCHAR(255) NULL,
                notes TEXT NULL,
                metadata JSONB NULL DEFAULT \'{}\',
                modifiers JSONB NULL,
                created_at TIMESTAMP WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id, transaction_date),
                CONSTRAINT fk_txi_tx FOREIGN KEY (transaction_id, transaction_date)
                    REFERENCES transactions_partitioned (id, transaction_date) ON DELETE CASCADE
            ) PARTITION BY RANGE (transaction_date);
        ');

        // 4. Pre-create partisi bulanan (12 bulan ke belakang s/d 12 bulan ke depan) + DEFAULT partition
        $start = Carbon::now()->subMonths(12)->startOfMonth();
        $end = Carbon::now()->addMonths(12)->startOfMonth();

        $current = $start->copy();
        while ($current->lessThanOrEqualTo($end)) {
            $suffix = $current->format('Y_m');
            $from = $current->copy()->startOfMonth()->toDateTimeString();
            $to = $current->copy()->addMonth()->startOfMonth()->toDateTimeString();

            DB::statement("
                CREATE TABLE IF NOT EXISTS transactions_{$suffix}
                PARTITION OF transactions_partitioned
                FOR VALUES FROM ('{$from}') TO ('{$to}');
            ");

            DB::statement("
                CREATE TABLE IF NOT EXISTS transaction_items_{$suffix}
                PARTITION OF transaction_items_partitioned
                FOR VALUES FROM ('{$from}') TO ('{$to}');
            ");

            $current->addMonth();
        }

        // Default partition sebagai catch-all
        DB::statement('
            CREATE TABLE IF NOT EXISTS transactions_default
            PARTITION OF transactions_partitioned DEFAULT;
        ');
        DB::statement('
            CREATE TABLE IF NOT EXISTS transaction_items_default
            PARTITION OF transaction_items_partitioned DEFAULT;
        ');

        // 5. Migrasikan data eksisting dari transactions ke transactions_partitioned
        DB::statement("
            INSERT INTO transactions_partitioned (
                id,
                business_id,
                outlet_id,
                customer_id,
                shift_id,
                channel,
                type,
                transaction_number,
                transaction_date,
                subtotal,
                discount_amount,
                discount_type,
                discount_value,
                promo_name,
                tax_amount,
                shipping_fee,
                service_charge_amount,
                total,
                total_paid,
                balance_due,
                payment_status,
                status,
                notes,
                offline_id,
                created_by,
                updated_by,
                voided_by,
                voided_at,
                void_reason,
                created_at,
                updated_at
            )
            SELECT
                t.id,
                o.business_id,
                t.outlet_id,
                t.customer_id,
                t.shift_id,
                COALESCE(t.channel, 'wholesale'),
                COALESCE(t.type, 'walk_in'),
                t.transaction_number,
                t.transaction_date,
                COALESCE(t.subtotal, 0),
                COALESCE(t.discount_amount, 0),
                t.discount_type,
                COALESCE(t.discount_value, 0),
                t.promo_name,
                COALESCE(t.tax_amount, 0),
                COALESCE(t.shipping_fee, 0),
                COALESCE(t.service_charge_amount, 0),
                COALESCE(t.total, 0),
                COALESCE(t.total_paid, 0),
                COALESCE(t.balance_due, 0),
                CASE
                    WHEN t.status = 'paid' AND (t.payment_status IS NULL OR t.payment_status = 'draft') THEN 'paid'
                    WHEN t.status = 'unpaid' AND (t.payment_status IS NULL OR t.payment_status = 'draft') THEN 'unpaid'
                    ELSE COALESCE(t.payment_status, 'draft')
                END AS payment_status,
                CASE
                    WHEN t.status IN ('paid', 'unpaid') THEN 'completed'
                    ELSE COALESCE(t.status, 'draft')
                END AS status,
                t.notes,
                t.offline_id,
                t.created_by,
                t.updated_by,
                t.voided_by,
                t.voided_at,
                t.void_reason,
                t.created_at,
                t.updated_at
            FROM transactions t
            JOIN outlets o ON t.outlet_id = o.id;
        ");

        // 6. Migrasikan data eksisting dari transaction_items ke transaction_items_partitioned
        DB::statement("
            INSERT INTO transaction_items_partitioned (
                id,
                transaction_id,
                transaction_date,
                business_id,
                product_id,
                product_item_id,
                inventory_item_id,
                product_name,
                sku,
                uom_name,
                price,
                qty,
                discount_amount,
                subtotal,
                unit_cogs,
                cogs_amount,
                promo_name,
                notes,
                metadata,
                modifiers,
                created_at,
                updated_at
            )
            SELECT
                ti.id,
                ti.transaction_id,
                t.transaction_date,
                o.business_id,
                ti.product_id,
                ti.product_item_id,
                ti.inventory_item_id,
                ti.product_name,
                ti.sku,
                ti.uom_name,
                COALESCE(ti.price, 0),
                COALESCE(ti.qty, 1),
                COALESCE(ti.discount_amount, 0),
                COALESCE(ti.subtotal, 0),
                COALESCE(ti.unit_cogs, 0),
                COALESCE(ti.cogs_amount, 0),
                ti.promo_name,
                ti.notes,
                CASE
                    WHEN ti.modifiers IS NOT NULL THEN jsonb_build_object('modifiers', ti.modifiers)
                    ELSE '{}'::jsonb
                END AS metadata,
                ti.modifiers,
                ti.created_at,
                ti.updated_at
            FROM transaction_items ti
            JOIN transactions t ON ti.transaction_id = t.id
            JOIN outlets o ON t.outlet_id = o.id;
        ");

        // 7. Tambahkan kolom transaction_date pada child tables agar bisa diikat dengan composite FK
        // transaction_invoices
        if (! Schema::hasColumn('transaction_invoices', 'transaction_date')) {
            DB::statement('ALTER TABLE transaction_invoices ADD COLUMN transaction_date TIMESTAMP WITHOUT TIME ZONE NULL;');
            DB::statement('
                UPDATE transaction_invoices ti
                SET transaction_date = t.transaction_date
                FROM transactions t
                WHERE ti.transaction_id = t.id;
            ');
            DB::statement('ALTER TABLE transaction_invoices ALTER COLUMN transaction_date SET NOT NULL;');
        }

        // transaction_payments
        if (! Schema::hasColumn('transaction_payments', 'transaction_date')) {
            DB::statement('ALTER TABLE transaction_payments ADD COLUMN transaction_date TIMESTAMP WITHOUT TIME ZONE NULL;');
            DB::statement('
                UPDATE transaction_payments tp
                SET transaction_date = t.transaction_date
                FROM transactions t
                WHERE tp.transaction_id = t.id;
            ');
            DB::statement('ALTER TABLE transaction_payments ALTER COLUMN transaction_date SET NOT NULL;');
        }

        // transaction_promos
        if (! Schema::hasColumn('transaction_promos', 'transaction_date')) {
            DB::statement('ALTER TABLE transaction_promos ADD COLUMN transaction_date TIMESTAMP WITHOUT TIME ZONE NULL;');
            DB::statement('
                UPDATE transaction_promos pr
                SET transaction_date = t.transaction_date
                FROM transactions t
                WHERE pr.transaction_id = t.id;
            ');
            DB::statement('ALTER TABLE transaction_promos ALTER COLUMN transaction_date SET NOT NULL;');
        }

        // 8. Lepas foreign key lama sebelum melakukan swap tabel
        DB::statement('ALTER TABLE transaction_invoices DROP CONSTRAINT IF EXISTS transaction_invoices_transaction_id_foreign;');
        DB::statement('ALTER TABLE transaction_payments DROP CONSTRAINT IF EXISTS transaction_payments_transaction_id_foreign;');
        DB::statement('ALTER TABLE transaction_promos DROP CONSTRAINT IF EXISTS transaction_promos_transaction_id_foreign;');
        DB::statement('ALTER TABLE transaction_promos DROP CONSTRAINT IF EXISTS transaction_promos_transaction_item_id_foreign;');
        DB::statement('ALTER TABLE transaction_items DROP CONSTRAINT IF EXISTS transaction_items_transaction_id_foreign;');

        // 9. Swap tabel (Zero-loss zero-downtime rename)
        DB::statement('DROP TABLE IF EXISTS legacy_transactions CASCADE;');
        DB::statement('DROP TABLE IF EXISTS legacy_transaction_items CASCADE;');

        DB::statement('ALTER TABLE transactions RENAME TO legacy_transactions;');
        DB::statement('ALTER TABLE transactions_partitioned RENAME TO transactions;');

        DB::statement('ALTER TABLE transaction_items RENAME TO legacy_transaction_items;');
        DB::statement('ALTER TABLE transaction_items_partitioned RENAME TO transaction_items;');

        // 10. Pasang composite foreign keys baru pada child tables ke transactions(id, transaction_date)
        DB::statement('
            ALTER TABLE transaction_invoices
            ADD CONSTRAINT transaction_invoices_transaction_id_foreign
            FOREIGN KEY (transaction_id, transaction_date)
            REFERENCES transactions (id, transaction_date) ON DELETE CASCADE;
        ');

        DB::statement('
            ALTER TABLE transaction_payments
            ADD CONSTRAINT transaction_payments_transaction_id_foreign
            FOREIGN KEY (transaction_id, transaction_date)
            REFERENCES transactions (id, transaction_date) ON DELETE CASCADE;
        ');

        DB::statement('
            ALTER TABLE transaction_promos
            ADD CONSTRAINT transaction_promos_transaction_id_foreign
            FOREIGN KEY (transaction_id, transaction_date)
            REFERENCES transactions (id, transaction_date) ON DELETE CASCADE;
        ');

        DB::statement('
            ALTER TABLE transaction_promos
            ADD CONSTRAINT transaction_promos_transaction_item_id_foreign
            FOREIGN KEY (transaction_item_id, transaction_date)
            REFERENCES transaction_items (id, transaction_date) ON DELETE CASCADE;
        ');

        // 11. Buat High-Performance Composite Indexes pada tabel partitioned
        // transactions
        DB::statement('CREATE INDEX IF NOT EXISTS idx_tx_biz_out_date ON transactions (business_id, outlet_id, transaction_date DESC);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_tx_num ON transactions (transaction_number);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_tx_offline ON transactions (offline_id);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_tx_outlet_date ON transactions (outlet_id, transaction_date DESC);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_tx_outlet_shift ON transactions (outlet_id, shift_id);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_tx_outlet_status_created ON transactions (outlet_id, status, created_at DESC);');

        // transaction_items
        DB::statement('CREATE INDEX IF NOT EXISTS idx_txi_tx_date ON transaction_items (transaction_id, transaction_date);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_txi_biz_prod ON transaction_items (business_id, product_id);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_txi_prod_item ON transaction_items (product_item_id);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_txi_inv_item ON transaction_items (inventory_item_id);');
    }

    /**
     * PostgreSQL Rollback Symmetry (Kembalikan ke skema unpartitioned).
     */
    protected function downPostgreSql(): void
    {
        // 1. Lepas foreign keys baru pada child tables
        DB::statement('ALTER TABLE transaction_promos DROP CONSTRAINT IF EXISTS transaction_promos_transaction_item_id_foreign;');
        DB::statement('ALTER TABLE transaction_promos DROP CONSTRAINT IF EXISTS transaction_promos_transaction_id_foreign;');
        DB::statement('ALTER TABLE transaction_payments DROP CONSTRAINT IF EXISTS transaction_payments_transaction_id_foreign;');
        DB::statement('ALTER TABLE transaction_invoices DROP CONSTRAINT IF EXISTS transaction_invoices_transaction_id_foreign;');

        // 2. Swap tabel kembali ke legacy
        DB::statement('ALTER TABLE transactions RENAME TO transactions_partitioned;');
        DB::statement('ALTER TABLE legacy_transactions RENAME TO transactions;');

        DB::statement('ALTER TABLE transaction_items RENAME TO transaction_items_partitioned;');
        DB::statement('ALTER TABLE legacy_transaction_items RENAME TO transaction_items;');

        // 3. Pasang kembali foreign key legacy asli
        DB::statement('
            ALTER TABLE transaction_items
            ADD CONSTRAINT transaction_items_transaction_id_foreign
            FOREIGN KEY (transaction_id)
            REFERENCES transactions (id) ON DELETE CASCADE;
        ');

        DB::statement('
            ALTER TABLE transaction_invoices
            ADD CONSTRAINT transaction_invoices_transaction_id_foreign
            FOREIGN KEY (transaction_id)
            REFERENCES transactions (id) ON DELETE CASCADE;
        ');

        DB::statement('
            ALTER TABLE transaction_payments
            ADD CONSTRAINT transaction_payments_transaction_id_foreign
            FOREIGN KEY (transaction_id)
            REFERENCES transactions (id) ON DELETE CASCADE;
        ');

        DB::statement('
            ALTER TABLE transaction_promos
            ADD CONSTRAINT transaction_promos_transaction_id_foreign
            FOREIGN KEY (transaction_id)
            REFERENCES transactions (id) ON DELETE CASCADE;
        ');

        DB::statement('
            ALTER TABLE transaction_promos
            ADD CONSTRAINT transaction_promos_transaction_item_id_foreign
            FOREIGN KEY (transaction_item_id)
            REFERENCES transaction_items (id) ON DELETE CASCADE;
        ');

        // 4. Hapus kolom transaction_date dari child tables jika rollback
        if (Schema::hasColumn('transaction_promos', 'transaction_date')) {
            DB::statement('ALTER TABLE transaction_promos DROP COLUMN transaction_date;');
        }
        if (Schema::hasColumn('transaction_payments', 'transaction_date')) {
            DB::statement('ALTER TABLE transaction_payments DROP COLUMN transaction_date;');
        }
        if (Schema::hasColumn('transaction_invoices', 'transaction_date')) {
            DB::statement('ALTER TABLE transaction_invoices DROP COLUMN transaction_date;');
        }

        // 5. Drop tabel partitioned beserta seluruh partisinya
        DB::statement('DROP TABLE IF EXISTS transaction_items_partitioned CASCADE;');
        DB::statement('DROP TABLE IF EXISTS transactions_partitioned CASCADE;');
    }

    /**
     * SQLite Fallback untuk lingkungan testing non-pgsql.
     */
    protected function upSqlite(): void
    {
        if (Schema::hasTable('transactions') && ! Schema::hasColumn('transactions', 'business_id')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->uuid('business_id')->nullable()->after('id');
            });

            // Backfill business_id from outlets
            $txOutlets = DB::table('transactions')
                ->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
                ->select('transactions.id', 'outlets.business_id')
                ->get();

            foreach ($txOutlets as $item) {
                DB::table('transactions')->where('id', $item->id)->update(['business_id' => $item->business_id]);
            }

            // Normalisasi status
            DB::table('transactions')
                ->where('status', 'paid')
                ->update(['status' => 'completed', 'payment_status' => 'paid']);

            DB::table('transactions')
                ->where('status', 'unpaid')
                ->update(['status' => 'completed', 'payment_status' => 'unpaid']);
        }

        if (Schema::hasTable('transaction_items')) {
            Schema::table('transaction_items', function (Blueprint $table) {
                if (! Schema::hasColumn('transaction_items', 'business_id')) {
                    $table->uuid('business_id')->nullable()->after('transaction_id');
                }
                if (! Schema::hasColumn('transaction_items', 'transaction_date')) {
                    $table->timestamp('transaction_date')->nullable()->after('transaction_id');
                }
                if (! Schema::hasColumn('transaction_items', 'metadata')) {
                    $table->json('metadata')->nullable()->after('notes');
                }
            });

            // Backfill transaction_date and business_id
            $itemTx = DB::table('transaction_items')
                ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
                ->select('transaction_items.id', 'transactions.transaction_date', 'transactions.business_id')
                ->get();

            foreach ($itemTx as $item) {
                DB::table('transaction_items')->where('id', $item->id)->update([
                    'transaction_date' => $item->transaction_date,
                    'business_id' => $item->business_id,
                ]);
            }
        }

        if (Schema::hasTable('transaction_invoices') && ! Schema::hasColumn('transaction_invoices', 'transaction_date')) {
            Schema::table('transaction_invoices', function (Blueprint $table) {
                $table->timestamp('transaction_date')->nullable()->after('transaction_id');
            });
            $invTx = DB::table('transaction_invoices')
                ->join('transactions', 'transaction_invoices.transaction_id', '=', 'transactions.id')
                ->select('transaction_invoices.id', 'transactions.transaction_date')
                ->get();
            foreach ($invTx as $item) {
                DB::table('transaction_invoices')->where('id', $item->id)->update(['transaction_date' => $item->transaction_date]);
            }
        }

        if (Schema::hasTable('transaction_payments') && ! Schema::hasColumn('transaction_payments', 'transaction_date')) {
            Schema::table('transaction_payments', function (Blueprint $table) {
                $table->timestamp('transaction_date')->nullable()->after('transaction_id');
            });
            $payTx = DB::table('transaction_payments')
                ->join('transactions', 'transaction_payments.transaction_id', '=', 'transactions.id')
                ->select('transaction_payments.id', 'transactions.transaction_date')
                ->get();
            foreach ($payTx as $item) {
                DB::table('transaction_payments')->where('id', $item->id)->update(['transaction_date' => $item->transaction_date]);
            }
        }

        if (Schema::hasTable('transaction_promos') && ! Schema::hasColumn('transaction_promos', 'transaction_date')) {
            Schema::table('transaction_promos', function (Blueprint $table) {
                $table->timestamp('transaction_date')->nullable()->after('transaction_id');
            });
            $proTx = DB::table('transaction_promos')
                ->join('transactions', 'transaction_promos.transaction_id', '=', 'transactions.id')
                ->select('transaction_promos.id', 'transactions.transaction_date')
                ->get();
            foreach ($proTx as $item) {
                DB::table('transaction_promos')->where('id', $item->id)->update(['transaction_date' => $item->transaction_date]);
            }
        }
    }

    /**
     * SQLite Fallback Rollback.
     */
    protected function downSqlite(): void
    {
        if (Schema::hasTable('transaction_promos') && Schema::hasColumn('transaction_promos', 'transaction_date')) {
            Schema::table('transaction_promos', fn (Blueprint $table) => $table->dropColumn('transaction_date'));
        }
        if (Schema::hasTable('transaction_payments') && Schema::hasColumn('transaction_payments', 'transaction_date')) {
            Schema::table('transaction_payments', fn (Blueprint $table) => $table->dropColumn('transaction_date'));
        }
        if (Schema::hasTable('transaction_invoices') && Schema::hasColumn('transaction_invoices', 'transaction_date')) {
            Schema::table('transaction_invoices', fn (Blueprint $table) => $table->dropColumn('transaction_date'));
        }
        if (Schema::hasTable('transaction_items')) {
            Schema::table('transaction_items', function (Blueprint $table) {
                if (Schema::hasColumn('transaction_items', 'metadata')) {
                    $table->dropColumn('metadata');
                }
                if (Schema::hasColumn('transaction_items', 'transaction_date')) {
                    $table->dropColumn('transaction_date');
                }
                if (Schema::hasColumn('transaction_items', 'business_id')) {
                    $table->dropColumn('business_id');
                }
            });
        }
        if (Schema::hasTable('transactions') && Schema::hasColumn('transactions', 'business_id')) {
            Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('business_id'));
        }
    }
};
