@extends('layouts.app')
@section('title', __('Link expired'))
@section('robots', 'noindex, nofollow')
@section('content')
<x-page-card icon="⌛" :title="__('Link expired')">
    <p class="text-gray-600">{{ __('It is too old, or it was already used.') }}</p>
    <a class="btn-primary mt-6 w-full justify-center" href="{{ route('reservations.index', ['locale' => app()->getLocale()]) }}">{{ __('All my reservations') }}</a>
</x-page-card>
@endsection
