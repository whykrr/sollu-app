<?php

declare(strict_types=1);

namespace App\Enums;

enum ReportVisibilityKeyEnum: string
{
    // Grup 1: Menu Laporan (Sidebar)
    case REPORTS_SALES = 'reports.sales';
    case REPORTS_PRODUCTS = 'reports.products';
    case REPORTS_STOCKS = 'reports.stocks';
    case REPORTS_CASHIERS = 'reports.cashiers';
    case REPORTS_PROMOTIONS = 'reports.promotions';
    case REPORTS_PROFIT_LOSS = 'reports.profit_loss';

    // Grup 2: Dashboard Ringkasan (Overview)
    case OVERVIEW_KPI_SUMMARY = 'overview.kpi_summary';
    case OVERVIEW_FLASH_SUMMARY = 'overview.flash_summary';
    case OVERVIEW_FINANCE_PULSE = 'overview.finance_pulse';
    case OVERVIEW_ACTION_CENTER = 'overview.action_center';
    case OVERVIEW_SALES_TREND = 'overview.sales_trend';
    case OVERVIEW_PEAK_HOURS = 'overview.peak_hours';
    case OVERVIEW_CATEGORY_SALES = 'overview.category_sales';
    case OVERVIEW_PAYMENT_METHODS = 'overview.payment_methods';
    case OVERVIEW_OUTLET_PERFORMANCE = 'overview.outlet_performance';
    case OVERVIEW_MOST_SOLD_PRODUCTS = 'overview.most_sold_products';
    case OVERVIEW_LOW_STOCK_PRODUCTS = 'overview.low_stock_products';
    case OVERVIEW_NOT_SOLD_PRODUCTS = 'overview.not_sold_products';
    case OVERVIEW_RECENT_TRANSACTIONS = 'overview.recent_transactions';

    // Grup 3: Strip Ringkasan KPI di Tiap Halaman Laporan
    case REPORTS_SALES_SUMMARY = 'reports.sales.summary';
    case REPORTS_PRODUCTS_SUMMARY = 'reports.products.summary';
    case REPORTS_STOCKS_SUMMARY = 'reports.stocks.summary';
    case REPORTS_CASHIERS_SUMMARY = 'reports.cashiers.summary';
    case REPORTS_PROMOTIONS_SUMMARY = 'reports.promotions.summary';
    case REPORTS_PROFIT_LOSS_SUMMARY = 'reports.profit_loss.summary';

    public function label(): string
    {
        return match ($this) {
            self::REPORTS_SALES => 'Laporan Penjualan',
            self::REPORTS_PRODUCTS => 'Laporan Produk',
            self::REPORTS_STOCKS => 'Laporan Stock & Aset',
            self::REPORTS_CASHIERS => 'Laporan Shift & Kas',
            self::REPORTS_PROMOTIONS => 'Laporan Promo',
            self::REPORTS_PROFIT_LOSS => 'Laporan Laba Rugi',

            self::OVERVIEW_KPI_SUMMARY => 'Kartu KPI Utama',
            self::OVERVIEW_FLASH_SUMMARY => 'Flash Report & Channel Mix',
            self::OVERVIEW_FINANCE_PULSE => 'Arus Kas & Piutang',
            self::OVERVIEW_ACTION_CENTER => 'Pusat Aksi & Shift Aktif',
            self::OVERVIEW_SALES_TREND => 'Grafik Tren Penjualan',
            self::OVERVIEW_PEAK_HOURS => 'Grafik Jam Sibuk',
            self::OVERVIEW_CATEGORY_SALES => 'Penjualan per Kategori',
            self::OVERVIEW_PAYMENT_METHODS => 'Metode Pembayaran',
            self::OVERVIEW_OUTLET_PERFORMANCE => 'Performa Outlet',
            self::OVERVIEW_MOST_SOLD_PRODUCTS => 'Produk Terlaris',
            self::OVERVIEW_LOW_STOCK_PRODUCTS => 'Stok Kritis',
            self::OVERVIEW_NOT_SOLD_PRODUCTS => 'Produk Tidak Terjual',
            self::OVERVIEW_RECENT_TRANSACTIONS => 'Transaksi Terbaru',

            self::REPORTS_SALES_SUMMARY => 'Ringkasan KPI Penjualan',
            self::REPORTS_PRODUCTS_SUMMARY => 'Ringkasan KPI Produk',
            self::REPORTS_STOCKS_SUMMARY => 'Ringkasan KPI Stock & Aset',
            self::REPORTS_CASHIERS_SUMMARY => 'Ringkasan KPI Shift & Kas',
            self::REPORTS_PROMOTIONS_SUMMARY => 'Ringkasan KPI Promo',
            self::REPORTS_PROFIT_LOSS_SUMMARY => 'Ringkasan KPI Laba Rugi',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::REPORTS_SALES => 'Menampilkan menu Laporan Penjualan pada navigasi samping.',
            self::REPORTS_PRODUCTS => 'Menampilkan menu Laporan Produk pada navigasi samping.',
            self::REPORTS_STOCKS => 'Menampilkan menu Laporan Stock & Aset pada navigasi samping.',
            self::REPORTS_CASHIERS => 'Menampilkan menu Laporan Shift & Kas pada navigasi samping.',
            self::REPORTS_PROMOTIONS => 'Menampilkan menu Laporan Promo pada navigasi samping.',
            self::REPORTS_PROFIT_LOSS => 'Menampilkan menu Laporan Laba Rugi pada navigasi samping.',

            self::OVERVIEW_KPI_SUMMARY => 'Baris kartu Net Omset, Total Transaksi, Rata-rata Order, dan Kesehatan Stok.',
            self::OVERVIEW_FLASH_SUMMARY => 'Ringkasan cepat omset kotor, diskon, pajak, laba kotor, dan proporsi channel.',
            self::OVERVIEW_FINANCE_PULSE => 'Ringkasan arus kas operasional serta status piutang faktur penjualan.',
            self::OVERVIEW_ACTION_CENTER => 'Daftar persetujuan tertunda dan shift kasir yang sedang berjalan.',
            self::OVERVIEW_SALES_TREND => 'Grafik garis perbandingan omset periode ini terhadap periode sebelumnya.',
            self::OVERVIEW_PEAK_HOURS => 'Grafik distribusi jam paling ramai berdasarkan volume transaksi.',
            self::OVERVIEW_CATEGORY_SALES => 'Grafik kontribusi penjualan per kategori produk.',
            self::OVERVIEW_PAYMENT_METHODS => 'Grafik distribusi transaksi berdasarkan metode pembayaran.',
            self::OVERVIEW_OUTLET_PERFORMANCE => 'Peringkat perbandingan performa penjualan antar outlet.',
            self::OVERVIEW_MOST_SOLD_PRODUCTS => 'Tabel daftar produk dengan kuantitas penjualan tertinggi.',
            self::OVERVIEW_LOW_STOCK_PRODUCTS => 'Tabel produk dan bahan baku yang berada di bawah batas minimum.',
            self::OVERVIEW_NOT_SOLD_PRODUCTS => 'Tabel daftar produk yang belum terjual selama periode terpilih.',
            self::OVERVIEW_RECENT_TRANSACTIONS => 'Daftar transaksi penjualan terbaru dari kasir POS maupun faktur.',

            self::REPORTS_SALES_SUMMARY => 'Strip kartu KPI Gross Omset, Diskon, Pajak, dan Net Omset di atas tabel penjualan.',
            self::REPORTS_PRODUCTS_SUMMARY => 'Strip kartu KPI Varian Terjual, Total Qty, dan Omset Produk di atas tabel produk.',
            self::REPORTS_STOCKS_SUMMARY => 'Strip kartu KPI Total Item, Stok Masuk, Stok Keluar, dan Nilai Aset.',
            self::REPORTS_CASHIERS_SUMMARY => 'Strip kartu KPI Total Shift, Kas Sistem, Kas Fisik, dan Selisih Kas.',
            self::REPORTS_PROMOTIONS_SUMMARY => 'Strip kartu KPI Pemakaian Promo, Total Diskon, dan Promo Aktif.',
            self::REPORTS_PROFIT_LOSS_SUMMARY => 'Strip kartu KPI Pendapatan, Laba Kotor, Beban Ops, dan Laba Bersih.',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::REPORTS_SALES,
            self::REPORTS_PRODUCTS,
            self::REPORTS_STOCKS,
            self::REPORTS_CASHIERS,
            self::REPORTS_PROMOTIONS,
            self::REPORTS_PROFIT_LOSS => 'reports_menu',

            self::REPORTS_SALES_SUMMARY,
            self::REPORTS_PRODUCTS_SUMMARY,
            self::REPORTS_STOCKS_SUMMARY,
            self::REPORTS_CASHIERS_SUMMARY,
            self::REPORTS_PROMOTIONS_SUMMARY,
            self::REPORTS_PROFIT_LOSS_SUMMARY => 'report_summaries',

            default => 'overview_sections',
        };
    }

    public function groupLabel(): string
    {
        return match ($this->group()) {
            'reports_menu' => 'Menu Laporan',
            'report_summaries' => 'Strip Ringkasan KPI Laporan',
            default => 'Dashboard Ringkasan',
        };
    }

    public function parentKey(): ?self
    {
        return match ($this) {
            self::REPORTS_SALES_SUMMARY => self::REPORTS_SALES,
            self::REPORTS_PRODUCTS_SUMMARY => self::REPORTS_PRODUCTS,
            self::REPORTS_STOCKS_SUMMARY => self::REPORTS_STOCKS,
            self::REPORTS_CASHIERS_SUMMARY => self::REPORTS_CASHIERS,
            self::REPORTS_PROMOTIONS_SUMMARY => self::REPORTS_PROMOTIONS,
            self::REPORTS_PROFIT_LOSS_SUMMARY => self::REPORTS_PROFIT_LOSS,
            default => null,
        };
    }

    public function feature(): ?FeatureEnum
    {
        return match ($this) {
            self::REPORTS_SALES, self::REPORTS_SALES_SUMMARY => FeatureEnum::REPORT_SALES,
            self::REPORTS_PRODUCTS, self::REPORTS_PRODUCTS_SUMMARY => FeatureEnum::REPORT_PRODUCT,
            self::REPORTS_STOCKS, self::REPORTS_STOCKS_SUMMARY => FeatureEnum::REPORT_INVENTORY,
            self::REPORTS_CASHIERS, self::REPORTS_CASHIERS_SUMMARY => FeatureEnum::REPORT_SHIFT,
            self::REPORTS_PROMOTIONS, self::REPORTS_PROMOTIONS_SUMMARY => FeatureEnum::PROMO_REPORTS,
            self::REPORTS_PROFIT_LOSS, self::REPORTS_PROFIT_LOSS_SUMMARY => FeatureEnum::ADVANCED_REPORTS,

            self::OVERVIEW_FLASH_SUMMARY,
            self::OVERVIEW_SALES_TREND,
            self::OVERVIEW_PEAK_HOURS,
            self::OVERVIEW_PAYMENT_METHODS,
            self::OVERVIEW_OUTLET_PERFORMANCE => FeatureEnum::REPORT_SALES,

            self::OVERVIEW_CATEGORY_SALES,
            self::OVERVIEW_MOST_SOLD_PRODUCTS,
            self::OVERVIEW_NOT_SOLD_PRODUCTS => FeatureEnum::REPORT_PRODUCT,

            self::OVERVIEW_LOW_STOCK_PRODUCTS => FeatureEnum::INVENTORY_MANAGEMENT,

            default => null,
        };
    }

    /**
     * Daftar permission yang relevan (logika OR) sebagai metadata informasi UI.
     *
     * @return array<int, PermissionEnum>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::REPORTS_SALES, self::REPORTS_SALES_SUMMARY => [PermissionEnum::REPORT_SALES],
            self::REPORTS_PRODUCTS, self::REPORTS_PRODUCTS_SUMMARY => [PermissionEnum::REPORT_PRODUCT],
            self::REPORTS_STOCKS, self::REPORTS_STOCKS_SUMMARY => [PermissionEnum::REPORT_INVENTORY],
            self::REPORTS_CASHIERS, self::REPORTS_CASHIERS_SUMMARY => [PermissionEnum::REPORT_SHIFT],
            self::REPORTS_PROMOTIONS, self::REPORTS_PROMOTIONS_SUMMARY => [PermissionEnum::PROMO_VIEW],
            self::REPORTS_PROFIT_LOSS, self::REPORTS_PROFIT_LOSS_SUMMARY => [PermissionEnum::REPORT_PROFIT_LOSS],

            self::OVERVIEW_KPI_SUMMARY => [PermissionEnum::REPORT_SALES, PermissionEnum::INVENTORY_VIEW],
            self::OVERVIEW_FLASH_SUMMARY,
            self::OVERVIEW_SALES_TREND,
            self::OVERVIEW_PEAK_HOURS,
            self::OVERVIEW_PAYMENT_METHODS,
            self::OVERVIEW_OUTLET_PERFORMANCE => [PermissionEnum::REPORT_SALES],

            self::OVERVIEW_FINANCE_PULSE => [PermissionEnum::CASH_FLOW_VIEW, PermissionEnum::SALES_INVOICE_VIEW],
            self::OVERVIEW_ACTION_CENTER => [
                PermissionEnum::TRANSACTION_VIEW,
                PermissionEnum::INVENTORY_VIEW,
                PermissionEnum::CASH_FLOW_VIEW,
                PermissionEnum::SALES_INVOICE_VIEW,
                PermissionEnum::PURCHASE_VIEW,
                PermissionEnum::INVENTORY_OPNAME_VIEW,
                PermissionEnum::INVENTORY_ADJUST_VIEW,
                PermissionEnum::INVENTORY_TRANSFER_VIEW,
                PermissionEnum::INVENTORY_CONVERSION_VIEW,
            ],

            self::OVERVIEW_CATEGORY_SALES,
            self::OVERVIEW_MOST_SOLD_PRODUCTS,
            self::OVERVIEW_NOT_SOLD_PRODUCTS => [PermissionEnum::REPORT_PRODUCT],

            self::OVERVIEW_LOW_STOCK_PRODUCTS => [PermissionEnum::INVENTORY_VIEW],
            self::OVERVIEW_RECENT_TRANSACTIONS => [PermissionEnum::TRANSACTION_VIEW, PermissionEnum::SALES_INVOICE_VIEW],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * @return array<string, bool>
     */
    public static function defaultMap(): array
    {
        $defaults = [];
        foreach (self::cases() as $case) {
            $defaults[$case->value] = true;
        }

        return $defaults;
    }

    /**
     * @return array<int, self>
     */
    public static function overviewCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $case): bool => $case->group() === 'overview_sections'
        ));
    }

    /**
     * Metadata terkelompok untuk UI halaman Pengaturan > Tampilan Laporan.
     *
     * @return array<int, array{key: string, label: string, description: string, items: array<int, array{value: string, label: string, description: string, parent: ?string}>}>
     */
    public static function grouped(): array
    {
        $groupDescriptions = [
            'reports_menu' => 'Pilih laporan yang ditampilkan pada menu navigasi samping. Laporan yang disembunyikan tetap dapat dibuka melalui tautan langsung.',
            'overview_sections' => 'Atur kartu, grafik, dan tabel yang tampil pada halaman Dashboard Ringkasan. Tata letak otomatis menyesuaikan tanpa meninggalkan ruang kosong.',
            'report_summaries' => 'Tampilkan atau sembunyikan baris kartu ringkasan KPI di bagian atas setiap halaman laporan.',
        ];

        $order = ['reports_menu', 'overview_sections', 'report_summaries'];
        $buckets = [];

        foreach (self::cases() as $case) {
            $groupKey = $case->group();
            if (! isset($buckets[$groupKey])) {
                $buckets[$groupKey] = [
                    'key' => $groupKey,
                    'label' => $case->groupLabel(),
                    'description' => $groupDescriptions[$groupKey],
                    'items' => [],
                ];
            }

            $buckets[$groupKey]['items'][] = [
                'value' => $case->value,
                'label' => $case->label(),
                'description' => $case->description(),
                'parent' => $case->parentKey()?->value,
            ];
        }

        $result = [];
        foreach ($order as $groupKey) {
            if (isset($buckets[$groupKey])) {
                $result[] = $buckets[$groupKey];
            }
        }

        return $result;
    }
}
