@extends('layouts.app')

@section('title', __('Manage together'))

@section('robots', 'noindex, nofollow')

@section('content')
@php
    $shell = \App\Helpers\AppShellHelper::lists(auth()->user(), $list);
    $dashboardUrl = $shell['dashboardUrl'];
    $listUrl = route('list.show', ['locale' => app()->getLocale(), 'list' => $list]);
    $quietAction = 'btn-cancel whitespace-nowrap px-0 font-medium text-gray-600';
@endphp

<x-app-shell :sidebar-items="$shell['sidebarItems']">
    <x-app-content
        :title="__('Manage together')"
        :description="__('Two heads, better gifts.')"
        :breadcrumbs="[
            ['label' => __('Lists'), 'url' => $dashboardUrl],
            ['label' => $list->name, 'url' => $listUrl],
            ['label' => __('Invite')]
        ]"
    >
        <div class="max-w-2xl">
            <form action="{{ route('lists.invite.store', ['locale' => app()->getLocale(), 'list' => $list->slug]) }}" method="POST">
                @csrf

                <div class="mb-6">
                    <label for="email" class="form-label">
                        {{ __('Email address') }} <span class="text-coral-500">*</span>
                    </label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        value="{{ old('email') }}"
                        required
                        placeholder="{{ __('Enter email address') }}"
                        class="form-input @error('email') border-red-500 @enderror"
                    >
                    @error('email')
                        <p class="form-error">{{ $message }}</p>
                    @enderror
                    <p class="form-help">{{ __("They'll get an email with an invite link.") }}</p>
                </div>

                <div class="flex items-center justify-end gap-3 border-t border-gray-100 pt-6">
                    <a href="{{ $listUrl }}" class="btn-cancel">
                        {{ __('Cancel') }}
                    </a>
                    <button type="submit" class="btn-primary">
                        <x-icons.mail class="w-5 h-5" />
                        {{ __('Send invitation') }}
                    </button>
                </div>
            </form>

            @if($list->users->count() > 1)
                <section class="mt-6 border-t border-gray-100 pt-6">
                    <h2 class="font-semibold text-gray-900">{{ __('Collaborators') }}</h2>
                    <ul class="mt-2">
                        @foreach($list->users as $user)
                            <li class="flex items-center justify-between gap-4 py-2">
                                <div class="min-w-0">
                                    <p class="truncate text-gray-900">
                                        {{ $user->name }}
                                        @if($user->is(auth()->user()))
                                            <span class="text-gray-500">({{ __('you') }})</span>
                                        @endif
                                    </p>
                                    <p class="text-sm text-gray-500 wrap-anywhere">{{ $user->email }}</p>
                                </div>
                                @if($user->isNot(auth()->user()))
                                    @if($user->id !== $list->creator_id)
                                        <form action="{{ route('lists.collaborator.remove', ['locale' => app()->getLocale(), 'list' => $list->slug, 'user' => $user->id]) }}" method="POST">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="{{ $quietAction }}" aria-label="{{ __('Remove :name', ['name' => $user->name]) }}">{{ __('Remove') }}</button>
                                        </form>
                                    @endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if($list->pendingInvitations->isNotEmpty())
                <section class="mt-6 border-t border-gray-100 pt-6">
                    <h2 class="font-semibold text-gray-900">{{ __('Not joined yet') }}</h2>
                    <ul class="mt-2">
                        @foreach($list->pendingInvitations as $invitation)
                            <li class="flex items-center justify-between gap-4 py-2">
                                <div class="min-w-0">
                                    <p class="text-gray-900 wrap-anywhere">{{ $invitation->email }}</p>
                                    <p class="text-sm text-gray-500">{{ __('Invited :time', ['time' => $invitation->created_at->diffForHumans()]) }}</p>
                                </div>
                                <form action="{{ route('lists.invitation.cancel', ['locale' => app()->getLocale(), 'invitation' => $invitation->id]) }}" method="POST">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="{{ $quietAction }}" aria-label="{{ __('Cancel the invite for :email', ['email' => $invitation->email]) }}">{{ __('Cancel invite') }}</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </x-app-content>
</x-app-shell>
@endsection
