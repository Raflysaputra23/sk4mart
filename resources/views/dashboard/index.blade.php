@php
    $user = auth()->user();
    $isAdmin = $user?->isAdmin() ?? false;
    $storeSetting = \App\Models\StoreSetting::current();
    $activeShift = $user
        ? \App\Models\CashShift::query()->where('user_id', $user->id)->where('status', 'open')->first()
        : null;
@endphp

<x-layouts.app title="Dashboard">
    <div class="space-y-6">
        <section class="bg-white border border-slate-200 rounded-2xl p-6">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-slate-900">
                        Selamat datang, {{ $user->name }}
                    </h1>
                    <p class="mt-1 text-sm text-slate-600">
                        Anda masuk sebagai <span class="font-semibold text-slate-900">{{ $isAdmin ? 'Admin' : 'Kasir' }}</span> di {{ $storeSetting->store_name }}.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <a
                        href="{{ route('pos.index') }}"
                        class="inline-flex items-center justify-center min-h-[44px] px-4 py-2.5 rounded-lg bg-[#0072CE] hover:bg-[#005BA6] text-white text-sm font-semibold transition-colors"
                    >
                        Buka Layar POS
                    </a>
                    <a
                        href="{{ route('shifts.index') }}"
                        class="inline-flex items-center justify-center min-h-[44px] px-4 py-2.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-900 text-sm font-semibold transition-colors"
                    >
                        {{ $activeShift ? 'Lihat Shift Aktif' : 'Buka Shift Kasir' }}
                    </a>
                </div>
            </div>
        </section>

        <section class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="bg-white border border-slate-200 rounded-2xl p-5">
                <h2 class="text-base font-semibold text-slate-900">Status Shift Saat Ini</h2>
                @if ($activeShift)
                    <p class="mt-2 text-sm text-slate-600">
                        Shift kasir terbuka sejak {{ $activeShift->opened_at?->format('d/m/Y H:i') }} dengan modal awal Rp {{ number_format((float) $activeShift->opening_cash, 0, ',', '.') }}.
                    </p>
                @else
                    <p class="mt-2 text-sm text-slate-600">
                        Belum ada shift kasir yang terbuka untuk akun Anda. Buka shift sebelum memulai transaksi POS.
                    </p>
                @endif
                <div class="mt-4">
                    <a
                        href="{{ route('shifts.index') }}"
                        class="inline-flex items-center min-h-[44px] px-3.5 py-2 rounded-lg bg-[#EFF6FF] text-[#005BA6] hover:bg-blue-100 text-sm font-semibold transition-colors"
                    >
                        Kelola Shift Kasir
                    </a>
                </div>
            </div>

            <div class="bg-white border border-slate-200 rounded-2xl p-5">
                <h2 class="text-base font-semibold text-slate-900">Akses Cepat Menu</h2>
                <p class="mt-2 text-sm text-slate-600">
                    Pilih menu operasional yang tersedia sesuai peran akun Anda.
                </p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <a
                        href="{{ route('products.index') }}"
                        class="inline-flex items-center min-h-[44px] px-3.5 py-2 rounded-lg border border-slate-200 text-slate-800 hover:bg-slate-50 text-sm font-medium"
                    >
                        Daftar Produk
                    </a>
                    <a
                        href="{{ route('transactions.index') }}"
                        class="inline-flex items-center min-h-[44px] px-3.5 py-2 rounded-lg border border-slate-200 text-slate-800 hover:bg-slate-50 text-sm font-medium"
                    >
                        Riwayat Transaksi
                    </a>
                    @if ($isAdmin)
                        <a
                            href="{{ route('stock.index') }}"
                            class="inline-flex items-center min-h-[44px] px-3.5 py-2 rounded-lg border border-slate-200 text-slate-800 hover:bg-slate-50 text-sm font-medium"
                        >
                            Manajemen Stok
                        </a>
                        <a
                            href="{{ route('reports.index') }}"
                            class="inline-flex items-center min-h-[44px] px-3.5 py-2 rounded-lg border border-slate-200 text-slate-800 hover:bg-slate-50 text-sm font-medium"
                        >
                            Laporan
                        </a>
                    @endif
                </div>
            </div>
        </section>
    </div>
</x-layouts.app>
