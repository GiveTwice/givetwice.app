@extends('layouts.app')

@section('title', __('Page Not Found'))

@section('content')
<div class="flex flex-col items-center justify-center min-h-[60vh] text-center px-4">

    <div class="mb-8">
        <svg class="w-40 h-40 md:w-52 md:h-52" viewBox="0 0 120 120" fill="none" xmlns="http://www.w3.org/2000/svg">

            <path
                d="M60 100C60 100 15 70 15 40C15 25 27 15 42 15C52 15 58 22 60 28C62 22 68 15 78 15C93 15 105 25 105 40C105 70 60 100 60 100Z"
                fill="#D03739"
            />

            <path
                d="M60 28L55 45L65 55L55 70L60 100"
                stroke="#b91c1c"
                stroke-width="3"
                stroke-linecap="round"
                stroke-linejoin="round"
                fill="none"
                opacity="0.6"
            />

            <line
                x1="10"
                y1="75"
                x2="110"
                y2="35"
                stroke="#9ca3af"
                stroke-width="4"
                stroke-linecap="round"
            />

            <polygon
                points="110,35 95,30 100,45"
                fill="#9ca3af"
            />

            <polygon
                points="10,75 20,82 20,68"
                fill="#9ca3af"
            />
        </svg>
    </div>

    <p class="text-coral-600 font-semibold text-lg mb-2">404</p>

    <h1 class="text-3xl md:text-4xl font-bold text-gray-900 mb-4">
        {{ __('This page got lost') }}
    </h1>

    <p class="text-gray-600 text-lg mb-8 max-w-md">
        {{ __('The link may be broken, or the page moved.') }}
    </p>

    <a href="{{ url('/' . app()->getLocale()) }}" class="btn-primary">
        <x-icons.arrow-left class="w-5 h-5" />
        {{ __('Back to Home') }}
    </a>

    <p class="mt-12 text-sm text-gray-500">
        {{ __("If you think this is a mistake, please") }}
        <a href="{{ route('contact', ['locale' => app()->getLocale()]) }}" class="text-coral-500 hover:text-coral-600 underline">{{ __('contact us') }}</a>.
    </p>
</div>
@endsection
