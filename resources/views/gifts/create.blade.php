@extends('layouts.app')

@section('title', __('Add Gift'))

@section('robots', 'noindex, nofollow')

@section('content')
@php
    $shell = \App\Helpers\AppShellHelper::lists(auth()->user(), $returnList);
    $dashboardUrl = $shell['dashboardUrl'];
    $cancelUrl = $returnList ? route('list.show', ['locale' => app()->getLocale(), 'list' => $returnList]) : $dashboardUrl;
    $breadcrumbs = collect([['label' => __('Lists'), 'url' => $dashboardUrl]])
        ->when($returnList, fn ($crumbs) => $crumbs->push(['label' => $returnList->name, 'url' => $cancelUrl]))
        ->push(['label' => __('Add Gift')])
        ->all();
@endphp

<x-app-shell :sidebar-items="$shell['sidebarItems']">
<x-app-content
    :title="__('Add Gift')"
    :breadcrumbs="$breadcrumbs"
>
    <form id="add-gift" class="max-w-2xl" method="POST" action="{{ url('/' . app()->getLocale() . '/gifts') }}">
        @csrf

        @error('list_id')
            <div class="mb-6 rounded-xl bg-red-50 border border-red-200 px-4 py-3">
                <p class="form-error mt-0">{{ $message }}</p>
            </div>
        @enderror

        <div class="mb-6">
            <label for="input" class="form-label">
                {{ __('Gift') }} <span class="text-coral-500">*</span>
            </label>
            <input
                type="text"
                id="input"
                name="input"
                value="{{ old('input') }}"
                required
                autofocus
                placeholder="{{ __('Paste a link or describe it') }}"
                class="form-input @error('input') border-red-500 @enderror"
            >
            @error('input')
                <p class="form-error">{{ $message }}</p>
            @enderror
            <p class="form-help mt-2">{{ __('Paste a link and we\'ll grab the photo and price.') }}</p>
        </div>

        @if($isSingleListMode)
            <input type="hidden" name="list_id" value="{{ $selectedListId }}">
        @else
            <div class="mb-6">
                <label for="list_id" class="form-label">
                    {{ __('Add to list') }}
                </label>
                <select id="list_id" name="list_id" class="form-select">
                    @foreach($lists as $list)
                        <option value="{{ $list->id }}" {{ $list->id === $selectedListId ? 'selected' : '' }}>
                            {{ $list->name }}
                        </option>
                    @endforeach
                </select>
            </div>
        @endif

        <div class="flex flex-col-reverse gap-3 border-t border-gray-100 pt-6 sm:flex-row sm:items-center sm:justify-end">
            <a href="{{ $cancelUrl }}" class="btn-cancel text-center">
                {{ __('Cancel') }}
            </a>
            <button type="submit" class="btn-primary justify-center">
                <x-icons.plus class="w-5 h-5" />
                {{ __('Add Gift') }}
            </button>
        </div>
    </form>
</x-app-content>
</x-app-shell>
@endsection
