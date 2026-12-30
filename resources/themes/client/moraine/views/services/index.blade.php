@extends('client::layouts.app')

@section('title', 'Services')

@section('body')
<div class="flex flex-col gap-4">
    <div class="flex flex-col md:flex-row gap-3 justify-between items-center">
        <div class="w-full flex gap-2 flex-1 max-w-150">
            <form action="{{ route('client.services') }}" method="GET" class="relative inline-block w-full group m-0" novalidate>
                <div class="absolute top-1/2 -translate-y-1/2 left-2.5 pointer-events-none">
                    <x-lucide-search class="w-5 h-auto text-slate-500 group-focus-within:text-billmora-primary-500" />
                </div>
                @foreach(request()->query() as $key => $value)
                    @if(str_starts_with($key, 'filter_') && !is_null($value) && $value !== '')
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endif
                @endforeach
                <input type="text" name="search" id="search" placeholder="{{ __('common.search') }}..." value="{{ request('search') }}" class="w-full px-6 py-3 pl-10 pr-24 bg-white text-slate-700 placeholder:text-slate-500 border-2 border-billmora-neutral-100 rounded-xl group-focus-within:outline-2 outline-billmora-primary-500">
                <div class="absolute top-1/2 -translate-y-1/2 right-1.5">
                    <button type="submit" class="bg-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-1.5 text-white rounded-lg transition duration-300 cursor-pointer">{{ __('common.submit') }}</button>
                </div>
            </form>

            <x-client::drawer.trigger drawer="servicesFilter" type="button" class="relative flex items-center justify-center bg-white border-2 border-billmora-neutral-100 hover:border-billmora-primary-500 text-slate-600 px-3 py-2 rounded-xl transition duration-300 cursor-pointer shrink-0">
                <x-lucide-filter class="w-5 h-auto" />
                @if(collect($filters ?? [])->filter()->isNotEmpty())
                    <span class="absolute top-1.5 right-1.5 w-2.5 h-2.5 bg-red-500 rounded-full border-2 border-white"></span>
                @endif
            </x-client::drawer.trigger>
        </div>
    </div>

    @if(collect($filters ?? [])->filter()->isNotEmpty())
        <div class="flex flex-wrap gap-2 items-center">
            <span class="text-sm text-slate-500 font-medium mr-1">{{ __('common.filter') }}:</span>

            @if(!empty($filters['status']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_status') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('common.status') }}: {{ ucfirst($filters['status']) }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['billing_type']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_billing_type') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('client/services.billing_cycle_label') }}: {{ ucfirst($filters['billing_type']) }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['date_from']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_date_from') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('common.created_at') }} ({{ __('common.date_from') }}): {{ $filters['date_from'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['date_to']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_date_to') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('common.created_at') }} ({{ __('common.date_to') }}): {{ $filters['date_to'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['due_date_from']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_due_date_from') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('client/services.expires_label') }} ({{ __('common.date_from') }}): {{ $filters['due_date_from'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['due_date_to']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_due_date_to') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('client/services.expires_label') }} ({{ __('common.date_to') }}): {{ $filters['due_date_to'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            <a href="{{ request()->url() }}" class="text-sm font-medium text-red-500 hover:text-red-600 ml-2">{{ __('common.clear_all') }}</a>
        </div>
    @endif

    <div class="overflow-x-auto">
        <div class="min-w-full inline-block align-middle">
            <div class="border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
                <table class="min-w-full divide-y divide-billmora-neutral-100">
                    <thead class="bg-billmora-neutral-100">
                        <tr>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/services.service_number_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/services.package_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/services.billing_cycle_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/services.price_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/services.expires_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('common.status') }}</th>
                            <th scope="col" class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">{{ __('common.action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white">
                        @forelse ($services as $service)
                            <tr>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                    <a href="{{ route('client.services.show', ['service' => $service->service_number]) }}" class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-600">{{ $service->service_number }}</a>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $service->name }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $service->cycle_label }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ Currency::format($service->price, $service->currency) }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $service->next_due_date?->format(Billmora::getGeneral('company_date_format')) }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $service->status }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium space-x-2">
                                    <a href="{{ route('client.services.show', ['service' => $service->service_number]) }}" class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-600">{{ __('common.manage') }}</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-6 py-8 text-center text-sm text-slate-400">{{ __('common.no_data') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div>
        {{ $services->links('client::layouts.partials.pagination') }}
    </div>
</div>

<x-client::drawer.content drawer="servicesFilter" title="{{ __('common.filter_title', ['resource' => __('client/navigation.services')]) }}" action="{{ request()->url() }}">
    @if(request()->filled('search'))
        <input type="hidden" name="search" value="{{ request('search') }}">
    @endif

    <x-client::select name="filter_status" label="{{ __('common.status') }}">
        <option value="pending" @selected(request('filter_status') === 'pending')>Pending</option>
        <option value="active" @selected(request('filter_status') === 'active')>Active</option>
        <option value="suspended" @selected(request('filter_status') === 'suspended')>Suspended</option>
        <option value="terminated" @selected(request('filter_status') === 'terminated')>Terminated</option>
        <option value="cancelled" @selected(request('filter_status') === 'cancelled')>Cancelled</option>
    </x-client::select>

    <x-client::select name="filter_billing_type" label="{{ __('client/services.billing_cycle_label') }}">
        <option value="free" @selected(request('filter_billing_type') === 'free')>Free</option>
        <option value="onetime" @selected(request('filter_billing_type') === 'onetime')>One Time</option>
        <option value="recurring" @selected(request('filter_billing_type') === 'recurring')>Recurring</option>
    </x-client::select>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <x-client::input name="filter_date_from" type="date"
            label="{{ __('common.created_at') }} ({{ __('common.date_from') }})"
            value="{{ request('filter_date_from') }}" />
        <x-client::input name="filter_date_to" type="date"
            label="{{ __('common.created_at') }} ({{ __('common.date_to') }})"
            value="{{ request('filter_date_to') }}" />
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <x-client::input name="filter_due_date_from" type="date"
            label="{{ __('client/services.expires_label') }} ({{ __('common.date_from') }})"
            value="{{ request('filter_due_date_from') }}" />
        <x-client::input name="filter_due_date_to" type="date"
            label="{{ __('client/services.expires_label') }} ({{ __('common.date_to') }})"
            value="{{ request('filter_due_date_to') }}" />
    </div>
</x-client::drawer.content>
@endsection
