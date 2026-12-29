<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Pengaturan Inventori"
                description="Atur kebijakan stok negatif, mode persetujuan stok, dan alur mutasi di tokomu."
            />
            <div class="flex items-center gap-1 border-b border-slate-200 mb-4 overflow-x-auto">
                <button
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'stock'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('stock')"
                >
                    <FontAwesomeIcon :icon="faBoxesStacked" />
                    <span>Kebijakan Stok</span>
                </button>

                <button
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'approval'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('approval')"
                >
                    <FontAwesomeIcon :icon="faUserShield" />
                    <span>Persetujuan Stok</span>
                </button>

                <button
                    v-feature="$enums.FeatureEnum.STOCK_CONVERSIONS"
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'conversion'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('conversion')"
                >
                    <FontAwesomeIcon :icon="faArrowsRotate" />
                    <span>Konversi Stok</span>
                </button>

                <button
                    v-feature="$enums.FeatureEnum.STOCK_TRANSFERS"
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'transfer'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('transfer')"
                >
                    <FontAwesomeIcon :icon="faTruckArrowRight" />
                    <span>Mutasi Stok</span>
                </button>

                <button
                    v-feature="$enums.FeatureEnum.STOCK_OPNAME"
                    type="button"
                    class="px-4 py-2.5 text-xs font-semibold border-b-2 transition-colors flex items-center gap-2 cursor-pointer whitespace-nowrap"
                    :class="[
                        activeTab === 'opname'
                            ? 'border-main text-main font-bold'
                            : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300',
                    ]"
                    @click="switchTab('opname')"
                >
                    <FontAwesomeIcon :icon="faClipboardCheck" />
                    <span>Stok Opname</span>
                </button>
            </div>
        </template>

        <!-- Tab 0: Kebijakan Stok (Terpusat) -->
        <div v-show="activeTab === 'stock'" class="grid grid-cols-1 lg:grid-cols-12 gap-4 pb-12">
            <div class="lg:col-span-8 flex flex-col gap-4">
                <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
                        <div>
                            <h3 class="text-sm font-bold text-slate-800">
                                Kebijakan Stok Negatif (Stok Minus)
                            </h3>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Pengaturan terpusat yang berlaku untuk seluruh pengurangan stok di
                                POS Kasir, Faktur Penjualan, Penyesuaian, Mutasi, Konversi, Retur,
                                dan Pembatalan (Void).
                            </p>
                        </div>
                        <span
                            class="badge text-xs font-semibold px-2.5 py-1"
                            :class="
                                formStock.allow_negative_stock ? 'badge-warning' : 'badge-success'
                            "
                        >
                            {{
                                formStock.allow_negative_stock
                                    ? 'Stok Minus Diizinkan'
                                    : 'Ketat (Anti-Minus)'
                            }}
                        </span>
                    </div>

                    <label
                        for="inventory_allow_negative_stock"
                        class="flex items-start justify-between gap-4 p-4 rounded-xl border border-slate-200 cursor-pointer select-none hover:bg-slate-50/80 hover:border-slate-300 transition-colors"
                    >
                        <div class="space-y-1">
                            <div class="text-sm font-bold text-slate-800 flex items-center gap-2">
                                <span>Izinkan Stok Negatif (Minus)</span>
                            </div>
                            <p class="text-xs text-slate-500 leading-relaxed">
                                Jika diaktifkan, transaksi penjualan maupun mutasi keluar tetap
                                dapat diproses meski saldo stok di sistem habis (menjadi minus).
                                Jika dinonaktifkan, seluruh transaksi akan menolak pengurangan stok
                                yang melebihi saldo fisik tersedia.
                            </p>
                        </div>
                        <Switch
                            id="inventory_allow_negative_stock"
                            v-model="formStock.allow_negative_stock"
                            size="md"
                        />
                    </label>
                </div>

                <!-- Opening Balance Lock Status per Outlet -->
                <div
                    v-if="outlets.length > 0"
                    class="bg-white rounded-xl border border-slate-200 p-5 space-y-3"
                >
                    <div class="border-b border-slate-100 pb-3">
                        <h3 class="text-sm font-bold text-slate-800">
                            Kunci Saldo Awal &amp; Koreksi Migrasi per Outlet
                        </h3>
                        <p class="text-xs text-slate-500 mt-0.5">
                            Kunci outlet setelah proses migrasi stok awal selesai agar tidak ada koreksi Non-P&amp;L maupun reklasifikasi lanjutan yang tidak disengaja.
                        </p>
                    </div>
                    <div class="divide-y divide-slate-100">
                        <div
                            v-for="outlet in outlets"
                            :key="outlet.id"
                            class="py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs"
                        >
                            <div>
                                <div class="font-semibold text-slate-800">{{ outlet.name }}</div>
                                <div class="text-[11px] text-slate-500">
                                    {{
                                        outlet.opening_balance_locked_at
                                            ? `Terkunci: ${outlet.opening_balance_lock_reason || 'Pasca-migrasi'}`
                                            : 'Terbuka (koreksi migrasi & reklasifikasi diizinkan)'
                                    }}
                                </div>
                            </div>
                            <span
                                class="badge"
                                :class="
                                    outlet.opening_balance_locked_at
                                        ? 'badge-warning'
                                        : 'badge-success'
                                "
                            >
                                {{ outlet.opening_balance_locked_at ? 'Terkunci' : 'Terbuka' }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Sticky Bottom Action Bar (Tab Kebijakan Stok) -->
                <div
                    class="flex items-center justify-between sticky bottom-4 z-10 bg-white/95 backdrop-blur-xs p-4 rounded-xl border border-slate-200"
                >
                    <div class="text-xs text-slate-500">
                        <span
                            v-if="hasStockChanges"
                            class="text-amber-600 font-medium flex items-center gap-1"
                        >
                            <FontAwesomeIcon :icon="faInfoCircle" />
                            Ada perubahan kebijakan stok yang belum disimpan.
                        </span>
                        <span v-else class="text-slate-400">
                            Kebijakan stok sudah sesuai dengan data tersimpan.
                        </span>
                    </div>

                    <button
                        type="button"
                        class="btn btn-main px-5 py-2 text-sm flex items-center gap-2 cursor-pointer"
                        :disabled="formStock.processing || !hasStockChanges"
                        @click="saveStockSettings"
                    >
                        <FontAwesomeIcon
                            v-if="formStock.processing"
                            :icon="faSpinner"
                            class="animate-spin"
                        />
                        <FontAwesomeIcon v-else :icon="faSave" />
                        <span>{{ formStock.processing ? 'Menyimpan...' : 'Simpan Perubahan' }}</span>
                    </button>
                </div>
            </div>

            <!-- Right Column: Stock Policy Guide -->
            <div class="lg:col-span-4 flex flex-col gap-4">
                <div class="bg-white sticky top-0 rounded-xl border border-slate-200 p-4 space-y-3">
                    <h4
                        class="text-xs font-bold uppercase tracking-wider text-slate-500 border-b border-slate-100 pb-2 flex items-center gap-2"
                    >
                        <FontAwesomeIcon :icon="faBoxesStacked" class="text-main" />
                        <span>Dampak Kebijakan Stok</span>
                    </h4>

                    <div class="space-y-2.5 text-xs text-slate-600 leading-relaxed">
                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Konsisten di Semua Kanal
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Berlaku otomatis untuk POS Kasir (termasuk sinkronisasi realtime ke
                                aplikasi kasir), Faktur Penjualan, Penyesuaian Stok, Mutasi,
                                Konversi, dan Retur.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Perlindungan Sibuk (Anti-Minus)
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Saat dinonaktifkan, sistem mengunci baris saldo stok selama
                                transaksi berlangsung agar tidak terjadi stok minus akibat dua
                                transaksi bersamaan.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab 1: Pengaturan Persetujuan Stok (SoD) -->
        <div
            v-show="activeTab === 'approval'"
            v-feature.mask="$enums.FeatureEnum.DOUBLE_AUTHORIZATION"
            class="grid grid-cols-1 lg:grid-cols-12 gap-4 pb-12"
        >
            <!-- Left Column: Mode & Rules Configuration -->
            <div class="lg:col-span-8 flex flex-col gap-4">
                <!-- 2-Card Mode Selector -->
                <div class="bg-white rounded-xl border border-slate-200 p-4 sm:p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-bold text-slate-800">Mode Persetujuan Stok</h3>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Pilih alur kerja yang paling sesuai dengan operasional tokomu saat
                                ini.
                            </p>
                        </div>
                        <span
                            class="badge text-xs font-semibold px-2.5 py-1"
                            :class="formSod.enabled ? 'badge-info' : 'badge-gray'"
                        >
                            {{
                                formSod.enabled
                                    ? 'Aktif: Wajib Persetujuan'
                                    : 'Aktif: Langsung Selesai'
                            }}
                        </span>
                    </div>

                    <div
                        role="radiogroup"
                        aria-label="Mode Persetujuan Stok"
                        class="grid grid-cols-1 sm:grid-cols-2 gap-3"
                    >
                        <!-- Option 1: Langsung Selesai -->
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="!formSod.enabled"
                            class="text-left rounded-xl border p-4 transition-colors cursor-pointer flex flex-col justify-between gap-3"
                            :class="
                                !formSod.enabled
                                    ? 'border-slate-700 bg-slate-50/80 ring-1 ring-slate-700'
                                    : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                            "
                            @click="formSod.enabled = false"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div class="flex items-center gap-2.5">
                                    <div
                                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg"
                                        :class="
                                            !formSod.enabled
                                                ? 'bg-slate-700 text-white'
                                                : 'bg-slate-100 text-slate-500'
                                        "
                                    >
                                        <FontAwesomeIcon :icon="faBolt" class="text-sm" />
                                    </div>
                                    <div>
                                        <div class="text-sm font-bold text-slate-800">
                                            Langsung Selesai
                                        </div>
                                        <span class="text-[11px] font-medium text-slate-500">
                                            Cocok untuk tim kecil
                                        </span>
                                    </div>
                                </div>

                                <FontAwesomeIcon
                                    v-if="!formSod.enabled"
                                    :icon="faCircleCheck"
                                    class="text-slate-700 text-base shrink-0 mt-0.5"
                                />
                                <span
                                    v-else
                                    class="h-4 w-4 rounded-full border border-slate-300 shrink-0 mt-0.5"
                                />
                            </div>

                            <p class="text-xs text-slate-600 leading-relaxed">
                                Staf bisa langsung menyimpan dan menerapkan perubahan stok tanpa
                                menunggu persetujuan orang lain.
                            </p>
                        </button>

                        <!-- Option 2: Wajib Persetujuan Supervisor -->
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="formSod.enabled"
                            class="text-left rounded-xl border p-4 transition-colors cursor-pointer flex flex-col justify-between gap-3"
                            :class="
                                formSod.enabled
                                    ? 'border-sky-600 bg-sky-50/60 ring-1 ring-sky-600'
                                    : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                            "
                            @click="formSod.enabled = true"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div class="flex items-center gap-2.5">
                                    <div
                                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg"
                                        :class="
                                            formSod.enabled
                                                ? 'bg-sky-600 text-white'
                                                : 'bg-slate-100 text-slate-500'
                                        "
                                    >
                                        <FontAwesomeIcon :icon="faUserShield" class="text-sm" />
                                    </div>
                                    <div>
                                        <div class="text-sm font-bold text-slate-800">
                                            Wajib Persetujuan Supervisor
                                        </div>
                                        <span
                                            class="text-[11px] font-medium"
                                            :class="
                                                formSod.enabled ? 'text-sky-700' : 'text-slate-500'
                                            "
                                        >
                                            Kontrol lebih ketat
                                        </span>
                                    </div>
                                </div>

                                <FontAwesomeIcon
                                    v-if="formSod.enabled"
                                    :icon="faCircleCheck"
                                    class="text-sky-600 text-base shrink-0 mt-0.5"
                                />
                                <span
                                    v-else
                                    class="h-4 w-4 rounded-full border border-slate-300 shrink-0 mt-0.5"
                                />
                            </div>

                            <p class="text-xs text-slate-600 leading-relaxed">
                                Setiap perubahan stok harus diperiksa dan disetujui oleh atasan atau
                                staf lain yang berwenang, bukan oleh pembuatnya sendiri.
                            </p>
                        </button>
                    </div>
                </div>

                <!-- Scope Info Card -->
                <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
                    <div class="border-b border-slate-100 pb-3">
                        <h4 class="text-sm font-bold text-slate-800 flex items-center gap-2">
                            <FontAwesomeIcon :icon="faSliders" class="text-main" />
                            <span>Cakupan Aturan per Transaksi</span>
                        </h4>
                        <p class="text-xs text-slate-500 mt-0.5">
                            Pengaturan mode di atas berlaku seragam untuk seluruh transaksi stok di
                            tokomu:
                        </p>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faSliders" class="text-slate-500 text-xs" />
                                <span>Penyesuaian Stok</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Perubahan stok disimpan sebagai pengajuan dan baru mengubah saldo setelah disetujui supervisor.'
                                        : 'Staf bisa langsung klik "Simpan & Terapkan" untuk mengubah jumlah stok seketika, atau simpan sebagai draf.'
                                }}
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="faBoxesStacked"
                                    class="text-slate-500 text-xs"
                                />
                                <span>Stok Opname</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Hasil hitung fisik diajukan untuk diperiksa dan disetujui supervisor sebelum selisih stok diterapkan.'
                                        : 'Staf bisa langsung menyelesaikan hasil hitung fisik dan memperbarui selisih stok.'
                                }}
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faStore" class="text-slate-500 text-xs" />
                                <span>Mutasi Stok Antar-Cabang</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Pengajuan mutasi stok perlu disetujui supervisor lebih dulu sebelum dikirim/diterapkan, dan penerima harus berbeda dari pengirim/pengaju.'
                                        : 'Staf bisa langsung mengirim atau menyelesaikan mutasi stok sesuai metode yang dikonfigurasi.'
                                }}
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="faBagShopping"
                                    class="text-slate-500 text-xs"
                                />
                                <span>Pesanan Pembelian (PO) &amp; Penerimaan</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'PO ke pemasok perlu disetujui supervisor lebih dulu, dan penerimaan barang dicatat oleh staf berbeda.'
                                        : 'Pembuat PO bisa langsung memesan ke pemasok sekaligus mencatat barang masuk di toko.'
                                }}
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="faArrowsRotate"
                                    class="text-slate-500 text-xs"
                                />
                                <span>Konversi Stok (Pecah / Gabung Barang)</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Pengajuan konversi stok wajib disetujui supervisor terlebih dulu (pembuat ≠ penyetuju). Pada alur Konfirmasi Terima, penerima juga harus berbeda dari pembuat.'
                                        : 'Staf bisa langsung menerapkan konversi stok tanpa menunggu persetujuan supervisor.'
                                }}
                            </p>
                        </div>

                        <div
                            v-feature.hide="$enums.FeatureEnum.SALES_RETURN"
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="faRotateLeft"
                                    class="text-slate-500 text-xs"
                                />
                                <span>Retur Penjualan (Nota Kredit)</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Pengajuan retur penjualan wajib diperiksa dan disetujui supervisor yang berbeda dari pembuat sebelum stok, piutang, atau kas berubah.'
                                        : 'Staf berwenang dapat langsung memproses retur penjualan dan nota kredit tanpa antrean persetujuan.'
                                }}
                            </p>
                        </div>

                        <div
                            v-feature.hide="$enums.FeatureEnum.INTERNAL_CONSUMPTION"
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="faBoxOpen"
                                    class="text-slate-500 text-xs"
                                />
                                <span>Pemakaian Internal</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Pengajuan pengeluaran stok internal (sampel, promosi, konsumsi staf) wajib disetujui supervisor sebelum saldo dipotong.'
                                        : 'Staf berwenang dapat langsung mencatat dan memotong stok pemakaian internal tanpa antrean persetujuan.'
                                }}
                            </p>
                        </div>

                        <div
                            v-feature.hide="$enums.FeatureEnum.LANDED_COST"
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1"
                        >
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon
                                    :icon="faCoins"
                                    class="text-slate-500 text-xs"
                                />
                                <span>Biaya Tambahan Pembelian (Landed Cost)</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Alokasi ongkos kirim, bea cukai, atau bongkar muat wajib disetujui supervisor sebelum HPP dan varians diperbarui.'
                                        : 'Staf berwenang dapat langsung menerapkan alokasi biaya tambahan pembelian ke Surat Jalan terkait.'
                                }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Owner Bypass Card (Hanya tampil saat mode persetujuan aktif) -->
                <div
                    v-if="formSod.enabled"
                    class="bg-white rounded-xl border border-slate-200 p-5 space-y-3"
                >
                    <div class="flex items-start justify-between gap-4">
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faKey" class="text-amber-500" />
                                <span>Izinkan Pemilik Menyetujui Transaksi Sendiri</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Dalam kondisi mendesak, pemilik usaha (Owner) tetap bisa menyetujui
                                pengajuan stok yang dibuatnya sendiri meskipun mode persetujuan
                                sedang aktif.
                            </p>
                        </div>
                        <Switch v-model="formSod.allow_owner_bypass" size="md" />
                    </div>
                </div>

                <!-- Rejected Document Policy Card -->
                <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
                    <div class="border-b border-slate-100 pb-3">
                        <h4 class="text-sm font-bold text-slate-800 flex items-center gap-2">
                            <FontAwesomeIcon :icon="faRotateLeft" class="text-main" />
                            <span>Penanganan Dokumen Ditolak</span>
                        </h4>
                        <p class="text-xs text-slate-500 mt-0.5">
                            Pemilik dokumen dan akun utama (Owner) selalu dapat merevisi atau
                            menghapus pengajuan inventaris yang ditolak. Atur apakah pengguna lain
                            di outlet terkait juga diizinkan.
                        </p>
                    </div>

                    <label
                        for="inventory_allow_non_owner_rejected_edit"
                        class="flex items-start justify-between gap-4 p-3.5 rounded-xl border border-slate-200 cursor-pointer select-none hover:bg-slate-50/80 transition-colors"
                    >
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800">
                                Izinkan pengguna lain merevisi dokumen ditolak
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Jika diaktifkan, staf lain yang memiliki izin Edit di outlet terkait
                                dapat merevisi dan mengajukan ulang dokumen berstatus Ditolak milik
                                pengguna lain. Default nonaktif demi akuntabilitas pengaju.
                            </p>
                        </div>
                        <Switch
                            id="inventory_allow_non_owner_rejected_edit"
                            v-model="formSod.allow_non_owner_rejected_edit"
                            size="md"
                        />
                    </label>

                    <label
                        for="inventory_allow_non_owner_rejected_delete"
                        class="flex items-start justify-between gap-4 p-3.5 rounded-xl border border-slate-200 cursor-pointer select-none hover:bg-slate-50/80 transition-colors"
                    >
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800">
                                Izinkan pengguna lain menghapus dokumen ditolak
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Jika diaktifkan, staf lain yang memiliki izin Hapus di outlet
                                terkait dapat menghapus dokumen berstatus Ditolak milik pengguna
                                lain (misal pengaju sudah tidak aktif). Default nonaktif.
                            </p>
                        </div>
                        <Switch
                            id="inventory_allow_non_owner_rejected_delete"
                            v-model="formSod.allow_non_owner_rejected_delete"
                            size="md"
                        />
                    </label>
                </div>

                <!-- Sticky Bottom Action Bar (Tab Persetujuan) -->
                <div
                    class="flex items-center justify-between sticky bottom-4 z-10 bg-white/95 backdrop-blur-xs p-4 rounded-xl border border-slate-200"
                >
                    <div class="text-xs text-slate-500">
                        <span
                            v-if="hasSodChanges"
                            class="text-amber-600 font-medium flex items-center gap-1"
                        >
                            <FontAwesomeIcon :icon="faInfoCircle" />
                            Ada perubahan pengaturan yang belum disimpan.
                        </span>
                        <span v-else class="text-slate-400">
                            Pengaturan sudah sesuai dengan data tersimpan.
                        </span>
                    </div>

                    <button
                        type="button"
                        class="btn btn-main px-5 py-2 text-sm flex items-center gap-2 cursor-pointer"
                        :disabled="formSod.processing || !hasSodChanges"
                        @click="saveSodSettings"
                    >
                        <FontAwesomeIcon
                            v-if="formSod.processing"
                            :icon="faSpinner"
                            class="animate-spin"
                        />
                        <FontAwesomeIcon v-else :icon="faSave" />
                        <span>{{ formSod.processing ? 'Menyimpan...' : 'Simpan Perubahan' }}</span>
                    </button>
                </div>
            </div>

            <!-- Right Column: Guide & Explanations -->
            <div class="lg:col-span-4 flex flex-col gap-4">
                <div class="bg-white sticky top-0 rounded-xl border border-slate-200 p-4 space-y-3">
                    <h4
                        class="text-xs font-bold uppercase tracking-wider text-slate-500 border-b border-slate-100 pb-2 flex items-center gap-2"
                    >
                        <FontAwesomeIcon :icon="faShieldHalved" class="text-main" />
                        <span>Kapan Perlu Persetujuan?</span>
                    </h4>

                    <div class="space-y-2.5 text-xs text-slate-600 leading-relaxed">
                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Kontrol Ganda (2 Orang Berbeda)
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Setiap transaksi yang mengubah nilai stok diperiksa oleh minimal dua
                                orang berbeda.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Cegah Selisih &amp; Penyalahgunaan
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Mengurangi risiko barang hilang yang ditutupi lewat penyesuaian stok
                                rusak fiktif.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">Lebih Siap Saat Audit</div>
                            <p class="text-[11px] text-slate-500">
                                Riwayat pengajuan dan persetujuan tercatat rapi untuk
                                pertanggungjawaban pembukuan toko.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab 2: Pengaturan Konversi Stok -->
        <div
            v-show="activeTab === 'conversion'"
            v-feature.mask="$enums.FeatureEnum.STOCK_CONVERSIONS"
            class="grid grid-cols-1 lg:grid-cols-12 gap-4 pb-12"
        >
            <!-- Left Column: Workflow & Cross-Outlet Configuration -->
            <div class="lg:col-span-8 flex flex-col gap-4">
                <!-- Alur Dokumen Konversi -->
                <div class="bg-white rounded-xl border border-slate-200 p-4 sm:p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-bold text-slate-800">
                                Alur Dokumen Konversi Stok
                            </h3>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Berlaku seragam untuk konversi dalam outlet maupun lintas outlet.
                            </p>
                        </div>
                        <span
                            class="badge text-xs font-semibold px-2.5 py-1"
                            :class="
                                formConversion.workflow_mode === 'with_receipt'
                                    ? 'badge-purple'
                                    : 'badge-info'
                            "
                        >
                            {{
                                formConversion.workflow_mode === 'with_receipt'
                                    ? 'Alur: Dengan Konfirmasi Terima'
                                    : 'Alur: Langsung Selesai'
                            }}
                        </span>
                    </div>

                    <div
                        role="radiogroup"
                        aria-label="Alur Dokumen Konversi Stok"
                        class="grid grid-cols-1 sm:grid-cols-2 gap-3"
                    >
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="formConversion.workflow_mode === 'direct'"
                            class="text-left rounded-xl border p-4 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer flex flex-col justify-between gap-2"
                            :class="
                                formConversion.workflow_mode === 'direct'
                                    ? 'border-sky-600 bg-sky-50/60 ring-1 ring-sky-600'
                                    : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                            "
                            @click="formConversion.workflow_mode = 'direct'"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="text-sm font-bold text-slate-800">
                                        Opsi 1: Langsung Selesai
                                    </div>
                                    <span class="text-[11px] font-medium text-slate-500">
                                        {{
                                            formSod.enabled
                                                ? 'Draf → Ajukan → Approval → Selesai'
                                                : 'Draf → Terapkan → Selesai'
                                        }}
                                    </span>
                                </div>
                                <FontAwesomeIcon
                                    v-if="formConversion.workflow_mode === 'direct'"
                                    :icon="faCircleCheck"
                                    class="text-sky-600 text-base shrink-0 mt-0.5"
                                />
                                <span
                                    v-else
                                    class="h-4 w-4 rounded-full border border-slate-300 shrink-0 mt-0.5"
                                />
                            </div>
                            <p class="text-xs text-slate-600 leading-relaxed">
                                Saat diterapkan atau disetujui, stok sumber langsung terpotong dan
                                stok barang tujuan langsung bertambah seketika.
                            </p>
                        </button>

                        <button
                            type="button"
                            role="radio"
                            :aria-checked="formConversion.workflow_mode === 'with_receipt'"
                            class="text-left rounded-xl border p-4 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer flex flex-col justify-between gap-2"
                            :class="
                                formConversion.workflow_mode === 'with_receipt'
                                    ? 'border-purple-600 bg-purple-50/60 ring-1 ring-purple-600'
                                    : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                            "
                            @click="formConversion.workflow_mode = 'with_receipt'"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="text-sm font-bold text-slate-800">
                                        Opsi 2: Dengan Konfirmasi Terima
                                    </div>
                                    <span class="text-[11px] font-medium text-slate-500">
                                        {{
                                            formSod.enabled
                                                ? 'Draf → Ajukan → Approval → Terima → Selesai'
                                                : 'Draf → Terapkan → Terima → Selesai'
                                        }}
                                    </span>
                                </div>
                                <FontAwesomeIcon
                                    v-if="formConversion.workflow_mode === 'with_receipt'"
                                    :icon="faCircleCheck"
                                    class="text-purple-600 text-base shrink-0 mt-0.5"
                                />
                                <span
                                    v-else
                                    class="h-4 w-4 rounded-full border border-slate-300 shrink-0 mt-0.5"
                                />
                            </div>
                            <p class="text-xs text-slate-600 leading-relaxed">
                                Stok sumber terpotong saat diterapkan/disetujui, lalu stok hasil
                                baru masuk setelah staf mengonfirmasi fisik yang diterima.
                            </p>
                        </button>
                    </div>
                </div>

                <!-- Toggle Konversi Lintas Outlet -->
                <div
                    v-feature.mask="$enums.FeatureEnum.STOCK_TRANSFERS"
                    class="bg-white rounded-xl border border-slate-200 p-5 space-y-3"
                >
                    <div class="flex items-start justify-between gap-4">
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faStore" class="text-main" />
                                <span>Izinkan Konversi Stok Lintas Outlet</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Memungkinkan gudang/outlet asal memecah stok (misal Dus) langsung
                                menjadi barang eceran (Pcs) di cabang tujuan yang tidak menyimpan
                                stok kemasan besar.
                            </p>
                            <p
                                v-if="activeOutletsCount <= 1"
                                class="text-[11px] text-amber-600 font-medium"
                            >
                                Tokomu saat ini baru memiliki 1 outlet aktif. Opsi lintas outlet
                                akan muncul di form setelah kamu memiliki minimal 2 outlet aktif.
                            </p>
                        </div>
                        <Switch v-model="formConversion.allow_cross_outlet" size="md" />
                    </div>
                </div>

                <!-- Toggle Permintaan Stok (Pull / Request) Konversi -->
                <div v-feature.mask="$enums.FeatureEnum.STOCK_TRANSFERS">
                    <StockRequestSettingsSection
                        v-model:allow-stock-request="formConversion.allow_stock_request"
                        v-model:allow-partial-fulfillment="formConversion.allow_partial_fulfillment"
                        id-prefix="conversion"
                        :disabled="!formConversion.allow_cross_outlet"
                        :dependency-hint="
                            !formConversion.allow_cross_outlet
                                ? 'Aktifkan pengaturan Izinkan Konversi Stok Lintas Outlet terlebih dahulu untuk memakai alur permintaan stok.'
                                : ''
                        "
                        title="Izinkan Permintaan Konversi Stok Antar-Outlet (Request)"
                    />
                </div>

                <!-- Toggle Visibilitas HPP Konversi -->
                <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                    <div class="flex items-start justify-between gap-4">
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faEye" class="text-main" />
                                <span>Tampilkan Informasi HPP pada Konversi Stok</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Menampilkan estimasi &amp; rincian HPP (biaya persediaan) pada form,
                                detail dokumen, dan PDF Konversi Stok khusus untuk Pemilik &amp;
                                peran yang memiliki hak akses
                                <em>Akses Melihat HPP &amp; Nilai Stok</em>. Jika dinonaktifkan,
                                seluruh info HPP akan disembunyikan dari semua pengguna termasuk
                                Pemilik.
                            </p>
                        </div>
                        <Switch v-model="formConversion.show_hpp" size="md" />
                    </div>
                </div>

                <!-- Sticky Bottom Action Bar (Tab Konversi) -->
                <div
                    class="flex items-center justify-between sticky bottom-4 z-10 bg-white/95 backdrop-blur-xs p-4 rounded-xl border border-slate-200"
                >
                    <div class="text-xs text-slate-500">
                        <span
                            v-if="hasConversionChanges"
                            class="text-amber-600 font-medium flex items-center gap-1"
                        >
                            <FontAwesomeIcon :icon="faInfoCircle" />
                            Ada perubahan pengaturan konversi yang belum disimpan.
                        </span>
                        <span v-else class="text-slate-400">
                            Pengaturan konversi sudah sesuai dengan data tersimpan.
                        </span>
                    </div>

                    <button
                        type="button"
                        class="btn btn-main px-5 py-2 text-sm flex items-center gap-2 cursor-pointer"
                        :disabled="formConversion.processing || !hasConversionChanges"
                        @click="saveConversionSettings"
                    >
                        <FontAwesomeIcon
                            v-if="formConversion.processing"
                            :icon="faSpinner"
                            class="animate-spin"
                        />
                        <FontAwesomeIcon v-else :icon="faSave" />
                        <span>{{
                            formConversion.processing ? 'Menyimpan...' : 'Simpan Perubahan'
                        }}</span>
                    </button>
                </div>
            </div>

            <!-- Right Column: Conversion Guide -->
            <div class="lg:col-span-4 flex flex-col gap-4">
                <div class="bg-white sticky top-0 rounded-xl border border-slate-200 p-4 space-y-3">
                    <h4
                        class="text-xs font-bold uppercase tracking-wider text-slate-500 border-b border-slate-100 pb-2 flex items-center gap-2"
                    >
                        <FontAwesomeIcon :icon="faArrowsRotate" class="text-main" />
                        <span>Panduan Konversi Stok</span>
                    </h4>

                    <div class="space-y-2.5 text-xs text-slate-600 leading-relaxed">
                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Konservasi Nilai HPP Otomatis
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Total nilai HPP barang sumber otomatis dibagi rata ke kuantitas
                                target barang tujuan sesuai standar persediaan (PSAK 14).
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Kapan Pakai Konfirmasi Terima?
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Cocok jika admin gudang menerbitkan surat bongkar/kirim dan staf rak
                                atau cabang lain bertugas menghitung fisik hasil pecahan.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Filter Ketat Katalog Cabang
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Pada konversi lintas outlet, barang tujuan otomatis hanya
                                menampilkan produk yang memang aktif di cabang tujuan.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab 3: Pengaturan Mutasi Stok -->
        <div
            v-show="activeTab === 'transfer'"
            v-feature.mask="$enums.FeatureEnum.STOCK_TRANSFERS"
            class="grid grid-cols-1 lg:grid-cols-12 gap-4 pb-12"
        >
            <!-- Left Column: Transfer Method & HPP Configuration -->
            <div class="lg:col-span-8 flex flex-col gap-4">
                <div class="bg-white rounded-xl border border-slate-200 p-4 sm:p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-bold text-slate-800">
                                Metode Mutasi Stok Antar-Outlet
                            </h3>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Menentukan alur pemindahan stok secara global untuk seluruh dokumen
                                mutasi di Web dan POS Client.
                            </p>
                        </div>
                        <span
                            class="badge text-xs font-semibold px-2.5 py-1"
                            :class="
                                formTransfer.transfer_mode === 'two_step'
                                    ? 'badge-purple'
                                    : 'badge-info'
                            "
                        >
                            {{
                                formTransfer.transfer_mode === 'two_step'
                                    ? 'Metode: Kirim & Terima (2-Langkah)'
                                    : 'Metode: Transfer Langsung (1-Langkah)'
                            }}
                        </span>
                    </div>

                    <div
                        role="radiogroup"
                        aria-label="Metode Mutasi Stok Antar-Outlet"
                        class="grid grid-cols-1 sm:grid-cols-2 gap-3"
                    >
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="formTransfer.transfer_mode === 'direct'"
                            class="text-left rounded-xl border p-4 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer flex flex-col justify-between gap-2"
                            :class="
                                formTransfer.transfer_mode === 'direct'
                                    ? 'border-sky-600 bg-sky-50/60 ring-1 ring-sky-600'
                                    : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                            "
                            @click="formTransfer.transfer_mode = 'direct'"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="text-sm font-bold text-slate-800">
                                        Opsi 1: Transfer Langsung (1-Langkah)
                                    </div>
                                    <span class="text-[11px] font-medium text-slate-500">
                                        {{
                                            formSod.enabled
                                                ? 'Draf → Pengajuan → Setujui → Selesai'
                                                : 'Draf → Terapkan → Selesai'
                                        }}
                                    </span>
                                </div>
                                <FontAwesomeIcon
                                    v-if="formTransfer.transfer_mode === 'direct'"
                                    :icon="faCircleCheck"
                                    class="text-sky-600 text-base shrink-0 mt-0.5"
                                />
                                <span
                                    v-else
                                    class="h-4 w-4 rounded-full border border-slate-300 shrink-0 mt-0.5"
                                />
                            </div>
                            <p class="text-xs text-slate-600 leading-relaxed">
                                Stok outlet asal terpotong dan stok outlet tujuan langsung bertambah
                                secara atomik. Otomatis beralih ke 2-Langkah apabila pengguna tidak
                                memiliki akses outlet tujuan.
                            </p>
                        </button>

                        <button
                            type="button"
                            role="radio"
                            :aria-checked="formTransfer.transfer_mode === 'two_step'"
                            class="text-left rounded-xl border p-4 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer flex flex-col justify-between gap-2"
                            :class="
                                formTransfer.transfer_mode === 'two_step'
                                    ? 'border-purple-600 bg-purple-50/60 ring-1 ring-purple-600'
                                    : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                            "
                            @click="formTransfer.transfer_mode = 'two_step'"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="text-sm font-bold text-slate-800">
                                        Opsi 2: Kirim &amp; Terima (2-Langkah)
                                    </div>
                                    <span class="text-[11px] font-medium text-slate-500">
                                        {{
                                            formSod.enabled
                                                ? 'Draf → Pengajuan → Dalam Perjalanan → Terima → Selesai'
                                                : 'Draf → Dalam Perjalanan → Terima → Selesai'
                                        }}
                                    </span>
                                </div>
                                <FontAwesomeIcon
                                    v-if="formTransfer.transfer_mode === 'two_step'"
                                    :icon="faCircleCheck"
                                    class="text-purple-600 text-base shrink-0 mt-0.5"
                                />
                                <span
                                    v-else
                                    class="h-4 w-4 rounded-full border border-slate-300 shrink-0 mt-0.5"
                                />
                            </div>
                            <p class="text-xs text-slate-600 leading-relaxed">
                                Stok outlet asal terpotong seketika saat dikirim/disetujui
                                (<em>In-Transit</em>), lalu outlet tujuan mengonfirmasi fisik yang
                                diterima beserta selisih transit jika ada.
                            </p>
                        </button>
                    </div>
                </div>

                <!-- Toggle Permintaan Stok (Pull / Request) Mutasi -->
                <StockRequestSettingsSection
                    v-model:allow-stock-request="formTransfer.allow_stock_request"
                    v-model:allow-partial-fulfillment="formTransfer.allow_partial_fulfillment"
                    id-prefix="transfer"
                    title="Izinkan Permintaan Mutasi Stok Antar-Outlet (Request)"
                />

                <!-- Toggle Visibilitas HPP Mutasi Stok -->
                <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
                    <div class="flex items-start justify-between gap-4">
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faEye" class="text-main" />
                                <span>Tampilkan Informasi HPP pada Mutasi Stok</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Menampilkan estimasi &amp; rincian HPP pengiriman pada form, detail
                                dokumen, PDF, dan struk thermal khusus untuk Pemilik &amp; peran
                                yang memiliki hak akses
                                <em>Akses Melihat HPP &amp; Nilai Stok</em>. Jika dinonaktifkan,
                                seluruh info HPP akan disembunyikan dari semua pengguna termasuk
                                Pemilik.
                            </p>
                        </div>
                        <Switch v-model="formTransfer.show_hpp" size="md" />
                    </div>
                </div>

                <!-- Sticky Bottom Action Bar (Tab Mutasi) -->
                <div
                    class="flex items-center justify-between sticky bottom-4 z-10 bg-white/95 backdrop-blur-xs p-4 rounded-xl border border-slate-200"
                >
                    <div class="text-xs text-slate-500">
                        <span
                            v-if="hasTransferChanges"
                            class="text-amber-600 font-medium flex items-center gap-1"
                        >
                            <FontAwesomeIcon :icon="faInfoCircle" />
                            Ada perubahan pengaturan mutasi stok yang belum disimpan.
                        </span>
                        <span v-else class="text-slate-400">
                            Pengaturan mutasi stok sudah sesuai dengan data tersimpan.
                        </span>
                    </div>

                    <button
                        type="button"
                        class="btn btn-main px-5 py-2 text-sm flex items-center gap-2 cursor-pointer"
                        :disabled="formTransfer.processing || !hasTransferChanges"
                        @click="saveTransferSettings"
                    >
                        <FontAwesomeIcon
                            v-if="formTransfer.processing"
                            :icon="faSpinner"
                            class="animate-spin"
                        />
                        <FontAwesomeIcon v-else :icon="faSave" />
                        <span>{{
                            formTransfer.processing ? 'Menyimpan...' : 'Simpan Perubahan'
                        }}</span>
                    </button>
                </div>
            </div>

            <!-- Right Column: Transfer Guide -->
            <div class="lg:col-span-4 flex flex-col gap-4">
                <div class="bg-white sticky top-0 rounded-xl border border-slate-200 p-4 space-y-3">
                    <h4
                        class="text-xs font-bold uppercase tracking-wider text-slate-500 border-b border-slate-100 pb-2 flex items-center gap-2"
                    >
                        <FontAwesomeIcon :icon="faTruckArrowRight" class="text-main" />
                        <span>Panduan Mutasi Stok</span>
                    </h4>

                    <div class="space-y-2.5 text-xs text-slate-600 leading-relaxed">
                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Snapshot HPP Saat Pengiriman
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Pada mode 2-Langkah, HPP outlet asal dikunci saat barang dikirim
                                agar nilai persediaan yang masuk ke outlet tujuan tetap konsisten.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Fallback Otomatis Lintas Akses
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Jika metode 1-Langkah dipilih namun staf tidak memiliki akses ke
                                outlet tujuan, sistem otomatis mewajibkan konfirmasi terima di
                                outlet tujuan.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Pencatatan Selisih Transit
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Pada mode Kirim &amp; Terima, barang yang rusak atau susut selama
                                perjalanan dicatat kuantitas riil beserta alasannya saat diterima.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab 4: Pengaturan Stok Opname -->
        <div
            v-show="activeTab === 'opname'"
            v-feature.mask="$enums.FeatureEnum.STOCK_OPNAME"
            class="grid grid-cols-1 lg:grid-cols-12 gap-4 pb-12"
        >
            <div class="lg:col-span-8 flex flex-col gap-4">
                <div class="bg-white rounded-xl border border-slate-200 p-4 sm:p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-bold text-slate-800">Alur Stok Opname</h3>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Pilih alur sederhana untuk hitung cepat harian (UMKM) atau alur
                                bertahap standar audit ERP untuk tim &amp; SKU besar.
                            </p>
                        </div>
                        <span
                            class="badge text-xs font-semibold px-2.5 py-1"
                            :class="formOpname.mode === 'managed' ? 'badge-purple' : 'badge-info'"
                        >
                            {{
                                formOpname.mode === 'managed'
                                    ? 'Mode: Terkelola (Bertahap)'
                                    : 'Mode: Cepat (1-Langkah)'
                            }}
                        </span>
                    </div>

                    <div
                        role="radiogroup"
                        aria-label="Mode Alur Stok Opname"
                        class="grid grid-cols-1 sm:grid-cols-2 gap-3"
                    >
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="formOpname.mode === 'quick'"
                            class="text-left rounded-xl border p-4 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer flex flex-col justify-between gap-2"
                            :class="
                                formOpname.mode === 'quick'
                                    ? 'border-sky-600 bg-sky-50/60 ring-1 ring-sky-600'
                                    : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                            "
                            @click="formOpname.mode = 'quick'"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="text-sm font-bold text-slate-800">
                                        Opsi 1: Opname Cepat (1-Langkah)
                                    </div>
                                    <span class="text-[11px] font-medium text-slate-500">
                                        Cocok untuk tim kecil / UMKM
                                    </span>
                                </div>
                                <FontAwesomeIcon
                                    v-if="formOpname.mode === 'quick'"
                                    :icon="faCircleCheck"
                                    class="text-sky-600 text-base shrink-0 mt-0.5"
                                />
                                <span
                                    v-else
                                    class="h-4 w-4 rounded-full border border-slate-300 shrink-0 mt-0.5"
                                />
                            </div>
                            <p class="text-xs text-slate-600 leading-relaxed">
                                Pilih barang, catat fisik, langsung posting (atau ajukan ke
                                supervisor jika SoD aktif). Mendukung simpan ke
                                <strong>Pusat Draf</strong> sebelum diposting.
                            </p>
                        </button>

                        <button
                            type="button"
                            role="radio"
                            :aria-checked="formOpname.mode === 'managed'"
                            class="text-left rounded-xl border p-4 outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out cursor-pointer flex flex-col justify-between gap-2"
                            :class="
                                formOpname.mode === 'managed'
                                    ? 'border-purple-600 bg-purple-50/60 ring-1 ring-purple-600'
                                    : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                            "
                            @click="formOpname.mode = 'managed'"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="text-sm font-bold text-slate-800">
                                        Opsi 2: Opname Terkelola (Bertahap)
                                    </div>
                                    <span class="text-[11px] font-medium text-slate-500">
                                        Standar audit ERP / SKU banyak
                                    </span>
                                </div>
                                <FontAwesomeIcon
                                    v-if="formOpname.mode === 'managed'"
                                    :icon="faCircleCheck"
                                    class="text-purple-600 text-base shrink-0 mt-0.5"
                                />
                                <span
                                    v-else
                                    class="h-4 w-4 rounded-full border border-slate-300 shrink-0 mt-0.5"
                                />
                            </div>
                            <p class="text-xs text-slate-600 leading-relaxed">
                                Mulai sesi berdasarkan cakupan (Seluruh Outlet / Kategori / Bahan
                                Baku / Manual), lembar hitung berpaginasi, Impor/Ekspor Excel, dan
                                pratinjau rekonsiliasi <em>Live Opname</em>.
                            </p>
                        </button>
                    </div>
                </div>

                <!-- Default Kontrol Sesi Opname -->
                <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
                    <div class="border-b border-slate-100 pb-3">
                        <h4 class="text-sm font-bold text-slate-800">
                            Pengaturan Bawaan Sesi Opname
                        </h4>
                        <p class="text-xs text-slate-500 mt-0.5">
                            Menjadi nilai default saat membuat opname baru; tetap bisa diubah per
                            sesi.
                        </p>
                    </div>

                    <label
                        for="opname_default_blind_count"
                        class="flex items-start justify-between gap-4 p-3.5 rounded-xl border border-slate-200 cursor-pointer select-none hover:bg-slate-50/80 transition-colors"
                    >
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800">
                                Default Mode Hitung Buta (Blind Count)
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Sembunyikan angka stok sistem di formulir, API pencarian, dan
                                template Excel selama penghitungan berlangsung agar petugas benar-benar
                                menghitung fisik riil.
                            </p>
                        </div>
                        <Switch
                            id="opname_default_blind_count"
                            v-model="formOpname.default_blind_count"
                            size="md"
                        />
                    </label>

                    <label
                        v-if="formOpname.mode === 'managed'"
                        for="opname_default_auto_freeze"
                        class="flex items-start justify-between gap-4 p-3.5 rounded-xl border border-slate-200 cursor-pointer select-none hover:bg-slate-50/80 transition-colors"
                    >
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800">
                                Default Bekukan Stok Otomatis (Auto-Freeze)
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Saat dinonaktifkan, sesi berjalan sebagai
                                <strong>Live Opname</strong> (toko tetap berjualan dan selisih
                                direkonsiliasi otomatis berdasarkan waktu hitung tiap barang).
                            </p>
                        </div>
                        <Switch
                            id="opname_default_auto_freeze"
                            v-model="formOpname.default_auto_freeze"
                            size="md"
                        />
                    </label>

                    <label
                        for="opname_show_hpp"
                        class="flex items-start justify-between gap-4 p-3.5 rounded-xl border border-slate-200 cursor-pointer select-none hover:bg-slate-50/80 transition-colors"
                    >
                        <div class="space-y-1">
                            <div class="text-xs font-bold text-slate-800 flex items-center gap-2">
                                <FontAwesomeIcon :icon="faEye" class="text-main" />
                                <span>Tampilkan Nilai HPP &amp; Dampak Rupiah</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Menampilkan valuasi Rp selisih surplus/defisit pada daftar, detail,
                                pratinjau rekonsiliasi, dan PDF khusus untuk Pemilik &amp; peran
                                dengan izin <em>Akses Melihat HPP &amp; Nilai Stok</em>.
                            </p>
                        </div>
                        <Switch id="opname_show_hpp" v-model="formOpname.show_hpp" size="md" />
                    </label>
                </div>

                <!-- Sticky Bottom Action Bar (Tab Opname) -->
                <div
                    class="flex items-center justify-between sticky bottom-4 z-10 bg-white/95 backdrop-blur-xs p-4 rounded-xl border border-slate-200"
                >
                    <div class="text-xs text-slate-500">
                        <span
                            v-if="hasOpnameChanges"
                            class="text-amber-600 font-medium flex items-center gap-1"
                        >
                            <FontAwesomeIcon :icon="faInfoCircle" />
                            Ada perubahan pengaturan stok opname yang belum disimpan.
                        </span>
                        <span v-else class="text-slate-400">
                            Pengaturan stok opname sudah sesuai dengan data tersimpan.
                        </span>
                    </div>

                    <button
                        type="button"
                        class="btn btn-main px-5 py-2 text-sm flex items-center gap-2 cursor-pointer"
                        :disabled="formOpname.processing || !hasOpnameChanges"
                        @click="saveOpnameSettings"
                    >
                        <FontAwesomeIcon
                            v-if="formOpname.processing"
                            :icon="faSpinner"
                            class="animate-spin"
                        />
                        <FontAwesomeIcon v-else :icon="faSave" />
                        <span>{{
                            formOpname.processing ? 'Menyimpan...' : 'Simpan Perubahan'
                        }}</span>
                    </button>
                </div>
            </div>

            <!-- Right Column: Opname Guide -->
            <div class="lg:col-span-4 flex flex-col gap-4">
                <div class="bg-white sticky top-0 rounded-xl border border-slate-200 p-4 space-y-3">
                    <h4
                        class="text-xs font-bold uppercase tracking-wider text-slate-500 border-b border-slate-100 pb-2 flex items-center gap-2"
                    >
                        <FontAwesomeIcon :icon="faClipboardCheck" class="text-main" />
                        <span>Panduan Stok Opname</span>
                    </h4>

                    <div class="space-y-2.5 text-xs text-slate-600 leading-relaxed">
                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Live Opname vs Auto-Freeze
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Gunakan <strong>Live Opname</strong> saat toko tetap buka. Sistem
                                mencatat waktu hitung tiap barang &amp; memisahkan transaksi POS
                                offline yang terlambat masuk.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                1 Sesi Aktif per Outlet
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Demi mencegah hitung ganda, setiap outlet hanya boleh memiliki
                                maksimal 1 sesi opname aktif dalam satu waktu.
                            </p>
                        </div>

                        <div
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-2.5 space-y-1"
                        >
                            <div class="font-semibold text-slate-700">
                                Aman Saat Ganti Mode
                            </div>
                            <p class="text-[11px] text-slate-500">
                                Mengganti mode tidak akan merusak sesi yang sedang berjalan maupun
                                draf opname cepat di Pusat Draf.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </MainPage>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Switch from '@/Components/Form/Switch.vue'
import StockRequestSettingsSection from '@/Components/Inventory/StockRequestSettingsSection.vue'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import {
    faBoxesStacked,
    faSliders,
    faBagShopping,
    faInfoCircle,
    faSave,
    faSpinner,
    faUserShield,
    faBolt,
    faCircleCheck,
    faStore,
    faKey,
    faShieldHalved,
    faArrowsRotate,
    faBoxOpen,
    faCoins,
    faEye,
    faRotateLeft,
    faTruckArrowRight,
    faClipboardCheck,
} from '@fortawesome/free-solid-svg-icons'
import { useToastStore } from '@/store/toast'

const props = defineProps({
    stockSettings: {
        type: Object,
        default: () => ({
            allow_negative_stock: false,
            is_configured: false,
        }),
    },
    sodSettings: {
        type: Object,
        default: () => ({
            enabled: false,
            allow_owner_bypass: true,
            allow_non_owner_rejected_edit: false,
            allow_non_owner_rejected_delete: false,
        }),
    },
    conversionSettings: {
        type: Object,
        default: () => ({
            workflow_mode: 'direct',
            allow_cross_outlet: false,
            show_hpp: true,
            allow_stock_request: false,
            allow_partial_fulfillment: false,
        }),
    },
    transferSettings: {
        type: Object,
        default: () => ({
            transfer_mode: 'direct',
            show_hpp: true,
            allow_stock_request: false,
            allow_partial_fulfillment: false,
        }),
    },
    opnameSettings: {
        type: Object,
        default: () => ({
            mode: 'quick',
            default_blind_count: false,
            default_auto_freeze: false,
            show_hpp: true,
        }),
    },
    activeOutletsCount: {
        type: Number,
        default: 1,
    },
    outlets: {
        type: Array,
        default: () => [],
    },
})

const toastStore = useToastStore()

const validTabs = ['stock', 'approval', 'conversion', 'transfer', 'opname']
const urlTab =
    typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('tab') : null
const activeTab = ref(validTabs.includes(urlTab) ? urlTab : 'stock')

const switchTab = tab => {
    activeTab.value = tab
    if (typeof window !== 'undefined') {
        const url = new URL(window.location.href)
        url.searchParams.set('tab', tab)
        window.history.replaceState({}, '', url.toString())
    }
}

// Inventory Stock Policy Form
const formStock = useForm({
    allow_negative_stock: props.stockSettings?.allow_negative_stock ?? false,
})

const hasStockChanges = computed(() => {
    return formStock.allow_negative_stock !== (props.stockSettings?.allow_negative_stock ?? false)
})

const saveStockSettings = () => {
    formStock.put(route('settings.inventory.stock.update'), {
        preserveScroll: true,
        onSuccess: () => {
            toastStore.success('Kebijakan stok berhasil disimpan!')
        },
        onError: () => {
            toastStore.error('Gagal menyimpan kebijakan stok. Coba lagi ya.')
        },
    })
}

// Inventory Approval Mode Form
const formSod = useForm({
    enabled: props.sodSettings?.enabled ?? false,
    allow_owner_bypass: props.sodSettings?.allow_owner_bypass ?? true,
    allow_non_owner_rejected_edit: props.sodSettings?.allow_non_owner_rejected_edit ?? false,
    allow_non_owner_rejected_delete: props.sodSettings?.allow_non_owner_rejected_delete ?? false,
})

const hasSodChanges = computed(() => {
    return (
        formSod.enabled !== (props.sodSettings?.enabled ?? false) ||
        formSod.allow_owner_bypass !== (props.sodSettings?.allow_owner_bypass ?? true) ||
        formSod.allow_non_owner_rejected_edit !==
            (props.sodSettings?.allow_non_owner_rejected_edit ?? false) ||
        formSod.allow_non_owner_rejected_delete !==
            (props.sodSettings?.allow_non_owner_rejected_delete ?? false)
    )
})

const saveSodSettings = () => {
    formSod.put(route('settings.inventory.sod.update'), {
        preserveScroll: true,
        onSuccess: () => {
            toastStore.success('Pengaturan inventori berhasil disimpan!')
        },
        onError: () => {
            toastStore.error('Gagal menyimpan pengaturan inventori. Coba lagi ya.')
        },
    })
}

// Stock Conversion Settings Form
const formConversion = useForm({
    workflow_mode: props.conversionSettings?.workflow_mode ?? 'direct',
    allow_cross_outlet: props.conversionSettings?.allow_cross_outlet ?? false,
    show_hpp: props.conversionSettings?.show_hpp ?? true,
    allow_stock_request: props.conversionSettings?.allow_stock_request ?? false,
    allow_partial_fulfillment: props.conversionSettings?.allow_partial_fulfillment ?? false,
})

const hasConversionChanges = computed(() => {
    return (
        formConversion.workflow_mode !== (props.conversionSettings?.workflow_mode ?? 'direct') ||
        formConversion.allow_cross_outlet !==
            (props.conversionSettings?.allow_cross_outlet ?? false) ||
        formConversion.show_hpp !== (props.conversionSettings?.show_hpp ?? true) ||
        formConversion.allow_stock_request !==
            (props.conversionSettings?.allow_stock_request ?? false) ||
        formConversion.allow_partial_fulfillment !==
            (props.conversionSettings?.allow_partial_fulfillment ?? false)
    )
})

const saveConversionSettings = () => {
    if (!formConversion.allow_cross_outlet) {
        formConversion.allow_stock_request = false
        formConversion.allow_partial_fulfillment = false
    }
    formConversion.put(route('settings.inventory.conversion.update'), {
        preserveScroll: true,
        onSuccess: () => {
            toastStore.success('Pengaturan konversi stok berhasil disimpan!')
        },
        onError: () => {
            toastStore.error('Gagal menyimpan pengaturan konversi stok. Coba lagi ya.')
        },
    })
}

// Stock Transfer Settings Form
const formTransfer = useForm({
    transfer_mode: props.transferSettings?.transfer_mode ?? 'direct',
    show_hpp: props.transferSettings?.show_hpp ?? true,
    allow_stock_request: props.transferSettings?.allow_stock_request ?? false,
    allow_partial_fulfillment: props.transferSettings?.allow_partial_fulfillment ?? false,
})

const hasTransferChanges = computed(() => {
    return (
        formTransfer.transfer_mode !== (props.transferSettings?.transfer_mode ?? 'direct') ||
        formTransfer.show_hpp !== (props.transferSettings?.show_hpp ?? true) ||
        formTransfer.allow_stock_request !==
            (props.transferSettings?.allow_stock_request ?? false) ||
        formTransfer.allow_partial_fulfillment !==
            (props.transferSettings?.allow_partial_fulfillment ?? false)
    )
})

const saveTransferSettings = () => {
    formTransfer.put(route('settings.inventory.transfer.update'), {
        preserveScroll: true,
        onSuccess: () => {
            toastStore.success('Pengaturan mutasi stok berhasil disimpan!')
        },
        onError: () => {
            toastStore.error('Gagal menyimpan pengaturan mutasi stok. Coba lagi ya.')
        },
    })
}

// Stock Opname Settings Form
const formOpname = useForm({
    mode: props.opnameSettings?.mode ?? 'quick',
    default_blind_count: props.opnameSettings?.default_blind_count ?? false,
    default_auto_freeze: props.opnameSettings?.default_auto_freeze ?? false,
    show_hpp: props.opnameSettings?.show_hpp ?? true,
})

const hasOpnameChanges = computed(() => {
    return (
        formOpname.mode !== (props.opnameSettings?.mode ?? 'quick') ||
        formOpname.default_blind_count !== (props.opnameSettings?.default_blind_count ?? false) ||
        formOpname.default_auto_freeze !== (props.opnameSettings?.default_auto_freeze ?? false) ||
        formOpname.show_hpp !== (props.opnameSettings?.show_hpp ?? true)
    )
})

const saveOpnameSettings = () => {
    formOpname.put(route('settings.inventory.opname.update'), {
        preserveScroll: true,
        onSuccess: () => {
            toastStore.success('Pengaturan stok opname berhasil disimpan!')
        },
        onError: () => {
            toastStore.error('Gagal menyimpan pengaturan stok opname. Coba lagi ya.')
        },
    })
}
</script>
