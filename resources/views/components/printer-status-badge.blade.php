@php
    $isAdmin = auth()->user()?->isAdmin() ?? false;
@endphp

<div
    class="relative"
    x-data="{
        open: false,
        status: 'disconnected',
        mode: 'system',
        deviceName: '',
        label: 'Mode Cetak Sistem / Belum Terhubung',
        syncFromBridge() {
            const bridge = window.KamartPrinter;
            if (!bridge) {
                return;
            }
            const state = typeof bridge.getStatus === 'function' ? bridge.getStatus() : bridge;
            if (!state) {
                return;
            }
            this.status = state.status || 'disconnected';
            this.mode = state.mode || 'system';
            this.deviceName = state.deviceName || '';
            this.label = state.label || 'Mode Cetak Sistem / Belum Terhubung';
        },
        init() {
            this.syncFromBridge();
            window.addEventListener('kamart:printer-status', (event) => {
                const detail = event.detail || {};
                this.status = detail.status || 'disconnected';
                this.mode = detail.mode || 'system';
                this.deviceName = detail.deviceName || '';
                this.label = detail.label || 'Mode Cetak Sistem / Belum Terhubung';
            });
        }
    }"
    @keydown.escape.window="open = false"
>
    <button
        type="button"
        @click="open = !open"
        :aria-expanded="open.toString()"
        aria-haspopup="true"
        aria-label="Status koneksi printer thermal"
        class="inline-flex items-center gap-2 min-h-[44px] px-3 py-2 rounded-lg border text-xs font-medium transition-colors"
        :class="{
            'bg-[#DCFCE7] border-emerald-300 text-[#166534] hover:bg-emerald-100': status === 'connected',
            'bg-[#FEF3C7] border-amber-300 text-[#92400E] hover:bg-amber-100': status === 'connecting',
            'bg-[#F1F5F9] border-slate-300 text-[#334155] hover:bg-slate-200': status !== 'connected' && status !== 'connecting'
        }"
    >
        <span
            class="w-2 h-2 rounded-full shrink-0"
            :class="{
                'bg-[#16A34A]': status === 'connected',
                'bg-[#D97706]': status === 'connecting',
                'bg-slate-500': status !== 'connected' && status !== 'connecting'
            }"
            aria-hidden="true"
        ></span>
        <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M7 8V4h10v4M7 17H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2M7 14h10v6H7v-6Z" />
        </svg>
        <span class="hidden md:inline truncate max-w-[230px]" x-text="label">Mode Cetak Sistem / Belum Terhubung</span>
    </button>

    <div
        x-show="open"
        x-cloak
        @click.outside="open = false"
        role="region"
        aria-label="Detail status printer"
        class="absolute right-0 mt-2 w-72 rounded-xl bg-white border border-slate-200 shadow-lg p-4 z-40"
    >
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-600">Status Printer Thermal</p>
        <p class="mt-1 text-sm font-semibold text-slate-900" x-text="label">Mode Cetak Sistem / Belum Terhubung</p>
        <p class="mt-1.5 text-xs text-slate-600">
            Saat printer ESC/POS USB, Serial, atau Bluetooth belum terhubung, struk tetap dapat dicetak melalui dialog cetak sistem operasi.
        </p>

        @if ($isAdmin && Route::has('settings.index'))
            <div class="mt-3 pt-3 border-t border-slate-200">
                <a
                    href="{{ route('settings.index') }}"
                    class="inline-flex items-center justify-center w-full min-h-[44px] px-3 py-2 rounded-lg bg-[#EFF6FF] text-[#005BA6] hover:bg-blue-100 text-xs font-semibold transition-colors"
                >
                    Atur Printer di Pengaturan Toko
                </a>
            </div>
        @endif
    </div>
</div>
