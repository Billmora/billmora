@extends('admin::layouts.app')

@section('title', 'Service Cancellations')

@section('body')
<div class="flex flex-col gap-5">
    <x-admin::tabs 
        :tabs="[
            [
                'route' => route('admin.services'),
                'icon' => 'lucide-scan-text',
                'label' => __('admin/services.tabs.services'),
            ],
            [
                'route' => route('admin.services.cancellations'),
                'icon' => 'lucide-ban',
                'label' => __('admin/services.tabs.cancellations'),
            ],
        ]" 
        active="{{ request()->url() }}"
    />
    <div class="flex flex-col md:flex-row gap-4 justify-between items-center">
        <div class="w-full md:w-auto flex gap-2 flex-1 max-w-150">
            <form action="{{ route('admin.services.cancellations') }}" method="GET" class="relative inline-block w-full group m-0" novalidate>
                <div class="absolute top-1/2 -translate-y-1/2 left-2.5 pointer-events-none">
                    <x-lucide-search class="w-5 h-auto text-slate-500 group-focus-within:text-billmora-primary-500" />
                </div>
                @foreach(request()->query() as $key => $value)
                    @if(str_starts_with($key, 'filter_') && !is_null($value) && $value !== '')
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endif
                @endforeach
                <input type="text" name="search" id="search" placeholder="{{ __('admin/common.search') }}" value="{{ request('search') }}" class="w-full px-6 py-3 pl-10 bg-white text-slate-700 placeholder:text-slate-500 border-2 border-billmora-neutral-100 rounded-xl group-focus-within:outline-2 outline-billmora-primary-500">
                <div class="absolute top-1/2 -translate-y-1/2 right-1.5">
                    <button type="submit" class="bg-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-1.5 text-white rounded-lg transition duration-300 cursor-pointer">{{ __('common.submit') }}</button>
                </div>
            </form>

            <x-admin::drawer.trigger drawer="cancellationsFilter" type="button" class="relative flex items-center justify-center bg-white border-2 border-billmora-neutral-100 hover:border-billmora-primary-500 text-slate-600 px-3 py-2 rounded-xl transition duration-300 cursor-pointer shrink-0">
                <x-lucide-filter class="w-5 h-auto" />
                @if(collect($filters ?? [])->filter()->isNotEmpty())
                    <span class="absolute top-1.5 right-1.5 w-2.5 h-2.5 bg-red-500 rounded-full border-2 border-white"></span>
                @endif
            </x-admin::drawer.trigger>
        </div>
    </div>

    {{-- Active Filters --}}
    @if(collect($filters ?? [])->filter()->isNotEmpty())
        <div class="flex flex-wrap gap-2 items-center">
            <span class="text-sm text-slate-500 font-medium mr-1">{{ __('common.filter') ?? 'Filters' }}:</span>

            @if(!empty($filters['status']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_status') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('common.status') }}: {{ ucfirst($filters['status']) }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['type']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_type') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('admin/services.cancellation_type_label') }}: {{ ucwords(str_replace('_', ' ', $filters['type'])) }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['created_at_from']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_created_at_from') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('common.created_at') }} ({{ __('common.date_from') ?? 'From' }}): {{ $filters['created_at_from'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['created_at_to']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_created_at_to') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('common.created_at') }} ({{ __('common.date_to') ?? 'To' }}): {{ $filters['created_at_to'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            <a href="{{ request()->url() }}" class="text-sm font-medium text-red-500 hover:text-red-600 ml-2">{{ __('common.clear_all') ?? 'Clear All' }}</a>
        </div>
    @endif
    <div class="overflow-x-auto">
        <div class="min-w-full inline-block align-middle">
            <div class="border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
                <table class="min-w-full divide-y divide-billmora-neutral-100">
                    <thead class="bg-billmora-neutral-100">
                        <tr>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">#</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/services.cancellation_service_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/services.package_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/services.catalog_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/services.user_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/services.cancellation_reason_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('admin/services.cancellation_type_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('common.status') }}</th>
                            <th scope="col" class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">{{ __('common.action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white">
                        @forelse ($cancellations as $cancellation)
                            <tr>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ ($cancellations->firstItem() ?? 1) + $loop->index }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                    <a href="{{ route('admin.services.edit', ['service' => $cancellation->service->id]) }}" class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-hover">{{ $cancellation->service->service_number }}</a>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $cancellation->service->package->name }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $cancellation->service->package->catalog->name }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $cancellation->user->email }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ Str::limit($cancellation->reason, 50) }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ ucwords(str_replace('_', ' ', $cancellation->type)) }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ ucwords($cancellation->status) }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium space-x-2">
                                    @can('services.cancellations.view')
                                        <a href="{{ route('admin.services.cancellations.edit', ['cancellation' => $cancellation->id]) }}" class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-hover">{{ __('common.edit') }}</a>                               
                                    @endcan
                                    @can('services.cancellations.delete')
                                        <x-admin::modal.trigger modal="deleteModal-{{ $cancellation->id }}" variant="open" class="inline-flex items-center text-sm font-semibold text-red-400 hover:text-red-500 cursor-pointer">{{ __('common.delete') }}</x-admin::modal.trigger>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-6 py-8 text-center text-sm text-slate-400">{{ __('common.no_data') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div>
        {{ $cancellations->links('admin::layouts.partials.pagination') }}
    </div>
    @can('services.cancellations.delete')
        @foreach ($cancellations as $cancellation)
            <x-admin::modal.content
                modal="deleteModal-{{ $cancellation->id }}"
                variant="danger"
                size="xl"
                position="centered"
                title="{{ __('common.delete_modal_title') }}"
                description="{{ __('common.delete_modal_description', ['item' => __('admin/services.tabs.cancellations')]) }}">
                <form action="{{ route('admin.services.cancellations.destroy', ['cancellation' => $cancellation->id]) }}" method="POST" novalidate>
                    @csrf
                    @method('DELETE')
                    <div class="flex justify-end gap-2 mt-4">
                        <x-admin::modal.trigger type="button" variant="close" class="bg-billmora-neutral-50 border-2 border-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 text-billmora-primary-500 hover:text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">{{ __('common.cancel') }}</x-admin::modal.trigger>
                        <button type="submit" class="bg-red-500 border-2 border-red-500 hover:bg-red-600 px-3 py-2 text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">{{ __('common.delete') }}</button>
                    </div>
                </form>
            </x-admin::modal.content>
        @endforeach
    @endcan
</div>

<x-admin::drawer.content drawer="cancellationsFilter" title="{{ __('common.filter_title', ['resource' => __('admin/services.tabs.cancellations')]) }}" action="{{ request()->url() }}">
    @if(request()->has('search'))
        <input type="hidden" name="search" value="{{ request('search') }}">
    @endif

    <x-admin::select name="filter_status" label="{{ __('common.status') }}">
        <option value="pending" @selected(request('filter_status') === 'pending')>Pending</option>
        <option value="approved" @selected(request('filter_status') === 'approved')>Approved</option>
        <option value="rejected" @selected(request('filter_status') === 'rejected')>Rejected</option>
    </x-admin::select>

    <x-admin::select name="filter_type" label="{{ __('admin/services.cancellation_type_label') }}">
        <option value="immediate" @selected(request('filter_type') === 'immediate')>Immediate</option>
        <option value="end_of_period" @selected(request('filter_type') === 'end_of_period')>End Of Period</option>
    </x-admin::select>

    <div class="grid grid-cols-2 gap-4">
        <x-admin::input name="filter_created_at_from" type="date"
            label="{{ __('common.created_at') }} ({{ __('common.date_from') }})"
            value="{{ request('filter_created_at_from') }}" />
        <x-admin::input name="filter_created_at_to" type="date"
            label="{{ __('common.created_at') }} ({{ __('common.date_to') }})"
            value="{{ request('filter_created_at_to') }}" />
    </div>
</x-admin::drawer.content>
@endsection