@props(['title', 'subtitle', 'muted'])
<x-page-card icon="🔕" :title="$title" :subtitle="$subtitle">
    @if($muted)
        <p role="status" data-muted class="rounded-lg bg-teal-50 p-3 text-teal-800">{{ __('Done. No more of these emails.') }}</p>
    @else
        <form method="POST" action="{{ request()->fullUrl() }}">@csrf<button class="btn-primary min-h-11 w-full justify-center">{{ __('Stop these emails') }}</button></form>
    @endif
</x-page-card>
