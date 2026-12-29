@extends('admin::layouts.app')

@section('title', 'Automation Settings - Scheduling')

@section('body')
<form action="{{ route('admin.settings.automation.scheduling.update') }}" method="POST" class="flex flex-col gap-5" novalidate>
    @csrf
    @method('PATCH')
    <x-admin::tabs 
        :tabs="[
            [
                'route' => route('admin.settings.automation.scheduling'),
                'icon' => 'lucide-calendar-check',
                'label' => __('admin/settings/automation.tabs.scheduling'),
            ],
            [
                'route' => route('admin.settings.automation.billing'),
                'icon' => 'lucide-receipt-text',
                'label' => __('admin/settings/automation.tabs.billing'),
            ],
            [
                'route' => route('admin.settings.automation.service'),
                'icon' => 'lucide-scan-text',
                'label' => __('admin/settings/automation.tabs.service'),
            ],
            [
                'route' => route('admin.settings.automation.ticket'),
                'icon' => 'lucide-ticket',
                'label' => __('admin/settings/automation.tabs.ticket'),
            ],
        ]" 
        active="{{ request()->url() }}" />
    <div class="grid grid-cols-1 gap-4 bg-white p-8 border-2 border-billmora-neutral-100 rounded-2xl">
        <x-admin::input 
            name="time_of_day"
            type="time"
            label="{{ __('admin/settings/automation.time_of_day_label') }}"
            helper="{{ __('admin/settings/automation.time_of_day_helper') }}"
            value="{{ old('time_of_day', Billmora::getAutomation('time_of_day')) }}"
            required
        />
        <x-admin::input 
            name="user_inactive_days"
            type="number"
            min="0"
            label="{{ __('admin/settings/automation.user_inactive_days_label') }}"
            helper="{{ __('admin/settings/automation.user_inactive_days_helper') }}"
            value="{{ old('user_inactive_days', Billmora::getAutomation('user_inactive_days')) }}"
            required
        />
        <x-admin::input 
            name="prune_email_history_days"
            type="number"
            min="0"
            label="{{ __('admin/settings/automation.prune_email_history_days_label') }}"
            helper="{{ __('admin/settings/automation.prune_email_history_days_helper') }}"
            value="{{ old('prune_email_history_days', Billmora::getAutomation('prune_email_history_days')) }}"
            required
        />
        <x-admin::input 
            name="prune_user_activity_days"
            type="number"
            min="0"
            label="{{ __('admin/settings/automation.prune_user_activity_days_label') }}"
            helper="{{ __('admin/settings/automation.prune_user_activity_days_helper') }}"
            value="{{ old('prune_user_activity_days', Billmora::getAutomation('prune_user_activity_days')) }}"
            required
        />
        <x-admin::input 
            name="prune_system_logs_days"
            type="number"
            min="0"
            label="{{ __('admin/settings/automation.prune_system_logs_days_label') }}"
            helper="{{ __('admin/settings/automation.prune_system_logs_days_helper') }}"
            value="{{ old('prune_system_logs_days', Billmora::getAutomation('prune_system_logs_days')) }}"
            required
        />
    </div>
    @can('settings.automation.update')
        <button type="submit" class="bg-billmora-primary-500 hover:bg-billmora-primary-600 ml-auto px-3 py-2 text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
            {{ __('common.save') }}
        </button>
    @endcan
</form>
@endsection
