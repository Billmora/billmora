@extends('admin::layouts.app')

@section('title', 'Notification Settings - Mail')

@section('body')
<div class="flex flex-col gap-5">
    <x-admin::tabs 
        :tabs="[
            [
                'route' => route('admin.settings.mail.mailer'),
                'icon' => 'lucide-send',
                'label' => __('admin/settings/mail.tabs.mailer'),
            ],
            [
                'route' => route('admin.settings.mail.notification'),
                'icon' => 'lucide-mailbox',
                'label' => __('admin/settings/mail.tabs.notification'),
            ],
        ]" 
        active="{{ request()->url() }}" />
    <div class="flex flex-col gap-4">
        <div class="w-full md:w-100">
            <form action="{{ route('admin.settings.mail.notification') }}" method="GET" class="relative inline-block max-w-150 w-full group" novalidate>
                <div class="absolute top-1/2 -translate-y-1/2 left-2.5 pointer-events-none">
                    <x-lucide-search class="w-5 h-auto text-slate-500 group-focus-within:text-billmora-primary-500" />
                </div>
                <input type="text" name="searchNotificationMail" id="searchNotificationMail" placeholder="{{ __('admin/common.search') }}" value="{{ request('searchNotificationMail') }}" class="w-full px-6 py-3 pl-10 bg-white text-slate-700 placeholder:text-slate-500 border-2 border-billmora-neutral-100 rounded-xl group-focus-within:outline-2 outline-billmora-primary-500">
                <div class="absolute top-1/2 -translate-y-1/2 right-1.5">
                    <button type="submit" class="bg-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-1.5 text-white rounded-lg transition duration-300 cursor-pointer">{{ __('common.submit') }}</button>
                </div>
            </form>
        </div>
        <div class="overflow-x-auto">
            <div class="min-w-full inline-block align-middle">
                <div class="border-2 border-billmora-neutral-100 rounded-2xl overflow-hidden">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-billmora-neutral-100">
                            <tr>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('common.key') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('common.name') }}</th>
                                <th scope="col" class="px-6 py-4 text-start text-xs font-semibold text-slate-500 uppercase">{{ __('common.active') }}</th>
                                <th scope="col" class="px-6 py-4 text-end text-xs font-semibold text-slate-500 uppercase">{{ __('common.action') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y-2 divide-billmora-neutral-100 bg-white">
                            @forelse ($notifications as $notification)
                            <tr>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $notification->key }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ $notification->name }}</td>
                                @if ($notification->is_active)
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ __('common.active') }}</td>
                                @else
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-800">{{ __('common.inactive') }}</td>
                                @endif
                                <td class="px-6 py-4 whitespace-nowrap text-end text-sm font-medium">
                                    @can('settings.mail.update')
                                        <a href="{{ route('admin.settings.mail.notification.edit', $notification->id) }}" class="inline-flex items-center text-sm font-semibold text-billmora-primary-500 hover:text-billmora-primary-600 underline">
                                            {{ __('common.edit') }}
                                        </a>
                                    @endcan
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="4" class="px-6 py-8 text-center text-sm text-slate-400">{{ __('common.no_data') }}</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div>
            {{ $notifications->links('admin::layouts.partials.pagination') }}
        </div>
    </div>
</div>
@endsection
