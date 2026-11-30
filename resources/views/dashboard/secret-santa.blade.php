@extends('layouts.app')

@section('title', __('Secret Santa'))

@section('robots', 'noindex, nofollow')

@section('content')
@php
    $shell = \App\Helpers\AppShellHelper::secretSanta(auth()->user());
    $currentLocale = $shell['currentLocale'];
    $exchangeSlug = $shell['exchangeSlug'];
    $notDrawnCount = $exchanges->reject->isDrawn()->count();
    $statusLine = $exchanges->isEmpty() ? null : collect([
        trans_choice(':count group|:count groups', $exchanges->count(), ['count' => $exchanges->count()]),
        $notDrawnCount > 0 ? __(':count not drawn yet', ['count' => $notDrawnCount]) : null,
    ])->filter()->implode(' · ');
@endphp

<x-app-shell
    :title="__('Secret Santa')"
    :sidebar-items="$shell['sidebarItems']"
    :stats="$shell['sidebarStats']"
>
    <x-app-content :title="__('Secret Santa')" :description="$statusLine">
        @if($exchanges->isNotEmpty())
            <x-slot:actions>
                <a href="{{ route('exchanges.landing', ['locale' => $currentLocale, 'exchangeType' => $exchangeSlug]) }}" class="btn-primary whitespace-nowrap">
                    <x-icons.plus class="w-4 h-4" />
                    {{ __('New group') }}
                </a>
            </x-slot:actions>
        @endif

        @if($exchanges->isEmpty())
            <div class="py-16 text-center">
                <div class="mx-auto max-w-md">
                    <div class="mx-auto mb-6 flex h-20 w-20 items-center justify-center rounded-full bg-cream-100">
                        <span class="text-4xl">&#127922;</span>
                    </div>
                    <p class="mb-6 text-gray-500">{{ __('Draw names. Buy gifts. Keep everyone guessing who got whom.') }}</p>
                    <a href="{{ route('exchanges.landing', ['locale' => $currentLocale, 'exchangeType' => $exchangeSlug]) }}" class="btn-primary">
                        {{ __('Start a group') }}
                    </a>
                </div>
            </div>
        @else
            <div class="space-y-3">
                @foreach($exchanges as $exchange)
                    <a href="{{ route('exchanges.status', ['locale' => $currentLocale, 'exchange' => $exchange->slug]) }}" class="block rounded-xl border border-cream-200 bg-white p-4 transition-all hover:border-coral-200 hover:shadow-sm">
                        <div class="flex items-center justify-between gap-3">
                            <p class="min-w-0 font-semibold text-gray-900 break-words">{{ $exchange->name }}</p>
                            @if($exchange->isDrawn())
                                <span class="badge badge-success shrink-0">{{ __('Names drawn') }}</span>
                            @else
                                <span class="badge badge-warning shrink-0">{{ __('Not drawn yet') }}</span>
                            @endif
                        </div>
                        <p class="mt-1 text-sm text-gray-500">
                            {{ collect([
                                $exchange->event_date?->format('M j, Y'),
                                trans_choice(':count person|:count people', $exchange->participants_count, ['count' => $exchange->participants_count]),
                                $exchange->formatBudget(),
                            ])->filter()->implode(' · ') }}
                        </p>
                    </a>
                @endforeach
            </div>
        @endif
    </x-app-content>
</x-app-shell>
@endsection
