@props([
    'showWordmark' => true,
    'size' => 'md',
    'setting' => null,
    'compact' => false,
])

@php
    $storeSetting = $setting ?? \App\Models\StoreSetting::current();
    $logoUrl = $storeSetting->logoUrl();

    $sizeClasses = match ($size) {
        'sm' => 'w-8 h-8',
        'lg' => 'w-12 h-12',
        default => 'w-9 h-9',
    };

    $pixelSize = match ($size) {
        'sm' => 32,
        'lg' => 48,
        default => 36,
    };
@endphp

<div {{ $attributes->merge(['class' => 'inline-flex items-center gap-3 min-w-0']) }}>
    @if ($logoUrl)
        <img
            src="{{ $logoUrl }}"
            alt="{{ $showWordmark ? '' : $storeSetting->store_name }}"
            width="{{ $pixelSize }}"
            height="{{ $pixelSize }}"
            class="{{ $sizeClasses }} rounded-lg object-cover border border-slate-200 shrink-0 bg-white"
        >
    @else
        <svg
            viewBox="0 0 40 40"
            width="{{ $pixelSize }}"
            height="{{ $pixelSize }}"
            fill="none"
            xmlns="http://www.w3.org/2000/svg"
            class="{{ $sizeClasses }} shrink-0"
            @if ($showWordmark && ! $compact)
                aria-hidden="true"
            @else
                role="img"
                aria-label="{{ $storeSetting->store_name }}"
            @endif
        >
            <rect width="40" height="40" rx="10" fill="#0072CE" />
            <path d="M9.5 10.5H30.5L32.5 16.5H7.5L9.5 10.5Z" fill="#FFFFFF" />
            <circle cx="11.25" cy="16.75" r="2.75" fill="#FFFFFF" />
            <circle cx="17.08" cy="16.75" r="2.75" fill="#FFFFFF" />
            <circle cx="22.92" cy="16.75" r="2.75" fill="#FFFFFF" />
            <circle cx="28.75" cy="16.75" r="2.75" fill="#FFFFFF" />
            <rect x="10" y="20" width="20" height="12" rx="2.5" fill="#FFFFFF" />
            <path d="M16 22.5V29.5M16 26L21 22.5M18 25.5L22 29.5" stroke="#0072CE" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
    @endif

    @if ($showWordmark && ! $compact)
        <div class="min-w-0">
            <span class="block font-display text-base font-bold tracking-tight text-slate-900 truncate">
                {{ $storeSetting->store_name }}
            </span>
            <span class="block text-xs font-medium text-slate-600 truncate">
                Business Center POS
            </span>
        </div>
    @endif
</div>
