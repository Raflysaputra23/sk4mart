@php
    $formatRupiah = static function (float|int|string|null $value): string {
        $amount = (float) ($value ?? 0);
        $decimals = abs($amount - round($amount)) > 0.001 ? 2 : 0;

        return 'Rp '.number_format($amount, $decimals, ',', '.');
    };

    $paperClass = $paperSize === '80mm' ? 'receipt-paper-80mm' : 'receipt-paper-58mm';
    $logoUrl = $storeSetting->logoUrl();
    $paidAt = $sale->payment?->paid_at ?? $sale->transaction_date;
    $methodLabel = $sale->payment?->method === 'qris' ? 'QRIS' : 'Tunai';
@endphp

<x-layouts.print
    :title="'Struk ' . $sale->invoice_number"
    :paper-size="$paperSize"
    :store-setting="$storeSetting"
    :back-url="route('transactions.show', $sale)"
>
    <article
        class="receipt-paper {{ $paperClass }} rounded-xl border border-slate-200 shadow-sm p-4"
        data-paper-size="{{ $paperSize }}"
        aria-label="Struk transaksi {{ $sale->invoice_number }}"
    >
        @if ($storeSetting->show_logo_on_receipt)
            <div class="mb-2 text-center">
                @if ($logoUrl)
                    <img
                        src="{{ $logoUrl }}"
                        alt="Logo {{ $storeSetting->store_name }}"
                        width="56"
                        height="56"
                        class="mx-auto max-h-14 w-auto object-contain grayscale contrast-125"
                    >
                @else
                    <svg
                        viewBox="0 0 40 40"
                        width="36"
                        height="36"
                        fill="none"
                        xmlns="http://www.w3.org/2000/svg"
                        class="mx-auto w-9 h-9"
                        aria-hidden="true"
                    >
                        <rect width="40" height="40" rx="8" fill="#0F172A" />
                        <path d="M9.5 10.5H30.5L32.5 16.5H7.5L9.5 10.5Z" fill="#FFFFFF" />
                        <circle cx="11.25" cy="16.75" r="2.75" fill="#FFFFFF" />
                        <circle cx="17.08" cy="16.75" r="2.75" fill="#FFFFFF" />
                        <circle cx="22.92" cy="16.75" r="2.75" fill="#FFFFFF" />
                        <circle cx="28.75" cy="16.75" r="2.75" fill="#FFFFFF" />
                        <rect x="10" y="20" width="20" height="12" rx="2.5" fill="#FFFFFF" />
                        <path d="M16 22.5V29.5M16 26L21 22.5M18 25.5L22 29.5" stroke="#0F172A" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                @endif
            </div>
        @endif

        <div class="text-center space-y-0.5">
            <h1 class="text-sm font-bold tracking-tight text-black break-words">
                {{ $storeSetting->receipt_title }}
            </h1>
            @if ($storeSetting->address)
                <p class="text-[11px] text-black whitespace-pre-line break-words">{{ $storeSetting->address }}</p>
            @endif
            @if ($storeSetting->phone)
                <p class="text-[11px] text-black">Telp: {{ $storeSetting->phone }}</p>
            @endif
        </div>

        <div class="my-2 border-t border-dashed border-slate-500"></div>

        <dl class="space-y-0.5 text-[11px]">
            <div class="flex items-start justify-between gap-2">
                <dt>No</dt>
                <dd class="font-semibold text-right break-all">{{ $sale->invoice_number }}</dd>
            </div>
            <div class="flex items-start justify-between gap-2">
                <dt>Waktu</dt>
                <dd class="text-right">{{ $paidAt?->format('d/m/Y H:i') }}</dd>
            </div>
            <div class="flex items-start justify-between gap-2">
                <dt>Kasir</dt>
                <dd class="text-right break-words">{{ $sale->user?->name ?? 'Kasir' }}</dd>
            </div>
            <div class="flex items-start justify-between gap-2">
                <dt>Metode</dt>
                <dd class="text-right font-semibold">{{ $methodLabel }}</dd>
            </div>
            @if ($sale->payment?->reference_number)
                <div class="flex items-start justify-between gap-2">
                    <dt>Ref</dt>
                    <dd class="text-right break-all">{{ $sale->payment->reference_number }}</dd>
                </div>
            @endif
        </dl>

        <div class="my-2 border-t border-dashed border-slate-500"></div>

        <div class="space-y-1.5 text-[11px]">
            @foreach ($sale->items as $item)
                <div>
                    <p class="font-semibold break-words">{{ $item->product_name }}</p>
                    <div class="flex items-center justify-between gap-2">
                        <span>{{ $item->quantity }} x {{ $formatRupiah($item->price) }}</span>
                        <span class="font-semibold shrink-0">{{ $formatRupiah($item->subtotal) }}</span>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="my-2 border-t border-dashed border-slate-500"></div>

        <dl class="space-y-0.5 text-[11px]">
            <div class="flex items-center justify-between gap-2 text-xs font-bold">
                <dt>TOTAL</dt>
                <dd>{{ $formatRupiah($sale->total_amount) }}</dd>
            </div>
            <div class="flex items-center justify-between gap-2">
                <dt>Dibayar</dt>
                <dd>{{ $formatRupiah($sale->payment?->amount_paid) }}</dd>
            </div>
            <div class="flex items-center justify-between gap-2">
                <dt>Kembalian</dt>
                <dd>{{ $formatRupiah($sale->payment?->change_amount) }}</dd>
            </div>
        </dl>

        @if ($storeSetting->receipt_footer !== '')
            <div class="my-2 border-t border-dashed border-slate-500"></div>
            <p class="text-center text-[11px] whitespace-pre-line break-words">{{ $storeSetting->receipt_footer }}</p>
        @endif
    </article>

    @if ($autoPrint)
        <script>
            window.addEventListener('load', function () {
                if (window.self === window.top) {
                    window.print();
                }
            });
        </script>
    @endif
</x-layouts.print>
