@extends('layouts.app')
@section('title', __('All my reservations'))
@section('robots', 'noindex, nofollow')
@section('content')
@php($labels = ['keep' => __('reservations.keep'), 'alternative' => __('reservations.alternative'), 'dismiss' => __('Undo reservation')])
<x-page-card icon="🎁" :title="$claim->isRemoved() ? __('Gift removed') : $labels[$choice]" :subtitle="collect([$claim->reservation['title'], $claim->reservation['list_name'] ?? null])->filter()->implode(' · ')">
    <p class="text-gray-600">{{ __('reservations.private', ['owner' => $claim->reservation['owner']]) }}</p>
    <form method="POST" action="{{ request()->fullUrl() }}" class="mt-6">@csrf<button class="btn-primary w-full justify-center">{{ $labels[$choice] }}</button></form>
    <div class="mt-6 flex flex-wrap items-center justify-between gap-x-4 border-t border-cream-200">
        @foreach(collect($labels)->except($choice) as $other => $label)
            <form method="POST" action="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('reservations.choose', now()->addDays(30), ['locale' => app()->getLocale(), 'claim' => $claim, 'choice' => $other, 'email' => request('email')]) }}">@csrf<button class="btn-cancel whitespace-nowrap px-0 font-medium text-gray-600">{{ $label }}</button></form>
        @endforeach
    </div>
</x-page-card>
@endsection
