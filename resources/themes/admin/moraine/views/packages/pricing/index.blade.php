@extends('admin::layouts.app')

@section('title', "Package Pricing")

@section('body')
    <div class="flex flex-col gap-5">
        <x-admin::tabs :tabs="[
            [
                'route' => route('admin.packages.edit', ['package' => $package->id]),
                'icon' => 'lucide-package',
                'label' => __('admin/packages.tabs.summary'),
            ],
            [
                'route' => route('admin.packages.pricing', ['package' => $package->id]),
                'icon' => 'lucide-badge-cent',
                'label' => __('admin/packages.tabs.pricing'),
            ],
            [
                'route' => route('admin.packages.fields', ['package' => $package->id]),
                'icon' => 'lucide-list-todo',
                'label' => __('admin/packages.tabs.fields'),
            ],
            [
                'route' => route('admin.packages.provisioning', ['package' => $package->id]),
                'icon' => 'lucide-plug',
                'label' => 'Provisioning',
            ],
            [
                'route' => route('admin.packages.scaling', ['package' => $package->id]),
                'icon' => 'lucide-arrow-up-down',
                'label' => __('admin/packages.tabs.scaling'),
            ],
        ]" active="{{ request()->url() }}" />
        <div class="flex flex-col gap-4">
            <div class="flex flex-col md:flex-row gap-4 justify-between items-center">
                <a href="{{ route('admin.packages.pricing.create', ['package' => $package->id]) }}"
                    class="flex gap-1 items-center bg-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 ml-auto text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
                    <x-lucide-plus class="w-auto h-5" />
                    {{ __('common.create') }}
                </a>
            </div>
            <div class="overflow-x-auto" data-sortable-wrapper>
                <div class="min-w-full inline-block align-middle">
                    <div class="border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
                        <table class="min-w-full divide-y divide-billmora-neutral-100">
                            <thead class="bg-billmora-neutral-100">
                                <tr>
                                    <th scope="col" class="w-10 px-4 py-4"></th>
                                    <th scope="col"
                                        class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">#</th>
                                    <th scope="col"
                                        class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                        {{ __('admin/packages.pricing.name_label') }}</th>
                                    <th scope="col"
                                        class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                        {{ __('admin/packages.pricing.type_label') }}</th>
                                    <th scope="col"
                                        class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                        {{ __('admin/packages.pricing.billing_period_label') }}</th>
                                    <th scope="col"
                                        class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                        {{ __('admin/packages.pricing.time_interval_label') }}</th>
                                    <th scope="col"
                                        class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                        {{ __('common.created_at') }}</th>
                                    <th scope="col"
                                        class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">
                                        {{ __('common.action') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white" data-sortable="PackagePrice">
                                @forelse ($package->prices as $price)
                                    <tr data-id="{{ $price->id }}">
                                        <td class="px-4 py-4 whitespace-nowrap text-slate-300">
                                            <x-lucide-grip-vertical class="w-5 h-5 drag-handle" />
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $loop->iteration }}
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $price->name }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $price->type }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                            {{ $price->billing_period }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                            {{ $price->time_interval }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                            {{ $price->created_at->format(Billmora::getGeneral('company_date_format')) }}</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium space-x-2">
                                            <a href="{{ route('admin.packages.pricing.edit', ['package' => $package->id, 'pricing' => $price->id]) }}"
                                                class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-600">
                                                {{ __('common.edit') }}
                                            </a>
                                            <x-admin::modal.trigger modal="deleteModal-{{ $price->id }}" variant="open"
                                                class="inline-flex items-center text-sm font-semibold text-red-400 hover:text-red-500 cursor-pointer">{{ __('common.delete') }}</x-admin::modal.trigger>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="8" class="px-6 py-8 text-center text-sm text-slate-400">
                                            {{ __('common.no_data') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            @foreach ($package->prices as $price)
                <x-admin::modal.content modal="deleteModal-{{ $price->id }}" variant="danger" size="xl" position="centered"
                    title="{{ __('common.delete_modal_title') }}"
                    description="{{ __('common.delete_modal_description', ['item' => $price->name]) }}">
                    <form
                        action="{{ route('admin.packages.pricing.destroy', ['package' => $package->id, 'pricing' => $price->id]) }}"
                        method="POST" novalidate>
                        @csrf
                        @method('DELETE')
                        <div class="flex justify-end gap-2 mt-4">
                            <x-admin::modal.trigger type="button" variant="close"
                                class="bg-billmora-neutral-50 border-2 border-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 text-billmora-primary-500 hover:text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">{{ __('common.cancel') }}</x-admin::modal.trigger>
                            <button type="submit"
                                class="bg-red-500 border-2 border-red-500 hover:bg-red-600 px-3 py-2 text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">{{ __('common.delete') }}</button>
                        </div>
                    </form>
                </x-admin::modal.content>
            @endforeach
        </div>
    </div>
@endsection