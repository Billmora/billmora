@extends('client::registrants.show')

@section('workspaces')
    <div class="flex flex-col gap-5" x-data="{ editing: null }">
        <div class="bg-white p-8 border-2 border-billmora-neutral-100 rounded-2xl">
            <h2 class="text-xl font-bold text-slate-700 mb-4">{{ __('client/registrants.dns_label') }}</h2>
            <form action="{{ route('client.registrants.dns.store', $registrant->registrant_number) }}" method="POST" class="grid gap-4" novalidate>
                @csrf
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <x-client::input
                        name="name"
                        label="{{ __('client/registrants.dns.name_label') }}"
                        helper="{{ __('client/registrants.dns.name_helper') }}"
                        placeholder="@ or www"
                        value="{{ old('name') }}"
                        required
                    />
                    <x-client::select
                        name="type"
                        label="{{ __('client/registrants.dns.type_label') }}"
                        helper="{{ __('client/registrants.dns.type_helper') }}"
                        required
                    >
                        @foreach ($recordTypes as $type)
                            <option value="{{ $type }}" @selected(old('type', 'A') === $type)>{{ $type }}</option>
                        @endforeach
                    </x-client::select>
                    <x-client::input
                        name="content"
                        label="{{ __('client/registrants.dns.content_label') }}"
                        helper="{{ __('client/registrants.dns.content_helper') }}"
                        placeholder="1.2.3.4"
                        value="{{ old('content') }}"
                        required
                    />
                    <x-client::input
                        name="ttl"
                        type="number"
                        min="60"
                        max="86400"
                        label="{{ __('client/registrants.dns.ttl_label') }}"
                        helper="{{ __('client/registrants.dns.ttl_helper') }}"
                        value="{{ old('ttl', 3600) }}"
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
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/registrants.dns.name_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/registrants.dns.type_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/registrants.dns.content_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('client/registrants.dns.ttl_label') }}</th>
                                <th scope="col" class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">{{ __('common.action') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white">
                            @forelse ($records as $index => $record)
                                <tr x-show="editing !== {{ $index }}">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-slate-800">{{ $record['name'] }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-700">
                                        <span class="px-2.5 py-0.5 rounded-full text-xs bg-billmora-neutral-100 text-slate-700 font-semibold">{{ $record['type'] }}</span>
                                    </td>
                                    <td class="px-6 py-4 text-sm text-slate-600 break-all">{{ $record['content'] }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-600">{{ $record['ttl'] }}</td>
                                    <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium">
                                        <div class="inline-flex items-center gap-3">
                                            <button type="button" @click="editing = {{ $index }}" class="text-billmora-primary-500 hover:text-billmora-primary-600 cursor-pointer">
                                                {{ __('common.edit') }}
                                            </button>
                                            <form action="{{ route('client.registrants.dns.destroy', $registrant->registrant_number) }}" method="POST" class="inline" novalidate>
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="id" value="{{ $record['id'] ?? '' }}">
                                                <input type="hidden" name="name" value="{{ $record['name'] }}">
                                                <input type="hidden" name="type" value="{{ $record['type'] }}">
                                                <input type="hidden" name="content" value="{{ $record['content'] }}">
                                                <button type="submit" class="text-red-500 hover:text-red-600 cursor-pointer">
                                                    {{ __('common.delete') }}
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <tr x-show="editing === {{ $index }}" x-cloak>
                                    <td colspan="5" class="px-6 py-4 bg-white">
                                        <form action="{{ route('client.registrants.dns.update', $registrant->registrant_number) }}" method="POST" class="grid grid-cols-1 md:grid-cols-5 gap-3 items-end" novalidate>
                                            @csrf
                                            @method('PUT')
                                            <input type="hidden" name="id" value="{{ $record['id'] ?? '' }}">
                                            <input type="hidden" name="original_name" value="{{ $record['name'] }}">
                                            <input type="hidden" name="original_type" value="{{ $record['type'] }}">
                                            <input type="hidden" name="original_content" value="{{ $record['content'] }}">
                                            <x-client::input name="name" label="{{ __('client/registrants.dns.name_label') }}" value="{{ $record['name'] }}" required />
                                            <x-client::select name="type" label="{{ __('client/registrants.dns.type_label') }}" required>
                                                @foreach ($recordTypes as $type)
                                                    <option value="{{ $type }}" @selected($record['type'] === $type)>{{ $type }}</option>
                                                @endforeach
                                            </x-client::select>
                                            <x-client::input name="content" label="{{ __('client/registrants.dns.content_label') }}" value="{{ $record['content'] }}" required />
                                            <x-client::input name="ttl" type="number" min="60" max="86400" label="{{ __('client/registrants.dns.ttl_label') }}" value="{{ $record['ttl'] }}" />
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
                                    <td colspan="5" class="px-6 py-8 text-center text-sm text-slate-400">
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
