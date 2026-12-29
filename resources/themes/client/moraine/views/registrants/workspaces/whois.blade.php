@extends('client::registrants.show')

@section('workspaces')
    <div class="flex flex-col gap-5">
        <div class="bg-white border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
            <div class="bg-billmora-neutral-50 px-6 py-4 border-b-2 border-billmora-neutral-100">
                <h2 class="flex gap-2 items-center font-semibold text-slate-600">
                    <x-lucide-search class="w-auto h-5" />
                    {{ __('client/registrants.whois_label') }}
                </h2>
            </div>
            <ul class="grid gap-4 p-6">
                <li class="grid grid-cols-1 md:grid-cols-2 text-start items-start gap-2">
                    <span class="text-slate-500 font-semibold">{{ __('client/registrants.domain_label') }}</span>
                    <span class="text-slate-700 font-semibold break-all">{{ $registrant->domain }}</span>
                </li>
                <hr class="border-t-2 border-billmora-neutral-100">
                <li class="grid grid-cols-1 md:grid-cols-2 text-start items-start gap-2">
                    <span class="text-slate-500 font-semibold">{{ __('client/registrants.whois.status_label') }}</span>
                    <div class="flex flex-wrap gap-2">
                        @forelse ($whois['status'] ?? [] as $status)
                            <span class="px-2.5 py-0.5 rounded-full text-xs bg-billmora-neutral-100 text-slate-700 font-semibold">{{ $status }}</span>
                        @empty
                            <span class="text-slate-600 font-semibold">-</span>
                        @endforelse
                    </div>
                </li>
                @if (!empty($whois['dnssec']))
                    <hr class="border-t-2 border-billmora-neutral-100">
                    <li class="grid grid-cols-1 md:grid-cols-2 text-start items-start gap-2">
                        <span class="text-slate-500 font-semibold">{{ __('client/registrants.whois.dnssec_label') }}</span>
                        <span class="text-slate-600 font-semibold">{{ $whois['dnssec'] }}</span>
                    </li>
                @endif
                <hr class="border-t-2 border-billmora-neutral-100">
                <li class="grid grid-cols-1 md:grid-cols-2 text-start items-start gap-2">
                    <span class="text-slate-500 font-semibold">{{ __('client/registrants.whois.created_at_label') }}</span>
                    <span class="text-slate-600 font-semibold">{{ !empty($whois['created_at']) ? $whois['created_at'] : '-' }}</span>
                </li>
                <hr class="border-t-2 border-billmora-neutral-100">
                <li class="grid grid-cols-1 md:grid-cols-2 text-start items-start gap-2">
                    <span class="text-slate-500 font-semibold">{{ __('client/registrants.whois.updated_at_label') }}</span>
                    <span class="text-slate-600 font-semibold">{{ !empty($whois['updated_at']) ? $whois['updated_at'] : '-' }}</span>
                </li>
                <hr class="border-t-2 border-billmora-neutral-100">
                <li class="grid grid-cols-1 md:grid-cols-2 text-start items-start gap-2">
                    <span class="text-slate-500 font-semibold">{{ __('client/registrants.whois.expires_at_label') }}</span>
                    <span class="text-slate-600 font-semibold">{{ !empty($whois['expires_at']) ? $whois['expires_at'] : '-' }}</span>
                </li>
                <hr class="border-t-2 border-billmora-neutral-100">
                <li class="grid grid-cols-1 md:grid-cols-2 text-start items-start gap-2">
                    <span class="text-slate-500 font-semibold">{{ __('client/registrants.whois.nameservers_label') }}</span>
                    <div class="flex flex-col gap-1">
                        @forelse ($whois['nameservers'] ?? [] as $ns)
                            <span class="text-slate-600 font-semibold break-all">{{ $ns }}</span>
                        @empty
                            <span class="text-slate-600 font-semibold">-</span>
                        @endforelse
                    </div>
                </li>
            </ul>
        </div>

        @if (!empty($whois['contacts']))
            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                @foreach ($whois['contacts'] as $role => $contact)
                    <div class="bg-white border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
                        <div class="bg-billmora-neutral-50 px-6 py-4 border-b-2 border-billmora-neutral-100">
                            <h3 class="font-semibold text-slate-600 capitalize">{{ $role }}</h3>
                        </div>
                        <ul class="grid gap-3 p-6 text-sm">
                            @foreach ([
                                'name' => __('client/registrants.whois.contact_name_label'),
                                'organization' => __('client/registrants.whois.contact_organization_label'),
                                'email' => __('client/registrants.whois.contact_email_label'),
                                'phone' => __('client/registrants.whois.contact_phone_label'),
                                'address' => __('client/registrants.whois.contact_address_label'),
                            ] as $field => $label)
                                @if (!empty($contact[$field]))
                                    <li class="grid grid-cols-3 gap-2">
                                        <span class="text-slate-500 font-semibold">{{ $label }}</span>
                                        <span class="col-span-2 text-slate-700 break-words">{{ $contact[$field] }}</span>
                                    </li>
                                @endif
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
@endsection
