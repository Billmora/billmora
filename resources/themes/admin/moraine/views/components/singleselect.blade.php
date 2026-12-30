@props([
    'name',
    'label' => null,
    'options' => [],
    'selected' => null,
    'error' => $errors->first($name),
    'required' => null,
    'helper' => null,
])

@php
    $normalizedOptions = collect($options)
        ->values()
        ->map(fn ($o) => [
            'value' => (string) ($o['value'] ?? ''),
            'title' => (string) ($o['title'] ?? ''),
            'subtitle' => (string) ($o['subtitle'] ?? ''),
        ])
        ->all();
@endphp

<div 
    x-data="{
        open: false,
        search: '',
        selected: @js($selected) !== null && @js($selected) !== undefined && @js($selected) !== ''
            ? String(@js($selected)) 
            : null,
        errorVisible: {{ $error ? 'true' : 'false' }},
        options: @js($normalizedOptions),
        select(value) {
            this.selected = String(value);
            this.open = false;
            this.search = '';
            this.errorVisible = false;
            $dispatch('picked', { name: '{{ $name }}', value: this.selected });
        },
        clear() {
            this.selected = null;
            this.errorVisible = false;
            $dispatch('picked', { name: '{{ $name }}', value: null });
        },
        isSelected(value) {
            return this.selected === String(value);
        },
        getSelectedTitle() {
            const option = this.options.find(o => o.value === this.selected);
            return option ? option.title : '';
        },
        matchesSearch(title, subtitle = '') {
            if (this.search === '') return true;
            const q = this.search.toLowerCase();
            return (title ?? '').toLowerCase().includes(q) ||
                (subtitle ?? '').toLowerCase().includes(q);
        },
        hasMatchingOptions() {
            if (this.search === '') return this.options.length > 0;
            const q = this.search.toLowerCase();
            return this.options.some(o =>
                (o.title ?? '').toLowerCase().includes(q) ||
                (o.subtitle ?? '').toLowerCase().includes(q)
            );
        }
    }"
    {{ $attributes->merge(['class' => 'w-full']) }}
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
    <div class="relative my-1">
        <div 
            tabindex="0"
            x-on:click="open = !open"
            @class([
                'cursor-pointer border-2 px-3 py-2 bg-white text-slate-700 rounded-lg focus-within:ring-2 ring-billmora-primary-500',
                'border-red-400' => $error,
                'border-billmora-neutral-100' => !$error,
            ])
        >
            <span x-show="!selected" class="text-slate-500">{{ __('common.choose_option') }}</span>
            <div x-show="selected" x-cloak class="flex items-center justify-between gap-2">
                <span class="inline-flex items-center gap-1 bg-billmora-neutral-100 px-2 py-1 text-sm text-slate-600 font-semibold rounded-md break-all max-w-full">
                    <span x-text="getSelectedTitle()"></span>
                </span>
                <button 
                    type="button" 
                    x-on:click.stop="clear()" 
                    class="hover:text-red-400 cursor-pointer shrink-0"
                >
                    <x-lucide-x class="w-auto h-4" />
                </button>
            </div>
        </div>
        <div 
            x-cloak
            x-show="open"
            x-on:click.away="open = false"
            class="absolute z-10 mt-1 w-full bg-white border-2 border-billmora-neutral-100 rounded-xl p-3"
        >
            <input 
                type="text"
                placeholder="{{ __('admin/common.search') }}"
                x-model="search"
                x-on:input="errorVisible = false"
                class="w-full mb-2 text-slate-700 rounded-lg px-3 py-2 border-2 border-billmora-neutral-100 outline-none focus:ring-2 ring-billmora-primary-500 placeholder:text-slate-500"
            />
            <ul class="max-h-50 overflow-y-auto">
                @foreach ($normalizedOptions as $option)
                    <li 
                        wire:key="ss-{{ $name }}-{{ $option['value'] }}"
                        x-show="matchesSearch(@js($option['title']), @js($option['subtitle']))"
                        x-on:click="select(@js($option['value']))"
                        class="flex items-center justify-between px-3 py-2 rounded-lg cursor-pointer transition ease-in-out duration-150"
                        :class="isSelected(@js($option['value'])) 
                            ? 'bg-billmora-primary-500 text-white' 
                            : 'text-slate-700 hover:bg-billmora-primary-500 hover:text-white'"
                    >
                        <div class="grid gap-1">
                            <span class="font-semibold">{{ $option['title'] }}</span>
                            @if ($option['subtitle'] !== '')
                                <span>{{ $option['subtitle'] }}</span>
                            @endif
                        </div>
                        <span x-show="isSelected(@js($option['value']))" x-cloak class="shrink-0">
                            <x-lucide-check class="w-auto h-5" />
                        </span>
                    </li>
                @endforeach
                <li x-show="!hasMatchingOptions()" x-cloak class="px-3 py-4 text-center text-sm text-slate-500">
                    {{ __('common.no_data') }}
                </li>
            </ul>
        </div>
    </div>
    <input type="hidden" name="{{ $name }}" x-model="selected">
    @if ($error)
        <p class="mt-1 text-sm text-red-400 font-semibold" x-show="errorVisible">
            {{ $error }}
        </p>
    @elseif ($helper)
        <p class="mt-1 text-sm text-slate-500">{{ $helper }}</p>
    @endif
</div>