@extends('layouts.app')

@section('title', __('Create List'))

@section('robots', 'noindex, nofollow')

@section('content')
@php
    $shell = \App\Helpers\AppShellHelper::lists(auth()->user());
    $dashboardUrl = $shell['dashboardUrl'];
@endphp

<x-app-shell :sidebar-items="$shell['sidebarItems']">
    <x-app-content
        :title="__('Create List')"
        :breadcrumbs="[
            ['label' => __('Lists'), 'url' => $dashboardUrl],
            ['label' => __('Create List')]
        ]"
    >
        <form class="max-w-2xl" action="{{ url('/' . app()->getLocale() . '/lists') }}" method="POST">
            @csrf

            <div class="mb-6">
                <label for="name" class="form-label">
                    {{ __('Name') }} <span class="text-coral-500">*</span>
                </label>
                <input
                    type="text"
                    id="name"
                    name="name"
                    value="{{ old('name') }}"
                    required
                    placeholder="{{ __('e.g. Birthday, Christmas') }}"
                    class="form-input @error('name') border-red-500 @enderror"
                >
                @error('name')
                    <p class="form-error">{{ $message }}</p>
                @enderror
            </div>

            <x-list-occasion-fields :occasion="old('occasion') ?? ''" :date="old('occasion_date')" />

            <div class="flex items-center justify-end gap-3 border-t border-gray-100 pt-6">
                <a href="{{ $dashboardUrl }}" class="btn-cancel">
                    {{ __('Cancel') }}
                </a>
                <button type="submit" class="btn-primary">
                    <x-icons.plus class="w-5 h-5" />
                    {{ __('Create List') }}
                </button>
            </div>
        </form>
    </x-app-content>
</x-app-shell>
@endsection
