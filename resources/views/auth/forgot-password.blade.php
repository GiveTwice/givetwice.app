@extends('layouts.guest')

@section('title', __('Forgot your password?'))

@section('robots', 'noindex, nofollow')

@section('content')
<div class="bg-white p-6 sm:p-8 rounded-2xl shadow-sm border border-cream-200">
    @if (session('reset_link_email'))
        <div class="text-center mb-6">
            <div class="inline-flex items-center justify-center w-14 h-14 bg-sunny-100 text-sunny-600 rounded-2xl text-2xl mb-4 transform rotate-3">
                &#128273;
            </div>
            <h1 class="text-2xl font-bold text-gray-900">{{ __('Check your inbox') }}</h1>
            <p class="text-gray-600 mt-2 break-words">
                {!! __('If :email has an account, the reset link is on its way.', ['email' => '<strong class="text-gray-900">'.e(session('reset_link_email')).'</strong>']) !!}
            </p>
        </div>

        <div class="flex items-center justify-between gap-4 border-t border-cream-200">
            <a href="{{ url('/' . app()->getLocale() . '/forgot-password') }}" class="btn-cancel whitespace-nowrap px-0 font-medium text-gray-600">{{ __('Use another email') }}</a>
            <a href="{{ url('/' . app()->getLocale() . '/login') }}" class="btn-cancel whitespace-nowrap px-0 font-medium text-gray-600">{{ __('Back to login') }}</a>
        </div>
    @else
        <div class="text-center mb-6">
            <div class="inline-flex items-center justify-center w-14 h-14 bg-sunny-100 text-sunny-600 rounded-2xl text-2xl mb-4 transform rotate-3">
                &#128273;
            </div>
            <h1 class="text-2xl font-bold text-gray-900">{{ __('Forgot your password?') }}</h1>
            <p class="text-gray-600 mt-2">
                {{ __("No worries. Enter your email and we'll send a reset link.") }}
            </p>
        </div>

        @if ($errors->any())
            <div class="alert-error mb-6 text-sm">
                @if ($errors->count() === 1)
                    {{ $errors->first() }}
                @else
                    <ul class="space-y-1">
                        @foreach ($errors->all() as $error)
                            <li class="flex items-start gap-2">
                                <span class="text-red-400 mt-0.5">&times;</span>
                                <span>{{ $error }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif

        <form method="POST" action="{{ url('/forgot-password') }}">
            @csrf

            <div class="mb-6">
                <label for="email" class="form-label">{{ __('Email') }}</label>
                <input type="email" name="email" id="email" value="{{ old('email') }}" autocomplete="username" spellcheck="false" required autofocus class="form-input">
            </div>

            <button type="submit" class="btn-primary w-full">
                {{ __('Send reset link') }}
            </button>
        </form>

        <div class="mt-6 text-center">
            <a href="{{ url('/' . app()->getLocale() . '/login') }}" class="inline-flex items-center text-coral-600 hover:text-coral-700 font-medium">
                <span class="mr-2">&larr;</span> {{ __('Back to login') }}
            </a>
        </div>
    @endif
</div>
@endsection
