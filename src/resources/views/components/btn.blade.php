@props(['variant' => 'secondary', 'size' => 'sm'])

{{-- Action button. variant picks the colour, size the scale: sm (default) is compact, for table rows and page headers;
     md is a larger call-to-action for standalone page links (donate page). Renders an <a> when given an href, otherwise
     a <button>. The class strings are written out in full (not assembled) so Tailwind's scanner sees every class. --}}
@php
    $variants = [
        'secondary' => 'bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-600',
        'danger'    => 'bg-red-600 border border-transparent text-white hover:bg-red-500',
        'primary'   => 'bg-indigo-600 border border-transparent text-white hover:bg-indigo-500',
        'inverse'   => 'bg-gray-900 dark:bg-gray-700 border border-transparent text-white hover:bg-gray-800 dark:hover:bg-gray-600',
    ];
    $sizes = [
        'sm' => 'px-3 py-1.5 text-xs font-semibold',
        'md' => 'gap-2 px-4 py-2 text-sm font-medium',
    ];
    $classes = 'inline-flex items-center rounded-md transition '
        .($variants[$variant] ?? $variants['secondary']).' '
        .($sizes[$size] ?? $sizes['sm']);
@endphp

@if ($attributes->has('href'))
    <a {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</a>
@else
    <button {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</button>
@endif
