@props([
    // list of ['label' => string, 'color' => '#rrggbb', 'points' => list of [Y-m-d, number]]
    'series' => [],
    'height' => 180,
    'sparkline' => false,
    'max' => null,
    'unit' => '',
])

{{-- Progress drawn by the application (no chart library): a value holds until its next change. --}}
@php
    $width = $sparkline ? 120 : 640;
    $padLeft = $sparkline ? 1 : 36;
    $padRight = $sparkline ? 1 : 8;
    $padTop = $sparkline ? 2 : 10;
    $padBottom = $sparkline ? 2 : 22;

    $days = collect($series)->flatMap(fn ($s) => array_column($s['points'], 0))->unique()->sort()->values();
    $first = $days->isNotEmpty() ? \Illuminate\Support\Carbon::parse($days->first()) : now();
    $last = $days->isNotEmpty() ? \Illuminate\Support\Carbon::parse($days->last()) : now();
    $span = max(1, $first->diffInDays($last));
    $top = $max ?? max(1, (float) collect($series)->flatMap(fn ($s) => array_column($s['points'], 1))->max());

    $x = fn (string $day) => $padLeft + ($first->diffInDays(\Illuminate\Support\Carbon::parse($day)) / $span) * ($width - $padLeft - $padRight);
    $y = fn (float $value) => $padTop + (1 - min($value, $top) / $top) * ($height - $padTop - $padBottom);

    $paths = [];
    foreach ($series as $s) {
        $coords = [];
        $previous = null;
        foreach ($s['points'] as [$day, $value]) {
            $px = round($x($day), 1);
            $py = round($y((float) $value), 1);
            if ($previous !== null) {
                $coords[] = $px.','.$previous; // step: the previous value holds until this day
            }
            $coords[] = $px.','.$py;
            $previous = $py;
        }
        if (count($coords) === 1) {
            $coords[] = ($width - $padRight).','.$previous;
        }
        $paths[] = ['color' => $s['color'], 'label' => $s['label'], 'points' => implode(' ', $coords)];
    }
@endphp

<div {{ $attributes }}>
    <svg viewBox="0 0 {{ $width }} {{ $height }}" @class(['w-full' => ! $sparkline, 'h-6 w-28' => $sparkline]) preserveAspectRatio="{{ $sparkline ? 'none' : 'xMidYMid meet' }}" role="img"
        aria-label="{{ collect($paths)->pluck('label')->implode(', ') }}">
        @unless ($sparkline)
            @foreach ([0, 0.5, 1] as $fraction)
                @php $gy = round($y($top * $fraction), 1); @endphp
                <line x1="{{ $padLeft }}" x2="{{ $width - $padRight }}" y1="{{ $gy }}" y2="{{ $gy }}" stroke="#e2e8f0" stroke-width="1" />
                <text x="{{ $padLeft - 6 }}" y="{{ $gy + 4 }}" text-anchor="end" font-size="11" fill="#64748b">{{ round($top * $fraction) }}{{ $unit }}</text>
            @endforeach
            <text x="{{ $padLeft }}" y="{{ $height - 4 }}" font-size="11" fill="#64748b">{{ $first->format('d/m/Y') }}</text>
            <text x="{{ $width - $padRight }}" y="{{ $height - 4 }}" text-anchor="end" font-size="11" fill="#64748b">{{ $last->format('d/m/Y') }}</text>
        @endunless
        @foreach ($paths as $path)
            <polyline points="{{ $path['points'] }}" fill="none" stroke="{{ $path['color'] }}" stroke-width="{{ $sparkline ? 1.5 : 2 }}" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
        @endforeach
    </svg>
    @unless ($sparkline)
        <ul class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600">
            @foreach ($paths as $path)
                <li class="flex items-center gap-1.5"><span class="inline-block h-0.5 w-4" style="background-color: {{ $path['color'] }}"></span>{{ $path['label'] }}</li>
            @endforeach
        </ul>
    @endunless
</div>
