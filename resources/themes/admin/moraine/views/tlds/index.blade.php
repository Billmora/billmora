@extends('admin::layouts.app')

@section('title', 'Manage TLDs')

@section('body')
    <div class="flex flex-col gap-4">
        <div class="flex flex-col md:flex-row gap-4 justify-between items-center">
            <div class="w-full md:w-100">
                <form action="{{ route('admin.tlds') }}" method="GET" class="relative inline-block max-w-150 w-full group" novalidate>
                    <div class="absolute top-1/2 -translate-y-1/2 left-2.5 pointer-events-none">
                        <x-lucide-search class="w-5 h-auto text-slate-500 group-focus-within:text-billmora-primary-500" />
                    </div>
                    <input type="text" name="search" id="search" placeholder="{{ __('admin/common.search') }}"
                        value="{{ request('search') }}"
                        class="w-full px-6 py-3 pl-10 bg-white text-slate-700 placeholder:text-slate-500 border-2 border-billmora-neutral-100 rounded-xl group-focus-within:outline-2 outline-billmora-primary-500">
                    <div class="absolute top-1/2 -translate-y-1/2 right-1.5">
                        <button type="submit"
                            class="bg-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-1.5 text-white rounded-lg transition duration-300 cursor-pointer">{{ __('common.submit') }}</button>
                    </div>
                </form>
            </div>
            <div class="flex gap-2 items-center ml-auto">
                @can('tlds.update')
                    <a href="{{ route('admin.tlds.sync') }}"
                        class="flex gap-1 items-center bg-billmora-neutral-50 border-2 border-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 text-billmora-primary-500 hover:text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
                        <x-lucide-refresh-cw class="w-auto h-4" />
                        {{ __('admin/tlds.sync.button') }}
                    </a>
                @endcan
                @can('tlds.create')
                    <a href="{{ route('admin.tlds.create') }}"
                        class="flex gap-1 items-center bg-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
                        <x-lucide-plus class="w-auto h-5" />
                        {{ __('common.create') }}
                    </a>
                @endcan
            </div>
        </div>
        <div class="overflow-x-auto" data-sortable-wrapper>
            <div class="min-w-full inline-block align-middle">
                <div class="border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
                    <table class="min-w-full divide-y divide-billmora-neutral-100">
                        <thead class="bg-billmora-neutral-100">
                            <tr>
                                <th scope="col" class="w-10 px-4 py-4"></th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                    {{ __('admin/tlds.tld_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                    {{ __('admin/tlds.registrar_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                    {{ __('admin/tlds.status_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                    {{ __('common.created_at') }}</th>
                                <th scope="col" class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">
                                    {{ __('common.action') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white" data-sortable="Tld">
                            @forelse ($tlds as $tld)
                                <tr data-id="{{ $tld->id }}">
                                    <td class="px-4 py-4 whitespace-nowrap text-slate-300">
                                        <x-lucide-grip-vertical class="w-5 h-5 drag-handle" />
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800 font-semibold">{{ $tld->tld }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                        {{ $tld->plugin?->name }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                        {{ $tld->status }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                        {{ $tld->created_at->format(Billmora::getGeneral('company_date_format')) }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium space-x-2">
                                        @can('tlds.update')
                                            <a href="{{ route('admin.tlds.edit', ['tld' => $tld->id]) }}"
                                                class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-hover">
                                                {{ __('common.edit') }}
                                            </a>
                                        @endcan
                                        @can('tlds.delete')
                                            <x-admin::modal.trigger modal="deleteModal-{{ $tld->id }}" variant="open"
                                                class="inline-flex items-center text-sm font-semibold text-red-400 hover:text-red-500 cursor-pointer">
                                                {{ __('common.delete') }}
                                            </x-admin::modal.trigger>
                                        @endcan
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-6 py-8 text-center text-sm text-slate-400">
                                        {{ __('common.no_data') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div>
            {{ $tlds->links('admin::layouts.partials.pagination') }}
        </div>
        @can('tlds.delete')
            @foreach ($tlds as $tld)
                <x-admin::modal.content modal="deleteModal-{{ $tld->id }}" variant="danger" size="xl" position="centered"
                    title="{{ __('common.delete_modal_title') }}"
                    description="{{ __('common.delete_modal_description', ['item' => $tld->tld]) }}">
                    <form action="{{ route('admin.tlds.destroy', ['tld' => $tld->id]) }}" method="POST" novalidate>
                        @csrf
                        @method('DELETE')
                        <div class="flex justify-end gap-2 mt-4">
                            <x-admin::modal.trigger type="button" variant="close"
                                class="bg-billmora-neutral-50 border-2 border-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 text-billmora-primary-500 hover:text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
                                {{ __('common.cancel') }}
                            </x-admin::modal.trigger>
                            <button type="submit"
                                class="bg-red-500 border-2 border-red-500 hover:bg-red-600 px-3 py-2 text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
                                {{ __('common.delete') }}
                            </button>
                        </div>
                    </form>
                </x-admin::modal.content>
            @endforeach
        @endcan
    </div>
@endsection