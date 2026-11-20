<x-layouts.app title="Tambah Produk">
    <div class="max-w-4xl space-y-6">
        <section class="bg-white border border-slate-200 rounded-2xl p-5 sm:p-6">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-slate-900">
                        Tambah Produk
                    </h1>
                    <p class="mt-1 text-sm text-slate-600">
                        Lengkapi detail barang, harga jual, stok awal, dan foto opsional untuk katalog SK4MART.
                    </p>
                </div>

                <a
                    href="{{ route('products.index') }}"
                    class="inline-flex items-center justify-center min-h-[44px] px-4 py-2 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-900 text-sm font-semibold shrink-0"
                >
                    Kembali ke Daftar Produk
                </a>
            </div>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-5 sm:p-6">
            @include('products._form', [
                'categories' => $categories,
                'action' => route('products.store'),
                'method' => 'POST',
                'submitLabel' => 'Simpan Produk',
            ])
        </section>
    </div>
</x-layouts.app>
