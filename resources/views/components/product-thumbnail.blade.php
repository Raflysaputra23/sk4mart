@props([
    'product',
    'size' => 'md',
])

@php
    $sizeMap = [
        'sm' => ['class' => 'w-10 h-10', 'px' => 40, 'font' => 13],
        'md' => ['class' => 'w-12 h-12', 'px' => 48, 'font' => 15],
        'lg' => ['class' => 'w-24 h-24', 'px' => 96, 'font' => 16],
    ];
    $config = $sizeMap[$size] ?? $sizeMap['md'];
    $imageUrl = $product->imageUrl();

    $source = trim((string) ($product->category?->name ?: $product->name ?: 'PR'));
    $words = preg_split('/\s+/u', $source, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($words) >= 2) {
        $initials = mb_strtoupper(mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1));
    } else {
        $initials = mb_strtoupper(mb_substr($source, 0, 2));
    }
@endphp

@if ($imageUrl)
    <img
        src="{{ $imageUrl }}"
        alt="{{ $product->name }}"
        width="{{ $config['px'] }}"
        height="{{ $config['px'] }}"
        class="{{ $config['class'] }} rounded-xl object-cover border border-slate-200 bg-white shrink-0"
    >
@else
    <svg
        viewBox="0 0 48 48"
        width="{{ $config['px'] }}"
        height="{{ $config['px'] }}"
        fill="none"
        xmlns="http://www.w3.org/2000/svg"
        class="{{ $config['class'] }} rounded-xl shrink-0"
        aria-hidden="true"
    >
        <rect x="0.75" y="0.75" width="46.5" height="46.5" rx="11.25" fill="#EFF6FF" stroke="#BFDBFE" stroke-width="1.5" />
        <path d="M33 9.5H38.5V15L33 9.5Z" fill="#0072CE" opacity="0.22" />
        <rect x="9" y="9" width="8" height="4" rx="2" fill="#0072CE" opacity="0.2" />
        <text
            x="24"
            y="29"
            text-anchor="middle"
            fill="#005BA6"
            font-family="ui-sans-serif, system-ui, sans-serif"
            font-size="{{ $config['font'] }}"
            font-weight="700"
            letter-spacing="0.5"
        >{{ $initials }}</text>
    </svg>
@endif
