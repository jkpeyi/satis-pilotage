@props(['value' => 0, 'total' => 0, 'color' => 'bg-brand-600'])

@php $percent = $total > 0 ? (int) floor($value * 100 / $total) : 0; @endphp

<div {{ $attributes->class('min-w-24') }} title="{{ $value }} / {{ $total }}">
    <div class="flex items-baseline justify-between gap-2 text-xs tabular-nums">
        <span class="text-slate-900">{{ $value }}<span class="text-slate-400">/{{ $total }}</span></span>
        <span class="text-slate-500">{{ $total > 0 ? $percent.' %' : '—' }}</span>
    </div>
    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-100">
        <div class="{{ $color }} h-full rounded-full" style="width: {{ $percent }}%"></div>
    </div>
</div>
