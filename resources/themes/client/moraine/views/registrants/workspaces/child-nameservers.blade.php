@extends('client::registrants.show')

@section('workspaces')
    <div class="flex flex-col gap-5" x-data="{ editing: null }">
        <div class="bg-white p-8 border-2 border-billmora-neutral-100 rounded-2xl">
            <h2 class="text-xl font-bold text-slate-700 mb-4">{{ __('client/registrants.child_nameservers_label') }}</h2>
            <form action="{{ route('client.registrants.child-nameservers.store', $registrant->registrant_number) }}" method="POST" class="grid gap-4" novalidate>
                @csrf
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <x-client::input
                        name="hostname"
                        label="{{ __('client/registrants.child_nameservers.hostname_label') }}"
                        helper="{{ __('client/registrants.child_nameservers.hostname_helper') }}"
                        placeholder="ns1"
                        value="{{ old('hostname') }}"
                        required
                    />
                    <x-client::input
                        name="ip_address"
                        label="{{ __('client/registrants.child_nameservers.ip_address_label') }}"
                        helper="{{ __('client/registrants.child_nameservers.ip_address_helper') }}"
                        placeholder="203.0.113.10"
                        value="{{ old('ip_address') }}"
                        required
                    />
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="bg-billmora-primary-500 hover:bg-billmora-primary-600 px-6 py-2 text-white font-medium rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
                        {{ __('common.create') }}
                    </button>
                </div>
            </form>
        </div>

        <div class="overflow-x-auto">
            <div class="min-w-full inline-block align-middle">
                <div class="border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
                    <table class="min-w-full divide-y divide-billmora-neutral-100">
                        <thead class="bg-billmora-neutral-100">
                            <tr>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/registrants.child_nameservers.hostname_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/registrants.child_nameservers.ip_address_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">{{ __('common.action') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white">
                            @forelse ($childNameservers as $index => $host)
                                @php($hostKey = $host['id'] ?? $host['hostname'])
                                <tr x-show="editing !== {{ $index }}">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-slate-800">{{ $host['hostname'] }}.{{ $registrant->domain }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-600">{{ $host['ip_address'] }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium">
                                        <div class="inline-flex items-center gap-3">
                                            <button type="button" @click="editing = {{ $index }}" class="text-billmora-primary-500 hover:text-billmora-primary-600 cursor-pointer">
                                                {{ __('common.edit') }}
                                            </button>
                                            <form action="{{ route('client.registrants.child-nameservers.destroy', [$registrant->registrant_number, $hostKey]) }}" method="POST" class="inline" novalidate>
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="hostname" value="{{ $host['hostname'] }}">
                                                <button type="submit" class="text-red-500 hover:text-red-600 cursor-pointer">
                                                    {{ __('common.delete') }}
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <tr x-show="editing === {{ $index }}" x-cloak>
                                    <td colspan="3" class="px-6 py-4 bg-white">
                                        <form action="{{ route('client.registrants.child-nameservers.update', [$registrant->registrant_number, $hostKey]) }}" method="POST" class="grid grid-cols-1 md:grid-cols-3 gap-3 items-end" novalidate>
                                            @csrf
                                            @method('PUT')
                                            <x-client::input name="hostname" label="{{ __('client/registrants.child_nameservers.hostname_label') }}" value="{{ $host['hostname'] }}" required />
                                            <x-client::input name="ip_address" label="{{ __('client/registrants.child_nameservers.ip_address_label') }}" value="{{ $host['ip_address'] }}" required />
                                            <div class="flex gap-2 justify-end pb-1">
                                                <button type="button" @click="editing = null" class="px-3 py-2 text-sm rounded-lg border-2 border-billmora-neutral-200 text-slate-600 hover:bg-billmora-neutral-100 cursor-pointer">
                                                    {{ __('common.cancel') }}
                                                </button>
                                                <button type="submit" class="px-4 py-2 text-sm rounded-lg bg-billmora-primary-500 hover:bg-billmora-primary-600 text-white cursor-pointer">
                                                    {{ __('common.save') }}
                                                </button>
                                            </div>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="px-6 py-8 text-center text-sm text-slate-400">
                                        {{ __('common.no_data') }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
