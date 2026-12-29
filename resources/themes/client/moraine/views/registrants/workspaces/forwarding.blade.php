@extends('client::registrants.show')

@section('workspaces')
    <div class="flex flex-col gap-5">
        <div class="bg-white p-8 border-2 border-billmora-neutral-100 rounded-2xl">
            <h2 class="text-xl font-bold text-slate-700 mb-4">{{ __('client/registrants.forwarding_label') }}</h2>
            <form action="{{ route('client.registrants.forwarding.store', $registrant->registrant_number) }}" method="POST" class="grid gap-4" novalidate>
                @csrf
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <x-client::input
                        name="from"
                        label="{{ __('client/registrants.forwarding.from_label') }}"
                        helper="{{ __('client/registrants.forwarding.from_helper') }}"
                        placeholder="@ or blog"
                        value="{{ old('from', '@') }}"
                        required
                    />
                    <x-client::input
                        name="to"
                        type="url"
                        label="{{ __('client/registrants.forwarding.to_label') }}"
                        helper="{{ __('client/registrants.forwarding.to_helper') }}"
                        placeholder="https://example.net"
                        value="{{ old('to') }}"
                        required
                    />
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="bg-billmora-primary-500 hover:bg-billmora-primary-600 px-6 py-2 text-white font-medium rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
                        {{ __('common.save') }}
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
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/registrants.forwarding.from_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/registrants.forwarding.to_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">{{ __('common.action') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white">
                            @forelse ($forwardings as $forwarding)
                                <tr>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-slate-800">{{ $forwarding['from'] }}</td>
                                    <td class="px-6 py-4 text-sm text-slate-600 break-all">{{ $forwarding['to'] }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium">
                                        <form action="{{ route('client.registrants.forwarding.destroy', [$registrant->registrant_number, $forwarding['id']]) }}" method="POST" class="inline" novalidate>
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="text-red-500 hover:text-red-600 cursor-pointer">
                                                {{ __('common.delete') }}
                                            </button>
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
