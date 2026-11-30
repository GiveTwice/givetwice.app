@props([
    'occasion' => '',
    'date' => null,
])

<fieldset class="mb-6 flex flex-col gap-3" x-data="{ occasion: @js($occasion) }">
    <legend class="form-label">{{ __('What is the occasion?') }}</legend>
    <div class="flex flex-wrap gap-2">
        @foreach(['' => __('No date'), 'sinterklaas' => __('Sinterklaas'), 'christmas' => __('Christmas'), 'birthday' => __('Birthday'), 'other' => __('Other')] as $value => $label)
            <label class="cursor-pointer">
                <input type="radio" x-model="occasion" x-on:change="if (occasion === '') { $refs.date.value = ''; }" name="occasion" value="{{ $value }}" @checked($occasion === $value) class="peer sr-only">
                <span class="block rounded-full border border-cream-300 px-3 py-1.5 text-sm peer-checked:border-coral-500 peer-checked:bg-coral-50 peer-checked:text-coral-700 peer-focus-visible:outline-2 peer-focus-visible:outline-coral-500">{{ $label }}</span>
            </label>
        @endforeach
    </div>
    @error('occasion')<p class="form-error">{{ $message }}</p>@enderror
    <div class="flex flex-col gap-3" x-show="occasion !== ''" @if($occasion === '') x-cloak @endif>
        <label for="occasion_date" class="form-label">{{ __('Date') }}</label>
        <input id="occasion_date" x-ref="date" name="occasion_date" type="date" value="{{ $date }}" class="form-input">
        @error('occasion_date')<p class="form-error">{{ $message }}</p>@enderror
        <p class="text-sm text-gray-500" x-show="occasion === 'sinterklaas'" @if($occasion !== 'sinterklaas') x-cloak @endif>{{ __('In the Netherlands, presents are opened on 5 December. Pick the date that suits your family.') }}</p>
    </div>
</fieldset>
