@props([
    'name',
    'label' => null,
    'options' => [],
    'selected' => null,
    'error' => null,
    'required' => null,
    'helper' => null,
    'disabled' => false,
    'filterBy' => null,
    'filterValue' => null,
])

@php
    $errorKey = trim(preg_replace('/\.+/', '.', preg_replace('/\[(.*?)\]/', '.$1', $name)), '.');
    $resolvedError = $error ?? $errors->first($errorKey);
    $normalizedOptions = collect($options)
        ->values()
        ->map(fn ($o) => [
            'value' => (string) ($o['value'] ?? ''),
            'title' => (string) ($o['title'] ?? ''),
            'subtitle' => (string) ($o['subtitle'] ?? ''),
            'group' => isset($o['group']) ? (string) $o['group'] : '',
        ])
        ->all();
@endphp

<div 
    x-data="{
        open: false,
        search: '',
        disabled: {{ $disabled ? 'true' : 'false' }},
        filterBy: @js($filterBy),
        activeGroup: @js($filterValue) !== null && @js($filterValue) !== undefined && @js($filterValue) !== ''
            ? String(@js($filterValue))
            : null,
        selected: @js($selected) !== null && @js($selected) !== undefined && @js($selected) !== ''
            ? String(@js($selected)) 
            : null,
        errorVisible: {{ $resolvedError ? 'true' : 'false' }},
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
        matchesSearch(title, subtitle = '', group = '') {
            if (this.filterBy && (!this.activeGroup || String(group) !== this.activeGroup)) return false;
            if (this.search === '') return true;
            const q = this.search.toLowerCase();
            return (title ?? '').toLowerCase().includes(q) ||
                (subtitle ?? '').toLowerCase().includes(q);
        },
        hasMatchingOptions() {
            const q = this.search.toLowerCase();
            return this.options.some(o => {
                if (this.filterBy && (!this.activeGroup || o.group !== this.activeGroup)) return false;
                if (q === '') return true;
                return (o.title ?? '').toLowerCase().includes(q) ||
                    (o.subtitle ?? '').toLowerCase().includes(q);
            });
        }
    }"
    @if ($filterBy)
        x-on:picked.window="if ($event.detail.name === filterBy) { const next = $event.detail.value !== null && $event.detail.value !== undefined && $event.detail.value !== '' ? String($event.detail.value) : null; if (activeGroup !== next) { activeGroup = next; if (selected && !options.some(o => o.value === selected && o.group === activeGroup)) clear(); } }"
    @endif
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
            tabindex="{{ $disabled ? '-1' : '0' }}"
            x-on:click="if (!disabled) open = !open"
            @class([
                'border-2 px-3 py-2 text-slate-700 rounded-lg focus-within:ring-2 ring-billmora-primary-500',
                'bg-billmora-neutral-50 cursor-not-allowed opacity-50' => $disabled,
                'bg-white cursor-pointer' => !$disabled,
                'border-red-400' => $resolvedError,
                'border-billmora-neutral-100' => !$resolvedError,
            ])
        >
            <span x-show="!selected" class="text-slate-500">{{ __('common.choose_option') }}</span>
            <div x-show="selected" x-cloak class="flex items-center justify-between gap-2">
                <span class="inline-flex items-center gap-1 bg-billmora-neutral-100 px-2 py-1 text-sm text-slate-600 font-semibold rounded-md break-all max-w-full">
                    <span x-text="getSelectedTitle()"></span>
                </span>
                @if (!$disabled)
                    <button 
                        type="button" 
                        x-on:click.stop="clear()" 
                        class="hover:text-red-400 cursor-pointer shrink-0"
                    >
                        <x-lucide-x class="w-auto h-4" />
                    </button>
                @endif
            </div>
        </div>
        <div 
            x-cloak
            x-show="open && !disabled"
            x-on:click.away="open = false"
            class="absolute z-30 mt-1 w-full bg-white border-2 border-billmora-neutral-100 rounded-xl p-3"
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
                        x-show="matchesSearch(@js($option['title']), @js($option['subtitle']), @js($option['group']))"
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
                        <span
                            class="shrink-0 opacity-0"
                            :class="isSelected(@js($option['value'])) ? 'opacity-100' : 'opacity-0'"
                        >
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
    @if ($resolvedError)
        <p class="mt-1 text-sm text-red-400 font-semibold" x-show="errorVisible">
            {{ $resolvedError }}
        </p>
    @elseif ($helper)
        <p class="mt-1 text-sm text-slate-500">{{ $helper }}</p>
    @endif
</div>