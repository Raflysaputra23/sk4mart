@props([
    'title' => 'Modul Dalam Pengembangan',
    'description' => 'Halaman ini disiapkan sebagai rute sementara dan akan diaktifkan penuh pada tahap implementasi modul terkait.',
])

<x-layouts.app :title="$title">
    <section class="bg-white border border-slate-200 rounded-2xl p-6 max-w-2xl">
        <span class="inline-flex items-center px-2.5 py-1 rounded-md bg-[#FEF3C7] text-[#92400E] text-xs font-semibold">
            Segera Hadir
        </span>
        <h1 class="mt-3 text-2xl font-bold tracking-tight text-slate-900">
            {{ $title }}
        </h1>
        <p class="mt-2 text-sm text-slate-600">
            {{ $description }}
        </p>
        <div class="mt-5">
            <a
                href="{{ route('dashboard') }}"
                class="inline-flex items-center justify-center min-h-[44px] px-4 py-2.5 rounded-lg bg-[#0072CE] hover:bg-[#005BA6] text-white text-sm font-semibold transition-colors"
            >
                Kembali ke Dashboard
            </a>
        </div>
    </section>
</x-layouts.app>
