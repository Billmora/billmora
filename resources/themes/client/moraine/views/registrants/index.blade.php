@extends('client::layouts.app')

@section('title', 'Registered Domains')

@section('body')
<div class="flex flex-col gap-4">
    <div class="flex flex-col md:flex-row gap-3 justify-between items-center">
        <div class="w-full flex gap-2 flex-1 max-w-150">
            <form action="{{ route('client.registrants') }}" method="GET" class="relative inline-block w-full group m-0" novalidate>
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

            <x-client::drawer.trigger drawer="registrantsFilter" type="button" class="relative flex items-center justify-center bg-white border-2 border-billmora-neutral-100 hover:border-billmora-primary-500 text-slate-600 px-3 py-2 rounded-xl transition duration-300 cursor-pointer shrink-0">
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
                    {{ __('common.status') }}: {{ ucwords(str_replace('_', ' ', $filters['status'])) }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['registration_type']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_registration_type') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    Type: {{ ucfirst($filters['registration_type']) }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['date_from']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_date_from') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('client/registrants.registration_date_label') }} ({{ __('common.date_from') }}): {{ $filters['date_from'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['date_to']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_date_to') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('client/registrants.registration_date_label') }} ({{ __('common.date_to') }}): {{ $filters['date_to'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['expires_from']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_expires_from') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('client/registrants.expires_label') }} ({{ __('common.date_from') }}): {{ $filters['expires_from'] }}
                    <x-lucide-x class="w-3.5 h-3.5" />
                </a>
            @endif

            @if(!empty($filters['expires_to']))
                <a href="{{ request()->fullUrlWithoutQuery('filter_expires_to') }}" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-billmora-neutral-100 text-sm font-medium text-slate-700 hover:bg-billmora-neutral-200 transition-colors">
                    {{ __('client/registrants.expires_label') }} ({{ __('common.date_to') }}): {{ $filters['expires_to'] }}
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
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                {{ __('client/registrants.registrant_number_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                {{ __('client/registrants.domain_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                {{ __('client/registrants.registration_date_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                {{ __('client/registrants.expires_label') }}</th>
                            <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">
                                {{ __('common.status') }}</th>
                            <th scope="col" class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">
                                {{ __('common.action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white">
                        @forelse ($registrants as $registrant)
                            <tr>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                    <a href="{{ route('client.registrants.show', ['registrant' => $registrant->registrant_number]) }}"
                                        class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-600">{{ $registrant->registrant_number }}</a>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $registrant->domain }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                    {{ $registrant->registered_at?->format(Billmora::getGeneral('company_date_format')) }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">
                                    {{ $registrant->expires_at?->format(Billmora::getGeneral('company_date_format')) }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $registrant->status }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium space-x-2">
                                    <a href="{{ route('client.registrants.show', ['registrant' => $registrant->registrant_number]) }}"
                                        class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-600">{{ __('common.manage') }}</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-8 text-center text-sm text-slate-400">{{ __('common.no_data') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div>
        {{ $registrants->links('client::layouts.partials.pagination') }}
    </div>
</div>

<x-client::drawer.content drawer="registrantsFilter" title="{{ __('common.filter_title', ['resource' => __('client/navigation.domains')]) }}" action="{{ request()->url() }}">
    @if(request()->filled('search'))
        <input type="hidden" name="search" value="{{ request('search') }}">
    @endif

    <x-client::select name="filter_status" label="{{ __('common.status') }}">
        <option value="pending" @selected(request('filter_status') === 'pending')>Pending</option>
        <option value="active" @selected(request('filter_status') === 'active')>Active</option>
        <option value="expired" @selected(request('filter_status') === 'expired')>Expired</option>
        <option value="suspended" @selected(request('filter_status') === 'suspended')>Suspended</option>
        <option value="pending_transfer" @selected(request('filter_status') === 'pending_transfer')>Pending Transfer</option>
        <option value="transferred_away" @selected(request('filter_status') === 'transferred_away')>Transferred Away</option>
        <option value="cancelled" @selected(request('filter_status') === 'cancelled')>Cancelled</option>
        <option value="redemption" @selected(request('filter_status') === 'redemption')>Redemption</option>
        <option value="terminated" @selected(request('filter_status') === 'terminated')>Terminated</option>
    </x-client::select>

    <x-client::select name="filter_registration_type" label="Type">
        <option value="register" @selected(request('filter_registration_type') === 'register')>Register</option>
        <option value="transfer" @selected(request('filter_registration_type') === 'transfer')>Transfer</option>
    </x-client::select>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <x-client::input name="filter_date_from" type="date"
            label="{{ __('client/registrants.registration_date_label') }} ({{ __('common.date_from') }})"
            value="{{ request('filter_date_from') }}" />
        <x-client::input name="filter_date_to" type="date"
            label="{{ __('client/registrants.registration_date_label') }} ({{ __('common.date_to') }})"
            value="{{ request('filter_date_to') }}" />
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <x-client::input name="filter_expires_from" type="date"
            label="{{ __('client/registrants.expires_label') }} ({{ __('common.date_from') }})"
            value="{{ request('filter_expires_from') }}" />
        <x-client::input name="filter_expires_to" type="date"
            label="{{ __('client/registrants.expires_label') }} ({{ __('common.date_to') }})"
            value="{{ request('filter_expires_to') }}" />
    </div>
</x-client::drawer.content>
@endsection
