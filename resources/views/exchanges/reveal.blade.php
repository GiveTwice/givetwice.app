@extends('layouts.app')
@section('title', __('Your draw'))
@section('content')
<div class="py-8 space-y-6">
    <p class="text-center text-sm text-gray-500 break-words">{{ collect([$exchange->name, $exchange->event_date?->format('d/m/Y'), $exchange->formatBudget()])->filter()->implode(' · ') }}</p>
    <x-page-card class="space-y-5 text-center">
        @if(!$revealed)
            <h1 class="text-2xl font-bold break-words">{{ __('Hi :name!', ['name' => $participant->name]) }}</h1>
            <p class="text-gray-600">{{ __('Your draw is ready. Make sure nobody is peeking.') }}</p>
            <div class="text-6xl text-coral-500 py-6">?</div>
            <form method="POST" action="{{ route('exchanges.reveal.show', [app()->getLocale(), $participant->token]) }}">
                @csrf <button class="btn-primary w-full">{{ __('Show my draw') }}</button>
            </form>
        @else
            <p class="text-gray-600">{{ __('You\'re buying for...') }}</p>
            <h1 class="text-3xl font-bold text-coral-500 break-words">{{ $assignedTo->name }}</h1>
            @if($wishlist)
                @if($gifts->isNotEmpty())
                    <ul class="divide-y divide-cream-200 border-y border-cream-200 text-left">
                        @foreach($gifts as $gift)
                            <li class="flex items-center gap-3 py-3">
                                <div class="h-12 w-12 shrink-0 overflow-hidden rounded-lg border border-cream-200 bg-white">
                                    @if($gift->hasImage())
                                        <img src="{{ $gift->getImageUrl('thumb') }}" alt="" class="h-full w-full object-contain" loading="lazy">
                                    @else
                                        <div class="flex h-full w-full items-center justify-center text-gray-400"><x-icons.image-placeholder class="h-5 w-5" /></div>
                                    @endif
                                </div>
                                <p class="min-w-0 flex-1 break-words text-gray-900">{{ $gift->title ?: __('Untitled gift') }}</p>
                                @if($gift->hasPrice())
                                    <p class="shrink-0 text-sm text-gray-500">{{ $gift->formatPrice() }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                <a href="{{ $wishlist->getPublicUrl(app()->getLocale()) }}" class="btn-primary w-full">
                    {{ $giftCount > 0 ? trans_choice('See :count wish|See all :count wishes', $giftCount, ['count' => $giftCount]) : __('See wishlist') }}
                </a>
            @else
                <p class="text-gray-600">{{ $assignedTo->name }} {{ __('hasn\'t made a wishlist yet.') }}</p>
            @endif
            @if(!$participantHasWishlist)
                <a href="{{ route('exchanges.wishlist', [app()->getLocale(), $participant->token]) }}" class="btn-link">{{ __('Add your own wishlist') }} <x-icons.arrow-right class="h-4 w-4" /></a>
            @endif
        @endif
    </x-page-card>
</div>
@endsection
