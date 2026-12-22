<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">Portfolios</h2>
            <a href="{{ route('portfolios.create') }}"
               class="inline-flex items-center px-4 py-2 bg-gray-800 dark:bg-gray-700 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700 dark:hover:bg-gray-600 transition">
                + New Portfolio
            </a>
        </div>
    </x-slot>

    <div class="page-body">
        <div class="sm:px-6 lg:px-8 space-y-4">

            <x-flash />

            @forelse ($portfolios as $portfolio)
                <div class="card">
                    <div class="p-6 flex items-start justify-between">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">
                                <a href="{{ route('portfolios.show', $portfolio) }}" class="hover:underline">
                                    {{ $demo->n($portfolio->name) }}
                                </a>
                            </h3>
                            @if ($portfolio->description)
                                <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">{{ $portfolio->description }}</p>
                            @endif
                            <p class="text-xs text-gray-400 dark:text-gray-500 mt-2">
                                {{ $portfolio->currency }}
                                &bull; {{ $portfolio->transactions_count }} transaction(s)
                                &bull; {{ $portfolio->manual_assets_count }} manual asset(s)
                            </p>
                        </div>
                        <div class="flex items-center gap-2 shrink-0 ms-4">
                            <x-btn variant="secondary" href="{{ route('portfolios.show', $portfolio) }}">
                                View
                            </x-btn>
                            <x-btn variant="secondary" href="{{ route('portfolios.edit', $portfolio) }}">
                                Edit
                            </x-btn>
                            <x-delete-form :action="route('portfolios.destroy', $portfolio)" :confirm="$portfolio->has_funded_buys ? 'Delete portfolio and all its data? Cash withdrawals that paid for its investments stay in your ledger as spending.' : 'Delete portfolio and all its data?'" variant="button" />
                        </div>
                    </div>
                </div>
            @empty
                @if ($closedPortfolios->isEmpty())
                    <div class="card p-6 text-center text-gray-500 dark:text-gray-400">
                        No portfolios yet.
                        <a href="{{ route('portfolios.create') }}" class="text-indigo-600 dark:text-indigo-400 hover:underline ms-1">Create one.</a>
                    </div>
                @endif
            @endforelse

            @if ($closedPortfolios->isNotEmpty())
                <div x-data="{ open: false }" class="pt-2">
                    <button @click="open = !open"
                            class="flex items-center gap-2 text-sm font-medium text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 transition">
                        <span x-text="open ? '▾' : '▸'"></span>
                        Closed ({{ $closedPortfolios->count() }})
                    </button>

                    <div x-show="open" x-cloak class="mt-3 space-y-4">
                        @foreach ($closedPortfolios as $portfolio)
                            <div class="card opacity-75">
                                <div class="p-6 flex items-start justify-between">
                                    <div>
                                        <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">
                                            <a href="{{ route('portfolios.show', $portfolio) }}" class="hover:underline">
                                                {{ $demo->n($portfolio->name) }}
                                            </a>
                                            <span class="ms-2 inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-200 dark:bg-gray-700 text-gray-600 dark:text-gray-300">
                                                Closed {{ $portfolio->closed_at->format('M Y') }}
                                            </span>
                                        </h3>
                                        <p class="text-xs text-gray-400 dark:text-gray-500 mt-2">
                                            {{ $portfolio->currency }}
                                            &bull; {{ $portfolio->transactions_count }} transaction(s)
                                            &bull; {{ $portfolio->manual_assets_count }} manual asset(s)
                                        </p>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0 ms-4">
                                        <x-btn variant="secondary" href="{{ route('portfolios.show', $portfolio) }}">
                                            View
                                        </x-btn>
                                        <form method="POST" action="{{ route('portfolios.reopen', $portfolio) }}">
                                            @csrf
                                            @method('PATCH')
                                            <button type="submit"
                                                    class="inline-flex items-center px-3 py-1.5 bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-md text-xs font-semibold text-indigo-600 dark:text-indigo-400 hover:bg-gray-50 dark:hover:bg-gray-600 transition">
                                                Reopen
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
