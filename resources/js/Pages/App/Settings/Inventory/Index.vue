<template>
    <MainPage>
        <template #header>
            <MainPageHeader
                title="Pengaturan Inventori"
                description="Atur mode persetujuan stok dan alur konversi stok di tokomu."
            />
            <div class="flex items-center gap-1 border-b border-slate-200 mb-4 overflow-x-auto">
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
            </div>
        </template>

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
                                <span>Transfer Stok Antar-Cabang</span>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                {{
                                    formSod.enabled
                                        ? 'Permintaan transfer perlu disetujui lebih dulu sebelum dikirim, dan penerima harus berbeda dari pengirim.'
                                        : 'Transfer langsung berstatus disetujui saat dibuat sehingga bisa langsung dikirim dan diterima cabang.'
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
                            class="rounded-lg border border-slate-100 bg-slate-50/60 p-3 space-y-1 md:col-span-2"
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
    </MainPage>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import MainPage from '@/Components/UI/MainPage.vue'
import MainPageHeader from '@/Components/UI/MainPage/MainPageHeader.vue'
import Switch from '@/Components/Form/Switch.vue'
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
    faEye,
} from '@fortawesome/free-solid-svg-icons'
import { useToastStore } from '@/store/toast'

const props = defineProps({
    sodSettings: {
        type: Object,
        default: () => ({
            enabled: false,
            allow_owner_bypass: true,
        }),
    },
    conversionSettings: {
        type: Object,
        default: () => ({
            workflow_mode: 'direct',
            allow_cross_outlet: false,
            show_hpp: true,
        }),
    },
    activeOutletsCount: {
        type: Number,
        default: 1,
    },
})

const toastStore = useToastStore()

const urlTab =
    typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('tab') : null
const activeTab = ref(urlTab === 'conversion' ? 'conversion' : 'approval')

const switchTab = tab => {
    activeTab.value = tab
    if (typeof window !== 'undefined') {
        const url = new URL(window.location.href)
        url.searchParams.set('tab', tab)
        window.history.replaceState({}, '', url.toString())
    }
}

// Inventory Approval Mode Form
const formSod = useForm({
    enabled: props.sodSettings?.enabled ?? false,
    allow_owner_bypass: props.sodSettings?.allow_owner_bypass ?? true,
})

const hasSodChanges = computed(() => {
    return (
        formSod.enabled !== (props.sodSettings?.enabled ?? false) ||
        formSod.allow_owner_bypass !== (props.sodSettings?.allow_owner_bypass ?? true)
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
})

const hasConversionChanges = computed(() => {
    return (
        formConversion.workflow_mode !== (props.conversionSettings?.workflow_mode ?? 'direct') ||
        formConversion.allow_cross_outlet !==
            (props.conversionSettings?.allow_cross_outlet ?? false) ||
        formConversion.show_hpp !== (props.conversionSettings?.show_hpp ?? true)
    )
})

const saveConversionSettings = () => {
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
</script>
