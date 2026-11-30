@extends('layouts.app')
@php($title = $alert->after['deleted'] ? __('Gift removed') : (array_keys($alert->changedFields()) === ['price'] ? __('The price changed') : __('This gift changed')))
@php($options = $choice === 'review' ? ($alert->after['deleted'] ? ['keep', 'alternative', 'dismiss'] : ['new', 'old', 'release']) : [$choice])
@php($labels = ['old' => __('I bought the old one'), 'release' => __('Undo reservation'), 'dismiss' => __('Undo reservation')])
@section('title', $title)
@section('robots', 'noindex, nofollow')
@section('content')
<x-page-card icon="🎁" :title="$title" :subtitle="$alert->before['title']">
    <div class="flex flex-col gap-4">
        <div class="rounded-xl bg-cream-50 p-3">@include('claims.change-values')</div>
        <form method="POST" action="{{ $alert->choiceUrl($options[0]) }}">@csrf<button class="btn-primary w-full min-h-11 justify-center">{{ $labels[$options[0]] ?? __('reservations.'.$options[0]) }}</button></form>
        <p class="text-sm text-gray-500">{{ __('reservations.private', ['owner' => $alert->before['owner']]) }}</p>
        @if(count($options) > 1)
            <div class="flex flex-wrap items-center justify-between gap-x-4 border-t border-cream-200">
                @foreach(array_slice($options, 1) as $option)
                    <form method="POST" action="{{ $alert->choiceUrl($option) }}">@csrf<button class="btn-cancel whitespace-nowrap px-0 font-medium text-gray-600">{{ $labels[$option] ?? __('reservations.'.$option) }}</button></form>
                @endforeach
            </div>
        @endif
    </div>
</x-page-card>
@endsection
