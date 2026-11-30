@extends('layouts.app')

@section('title', __('Followed lists'))

@section('robots', 'noindex, nofollow')

@section('content')
@php
    $shell = \App\Helpers\AppShellHelper::friends(auth()->user(), $followedLists->count());
@endphp

<x-app-shell :sidebar-items="$shell['sidebarItems']">
    <x-app-content
        :title="__('Followed lists')"
        :description="__('Lists you follow.')"
    >
        <div x-data="friendsPage()">
        @if($followedLists->isEmpty())
            <div class="py-16 text-center">
                <div class="max-w-md mx-auto">
                    <div class="w-20 h-20 bg-cream-100 rounded-full flex items-center justify-center mx-auto mb-6">
                        <x-icons.users class="w-10 h-10 text-cream-400" />
                    </div>
                    <h3 class="text-xl font-semibold text-gray-900 mb-2">{{ __('No followed lists yet') }}</h3>
                    <p class="text-gray-500 mb-6">{{ __('Open a shared list and choose Follow. Reserving while logged in follows that list too.') }}</p>
                </div>
            </div>
        @else
            @unless($globalNotificationsEnabled)
                <p class="mb-4 text-sm text-gray-600">
                    {{ __('Emails for followed lists are off.') }}
                    <a href="{{ route('settings', ['locale' => app()->getLocale()]) }}#notifications" class="font-medium text-coral-600 hover:text-coral-700">{{ __('Turn them on in Settings') }}</a>
                </p>
            @endunless
            <ul class="divide-y divide-gray-100">
                @foreach($followedLists as $followedList)
                    @php
                        $owner = $followedList->list->creator;
                    @endphp
                    <li
                        class="flex items-center justify-between gap-3 py-3"
                        x-data="{ notifications: @js((bool) $followedList->notifications), toggling: false, saved: false }"
                    >
                        <a href="{{ $followedList->list->getPublicUrl() }}" class="group flex min-w-0 items-center gap-3">
                            @if($owner->hasProfileImage())
                                <img src="{{ $owner->getProfileImageUrl('thumb') }}" alt="" class="size-10 shrink-0 rounded-full object-cover">
                            @else
                                <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-coral-600 text-sm font-bold text-white">{{ $owner->getInitials() }}</span>
                            @endif
                            <span class="min-w-0">
                                <span class="block font-medium text-gray-900 wrap-anywhere group-hover:text-coral-600">{{ $followedList->list->name }}</span>
                                <span class="block text-sm text-gray-500 wrap-anywhere">{{ __('by :name', ['name' => $owner->name]) }}</span>
                            </span>
                        </a>

                        <div class="relative shrink-0">
                            <button
                                type="button"
                                x-on:click="toggleListNotifications({{ $followedList->id }}, $data)"
                                :disabled="toggling || !globalEnabled"
                                class="inline-flex min-h-11 sm:min-h-10 cursor-pointer items-center gap-2.5 rounded-[10px] px-1 text-[0.906rem] font-semibold text-gray-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-coral-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed"
                                role="switch"
                                :aria-checked="notifications"
                            >
                                <span>{{ __('Email me') }}</span>
                                <span aria-hidden="true" class="relative h-5 w-9 shrink-0 rounded-full transition-colors" :class="notifications && globalEnabled ? 'bg-teal-600' : 'bg-gray-300'">
                                    <span class="absolute top-0.5 left-0.5 h-4 w-4 rounded-full bg-white shadow-sm transition-transform" :class="notifications && globalEnabled ? 'translate-x-4' : 'translate-x-0'"></span>
                                </span>
                            </button>
                            <div
                                x-show="saved"
                                x-transition:enter="transition ease-out duration-300"
                                x-transition:enter-start="opacity-0"
                                x-transition:enter-end="opacity-100"
                                x-transition:leave="transition ease-in duration-300"
                                x-transition:leave-start="opacity-100"
                                x-transition:leave-end="opacity-0"
                                class="absolute top-full left-1/2 -translate-x-1/2 mt-1 text-sm text-teal-600 font-medium whitespace-nowrap"
                            >
                                {{ __('Saved!') }}
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        </div>
    </x-app-content>
</x-app-shell>
@endsection

@push('scripts')
<script>
function friendsPage() {
    return {
        globalEnabled: @js($globalNotificationsEnabled),

        async toggleListNotifications(followedListId, data) {
            data.toggling = true;

            try {
                const response = await fetch(`{{ url('/' . app()->getLocale() . '/friends') }}/${followedListId}/notifications`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json'
                    }
                });

                const result = await response.json();

                if (response.ok) {
                    data.notifications = result.notifications;
                    this.showListSaved(data);
                }
            } catch (error) {
                console.error('Error toggling list notifications:', error);
            } finally {
                data.toggling = false;
            }
        },

        showListSaved(data) {
            if (data.savedTimeout) {
                clearTimeout(data.savedTimeout);
            }
            data.saved = true;
            data.savedTimeout = setTimeout(() => {
                data.saved = false;
            }, 5000);
        }
    }
}
</script>
@endpush
