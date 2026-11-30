@extends('layouts.app')

@section('title', __('Edit List'))

@section('robots', 'noindex, nofollow')

@section('content')
@php
    $shell = \App\Helpers\AppShellHelper::lists(auth()->user(), $list);
    $dashboardUrl = $shell['dashboardUrl'];
    $listUrl = route('list.show', ['locale' => app()->getLocale(), 'list' => $list]);
@endphp

<x-app-shell :sidebar-items="$shell['sidebarItems']">
    <div class="space-y-8">
        <x-app-content
            :title="__('Edit List')"
            :description="__('Tweak your list details.')"
            :breadcrumbs="[
                ['label' => __('Lists'), 'url' => $dashboardUrl],
                ['label' => $list->name, 'url' => $listUrl],
                ['label' => __('Edit')]
            ]"
        >
            <form class="max-w-2xl" action="{{ url('/' . app()->getLocale() . '/list/' . $list->slug) }}" method="POST">
                @csrf
                @method('PUT')

                <div class="mb-6">
                    <label for="name" class="form-label">
                        {{ __('Name') }} <span class="text-coral-500">*</span>
                    </label>
                    <input
                        type="text"
                        id="name"
                        name="name"
                        value="{{ old('name', $list->name) }}"
                        required
                        placeholder="{{ __('e.g., Birthday 2025, Christmas Wishlist') }}"
                        class="form-input @error('name') border-red-500 @enderror"
                    >
                    @error('name')
                        <p class="form-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="mb-6">
                    <label for="description" class="form-label">
                        {{ __('Description') }}
                    </label>
                    <textarea
                        id="description"
                        name="description"
                        rows="3"
                        placeholder="{{ __("What's this list for? (optional)") }}"
                        class="form-textarea @error('description') border-red-500 @enderror"
                    >{{ old('description', $list->description) }}</textarea>
                    @error('description')
                        <p class="form-error">{{ $message }}</p>
                    @enderror
                </div>

                <x-list-occasion-fields :occasion="old('occasion', $list->occasion) ?? ''" :date="old('occasion_date', $list->occasion_date?->format('Y-m-d'))" />
                <div class="mb-6 rounded-xl bg-cream-50 p-4" x-data="{ confirmed: @js((bool) $list->spoiler_confirmed_at) }">
                    <input type="hidden" name="spoiler_mode" value="0">
                    <input type="hidden" name="spoiler_confirmation" value="1" :disabled="!confirmed" disabled>
                    <label class="flex items-center gap-3 font-semibold">
                        <input type="checkbox" name="spoiler_mode" value="1" @checked(old('spoiler_mode', $list->spoiler_mode)) x-on:change="if ($el.checked && !confirmed) { confirmed = window.confirm(@js(__('Show reservations? This will spoil the surprise.'))); $el.checked = confirmed; }" class="rounded border-cream-300 text-coral-500">
                        {{ __('Spoiler mode') }}
                    </label>
                    <p class="mt-2 text-sm text-gray-500">{{ __('Shows you which gifts are reserved.') }}</p>
                    @error('spoiler_confirmation')<p class="form-error">{{ $message }}</p>@enderror
                    @error('spoiler_mode')<p class="form-error">{{ $message }}</p>@enderror
                </div>

                <div class="flex items-center justify-end gap-3 border-t border-gray-100 pt-6">
                    <a href="{{ $listUrl }}" class="btn-cancel">
                        {{ __('Cancel') }}
                    </a>
                    <button type="submit" class="btn-primary">
                        <x-icons.checkmark class="w-5 h-5" />
                        {{ __('Save Changes') }}
                    </button>
                </div>
            </form>
        </x-app-content>

        <x-danger-zone
            id="delete-list"
            :description="__('Deleting a list is permanent. Your gifts stay, they just won\'t be grouped anymore.')"
            :buttonText="__('Delete List')"
            :modalTitle="__('Delete List')"
            :modalMessage="__('This can\'t be undone. Your gifts won\'t be deleted, just ungrouped.')"
            :action="url('/' . app()->getLocale() . '/list/' . $list->slug)"
        />
    </div>
</x-app-shell>
@endsection
