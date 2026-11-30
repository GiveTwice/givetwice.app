@extends('layouts.app')
@section('title', __('Make or link my wishlist'))
@section('content')
@php
    $selectedListId = old('wishlist_id', old('name') === null ? $lists->first()?->id : null);
@endphp
<x-page-card icon="🎁" :title="__('And what would you like?')" :subtitle="__('Link your list so whoever drew you knows what to buy.')">
    @if($errors->any())<p class="alert-error mb-4">{{ $errors->first() }}</p>@endif
    <form method="POST" action="{{ route('exchanges.wishlist.store', [app()->getLocale(), $participant->token]) }}" class="grid gap-4" x-data="{ wishlistId: @js((string) $selectedListId) }">
        @csrf
        @if($lists->count() > 1)
            <label class="form-label">{{ __('Choose a wishlist') }}
                <select name="wishlist_id" class="form-select" x-model="wishlistId">
                    @foreach($lists as $list)<option value="{{ $list->id }}">{{ $list->name }}</option>@endforeach
                    <option value="">{{ __('Create a new list') }}</option>
                </select>
            </label>
        @elseif($lists->count() === 1)
            <input type="hidden" name="wishlist_id" x-bind:value="wishlistId">
        @endif
        <label class="form-label" x-show="wishlistId === ''" @if($selectedListId) x-cloak @endif>{{ __('New list name') }}<input name="name" class="form-input" value="{{ old('name') }}" x-bind:disabled="wishlistId !== ''"></label>
        @if($lists->count() === 1)
            <button class="btn-primary justify-center" x-show="wishlistId !== ''">{{ __('Link my :name', ['name' => $lists->first()->name]) }}</button>
            <button class="btn-primary justify-center" x-show="wishlistId === ''" x-cloak>{{ __('Link my wishlist') }}</button>
            <button type="button" class="btn-cancel" x-show="wishlistId !== ''" x-on:click="wishlistId = ''">{{ __('Make a new list instead') }}</button>
        @else
            <button class="btn-primary justify-center">{{ __('Link my wishlist') }}</button>
        @endif
    </form>
</x-page-card>
@endsection
