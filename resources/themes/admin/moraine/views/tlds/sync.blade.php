@extends('admin::layouts.app')

@section('title', __('admin/tlds.sync.title'))

@section('body')
    <div class="flex flex-col gap-5">
        <div class="flex flex-col md:flex-row gap-3 justify-between items-start md:items-center">
            <div>
                <h1 class="text-xl font-bold text-slate-800">{{ __('admin/tlds.sync.title') }}</h1>
                <p class="text-sm text-slate-500">{{ __('admin/tlds.sync.description') }}</p>
            </div>
            <a href="{{ route('admin.tlds') }}"
                class="bg-billmora-neutral-50 border-2 border-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 text-billmora-primary-500 hover:text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
                {{ __('common.cancel') }}
            </a>
        </div>

        @if ($registrars->isEmpty())
            <x-admin::alert variant="warning" title="{{ __('admin/tlds.sync.no_registrars_title') }}">
                {{ __('admin/tlds.sync.no_registrars_desc') }}
            </x-admin::alert>
        @else
            <form action="{{ route('admin.tlds.sync') }}" method="GET"
                class="grid gap-4 bg-white p-6 border-2 border-billmora-neutral-100 rounded-2xl" novalidate>
                <div class="grid md:grid-cols-4 gap-4">
                    <x-admin::select
                        name="registrar_id"
                        label="{{ __('admin/tlds.sync.registrar_label') }}"
                        helper="{{ __('admin/tlds.sync.registrar_helper') }}"
                        required
                    >
                        @foreach ($registrars as $registrar)
                            <option value="{{ $registrar->id }}" @selected((int) $selectedRegistrarId === $registrar->id)>
                                {{ $registrar->name }} ({{ $registrar->provider }})
                            </option>
                        @endforeach
                    </x-admin::select>

                    <x-admin::select
                        name="markup_type"
                        label="{{ __('admin/tlds.sync.markup_type_label') }}"
                        helper="{{ __('admin/tlds.sync.markup_type_helper') }}"
                    >
                        <option value="percent" @selected($markupType === 'percent')>{{ __('admin/tlds.sync.markup_percent') }}</option>
                        <option value="fixed" @selected($markupType === 'fixed')>{{ __('admin/tlds.sync.markup_fixed') }}</option>
                    </x-admin::select>

                    <x-admin::input
                        type="number"
                        step="0.01"
                        name="markup_value"
                        label="{{ __('admin/tlds.sync.markup_value_label') }}"
                        helper="{{ __('admin/tlds.sync.markup_value_helper') }}"
                        value="{{ $markupValue }}"
                        required
                    />

                    <x-admin::select
                        name="rounding"
                        label="{{ __('admin/tlds.sync.rounding_label') }}"
                        helper="{{ __('admin/tlds.sync.rounding_helper') }}"
                    >
                        <option value="none" @selected($rounding === 'none')>{{ __('admin/tlds.sync.rounding_none') }}</option>
                        <option value="ceil" @selected($rounding === 'ceil')>{{ __('admin/tlds.sync.rounding_ceil') }}</option>
                        <option value="dot_99" @selected($rounding === 'dot_99')>{{ __('admin/tlds.sync.rounding_dot_99') }}</option>
                        <option value="nearest_1000" @selected($rounding === 'nearest_1000')>{{ __('admin/tlds.sync.rounding_nearest_1000') }}</option>
                    </x-admin::select>
                </div>

                <div class="grid md:grid-cols-4 gap-4 items-start">
                    <x-admin::input
                        type="text"
                        name="search"
                        label="{{ __('admin/tlds.sync.search_label') }}"
                        helper="{{ __('admin/tlds.sync.search_helper') }}"
                        placeholder="{{ __('admin/tlds.sync.search_placeholder') }}"
                        value="{{ $search }}"
                    />

                    <x-admin::select
                        name="default_status"
                        label="{{ __('admin/tlds.sync.default_status_label') }}"
                        helper="{{ __('admin/tlds.sync.default_status_helper') }}"
                    >
                        <option value="hidden" @selected($defaultStatus === 'hidden')>{{ __('admin/tlds.sync.status_hidden') }}</option>
                        <option value="visible" @selected($defaultStatus === 'visible')>{{ __('admin/tlds.sync.status_visible') }}</option>
                    </x-admin::select>

                    <x-admin::checkbox
                        name="currencies"
                        label="{{ __('admin/tlds.sync.currencies_label') }}"
                        helper="{{ __('admin/tlds.sync.currencies_helper') }}"
                        :options="$currencies->pluck('code', 'code')->all()"
                        :checked="$selectedCurrencyCodes"
                        class="flex flex-wrap gap-4 py-1"
                        required
                    />

                    <x-admin::toggle
                        name="assign_registrar"
                        label="{{ __('admin/tlds.sync.assign_registrar_label') }}"
                        helper="{{ __('admin/tlds.sync.assign_registrar_helper') }}"
                        :checked="$assignRegistrar"
                    />
                </div>

                <div class="flex justify-end gap-2">
                    @if ($selectedPlugin)
                        <button type="submit" name="refresh" value="1"
                            class="inline-flex items-center gap-1.5 bg-billmora-neutral-50 border-2 border-billmora-neutral-200 hover:bg-billmora-neutral-100 px-3 py-2 text-slate-700 rounded-lg transition-colors duration-150 cursor-pointer">
                            <x-lucide-refresh-cw class="w-4 h-4" />
                            {{ __('admin/tlds.sync.refresh') }}
                        </button>
                    @endif
                    <button type="submit"
                        class="inline-flex items-center gap-1.5 bg-billmora-primary-500 hover:bg-billmora-primary-600 px-4 py-2 text-white rounded-lg transition-colors duration-150 cursor-pointer">
                        <x-lucide-download class="w-4 h-4" />
                        {{ __('admin/tlds.sync.preview') }}
                    </button>
                </div>
            </form>

            @if ($fetchError)
                <x-admin::alert variant="danger" title="{{ __('admin/tlds.sync.fetch_error_title') }}">
                    {{ $fetchError }}
                </x-admin::alert>
            @endif

            @if ($selectedPlugin && !$fetchError)
                <form action="{{ route('admin.tlds.sync.store') }}" method="POST"
                    x-data="{
                        allTlds: @js(array_column($previewRows, 'tld')),
                        newTlds: @js(array_values(array_column(array_filter($previewRows, fn ($r) => $r['is_new']), 'tld'))),
                        selected: @js(array_values(array_column(array_filter($previewRows, fn ($r) => !$r['is_new']), 'tld'))),
                    }"
                    class="flex flex-col gap-4" novalidate>
                    @csrf
                    <input type="hidden" name="registrar_id" value="{{ $selectedPlugin->id }}">
                    <input type="hidden" name="markup_type" value="{{ $markupType }}">
                    <input type="hidden" name="markup_value" value="{{ $markupValue }}">
                    <input type="hidden" name="rounding" value="{{ $rounding }}">
                    <input type="hidden" name="default_status" value="{{ $defaultStatus }}">
                    <input type="hidden" name="assign_registrar" value="{{ $assignRegistrar ? 1 : 0 }}">
                    @foreach ($selectedCurrencyCodes as $code)
                        <input type="hidden" name="currencies[]" value="{{ $code }}">
                    @endforeach

                    <div class="flex flex-wrap gap-2 justify-between items-center bg-white px-5 py-3 border-2 border-billmora-neutral-100 rounded-2xl">
                        <div class="flex flex-wrap gap-2 items-center text-sm">
                            <button type="button" @click="selected = [...allTlds]"
                                class="px-2.5 py-1 rounded-lg bg-billmora-neutral-100 hover:bg-billmora-neutral-200 text-slate-700 cursor-pointer">
                                {{ __('admin/tlds.sync.select_all') }}
                            </button>
                            <button type="button" @click="selected = [...newTlds]"
                                class="px-2.5 py-1 rounded-lg bg-billmora-neutral-100 hover:bg-billmora-neutral-200 text-slate-700 cursor-pointer">
                                {{ __('admin/tlds.sync.select_new') }}
                            </button>
                            <button type="button" @click="selected = []"
                                class="px-2.5 py-1 rounded-lg bg-billmora-neutral-100 hover:bg-billmora-neutral-200 text-slate-700 cursor-pointer">
                                {{ __('admin/tlds.sync.clear_selection') }}
                            </button>
                            <span class="text-slate-500 ml-2">
                                <span x-text="selected.length" class="font-semibold text-slate-800"></span> / {{ count($previewRows) }} {{ __('admin/tlds.sync.selected_count') }}
                            </span>
                        </div>
                        <button type="submit" :disabled="selected.length === 0"
                            class="inline-flex items-center gap-1.5 bg-billmora-primary-500 hover:bg-billmora-primary-600 disabled:opacity-50 px-4 py-2 text-white rounded-lg transition-colors duration-150 cursor-pointer">
                            <x-lucide-check class="w-4 h-4" />
                            {{ __('admin/tlds.sync.apply') }}
                        </button>
                    </div>

                    <div class="overflow-x-auto">
                        <div class="min-w-full inline-block align-middle">
                            <div class="border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
                                <table class="min-w-full divide-y divide-billmora-neutral-100">
                                    <thead class="bg-billmora-neutral-100">
                                        <tr>
                                            <th scope="col" class="w-10 px-4 py-4"></th>
                                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/tlds.tld_label') }}</th>
                                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/tlds.status_label') }}</th>
                                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/tlds.sync.wholesale_label') }}</th>
                                            @foreach ($targetCurrencies as $currency)
                                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                                    {{ __('admin/tlds.sync.calculated_label', ['currency' => $currency->code]) }}
                                                </th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white">
                                        @forelse ($previewRows as $row)
                                            <tr>
                                                <td class="px-4 py-4 whitespace-nowrap">
                                                    <input type="checkbox" name="selected_tlds[]" value="{{ $row['tld'] }}"
                                                        x-model="selected"
                                                        class="w-4 h-4 accent-billmora-primary-500 border-2 border-billmora-neutral-100 outline-none focus:ring-2 ring-billmora-primary-500 cursor-pointer">
                                                </td>
                                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800 font-semibold">
                                                    {{ $row['tld'] }}
                                                </td>
                                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                                    @if ($row['is_new'])
                                                        <span class="px-2.5 py-0.5 rounded-full text-xs bg-emerald-100 text-emerald-700 font-semibold">{{ __('admin/tlds.sync.badge_new') }}</span>
                                                    @else
                                                        <span class="px-2.5 py-0.5 rounded-full text-xs bg-blue-100 text-blue-700 font-semibold">{{ __('admin/tlds.sync.badge_update') }}</span>
                                                    @endif
                                                </td>
                                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-600">
                                                    {{ $row['source_currency'] }}
                                                    R: {{ number_format($row['remote']['register_price'], 2) }} /
                                                    T: {{ number_format($row['remote']['transfer_price'], 2) }} /
                                                    Rn: {{ number_format($row['remote']['renew_price'], 2) }}
                                                </td>
                                                @foreach ($targetCurrencies as $currency)
                                                    @php($calc = $row['calculated'][$currency->code] ?? null)
                                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                                        @if ($calc)
                                                            R: <strong>{{ number_format($calc['register_price'], 2) }}</strong> /
                                                            T: <strong>{{ number_format($calc['transfer_price'], 2) }}</strong> /
                                                            Rn: <strong>{{ number_format($calc['renew_price'], 2) }}</strong>
                                                        @endif
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="{{ 4 + $targetCurrencies->count() }}" class="px-6 py-8 text-center text-sm text-slate-400">
                                                    {{ __('common.no_data') }}
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </form>
            @endif
        @endif
    </div>
@endsection
