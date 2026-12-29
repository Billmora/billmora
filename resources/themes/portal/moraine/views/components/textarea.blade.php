@props([
    'name',
    'label' => null,
    'value' => null,
    'error' => null,
    'required' => null,
    'helper' => null,
    'placeholder' => null,
])

@php
    /**
     * Normalize the HTML input name (bracket notation) into Laravel's validation key (dot notation).
     */
    $errorKey = preg_replace('/\[(.*?)\]/', '.$1', $name);
    $errorKey = preg_replace('/\.+/', '.', $errorKey);
    $errorKey = trim($errorKey, '.');

    $resolvedError = $error ?? $errors->first($errorKey);
    
    $resolvedValue = old($errorKey, $value);
@endphp

<div 
    x-data="{ errorVisible: {{ $resolvedError ? 'true' : 'false' }} }" 
    class="w-full"
>
    @if ($label)
        <div class="flex gap-1">
            <label for="{{ $name }}" class="block text-slate-600 font-semibold mb-0.5">
                {{ $label }}
            </label>
            <span class="text-slate-600">
                {{ $required ? __('common.symbol_required') : __('common.symbol_optional') }}
            </span>
        </div>
    @endif

    <div class="my-1">
        <textarea
            name="{{ $name }}"
            id="{{ $name }}"
            placeholder="{{ $placeholder }}"
            x-on:input="errorVisible = false"
            @class([
                'w-full text-slate-700 rounded-lg px-3 py-2 border-2 outline-none focus:ring-2 ring-billmora-primary-500 placeholder:text-slate-500',
                'bg-billmora-neutral-50 cursor-not-allowed' => $attributes->has('disabled'),
                'cursor-text' => !$attributes->has('disabled'),
                'border-red-400' => $resolvedError,
                'border-billmora-neutral-100' => !$resolvedError,
            ])
            {{ $attributes->except(['required', 'pattern', 'minlength', 'maxlength']) }}
        >{{ $resolvedValue ?? $slot }}</textarea>
    </div>
    @if ($resolvedError)
        <p class="mt-1 text-sm text-red-400 font-semibold" x-show="errorVisible">
            {{ $resolvedError }}
        </p>
    @elseif ($helper)
        <p class="mt-1 text-sm text-slate-500">{{ $helper }}</p>
    @endif
</div>