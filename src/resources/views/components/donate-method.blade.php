@props(['title', 'label', 'value', 'qrLabel', 'qr' => null, 'copyable' => false])

<div class="card px-6 py-6">
    <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100 mb-4">{{ $title }}</h3>
    <div class="flex flex-col sm:flex-row items-start gap-6">
        <div class="shrink-0 bg-white p-2 rounded-lg border border-gray-200 dark:border-gray-600">
            <canvas data-qr="{{ $qr ?? $value }}" width="200" height="200"
                    role="img" aria-label="{{ $qrLabel }}"></canvas>
        </div>
        <div class="min-w-0 flex-1">
            <p class="text-xs text-gray-500 dark:text-gray-400 mb-2 uppercase tracking-wide">{{ $label }}</p>
            <div @class(['flex items-start gap-2' => $copyable])>
                @if ($copyable)
                    <code class="text-xs font-mono break-all text-gray-800 dark:text-gray-200 bg-gray-50 dark:bg-gray-700 rounded px-3 py-2 block flex-1">
                        {{ $value }}
                    </code>
                @else
                    <p class="text-sm font-mono text-gray-800 dark:text-gray-200 mb-4">{{ $value }}</p>
                @endif
                {{ $slot }}
            </div>
        </div>
    </div>
</div>
