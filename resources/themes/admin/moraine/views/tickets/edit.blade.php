@extends('admin::layouts.app')

@section('title', "Ticket Edit - {$ticket->ticket_number}")

@section('body')
<form action="{{ route('admin.tickets.update', ['ticket' => $ticket->id]) }}" method="POST"
    class="flex flex-col gap-5"
    novalidate
>
    @csrf
    @method('PUT')
    <div class="flex flex-col gap-4 w-full h-fit bg-white p-8 border-2 border-billmora-neutral-100 rounded-2xl">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <x-admin::singleselect 
                name="ticket_user_id"
                label="{{ __('admin/tickets.ticket_user_label') }}"
                helper="{{ __('admin/tickets.ticket_user_helper') }}"
                :options="$userOptions"
                :selected="(int) old('ticket_user_id', $ticket->user_id)"
                required
            />
            <x-admin::select
                name="ticket_status"
                label="{{ __('admin/tickets.ticket_status_label') }}"
                helper="{{ __('admin/tickets.ticket_status_helper') }}"
                required
            >
                @foreach (['open', 'answered', 'replied', 'closed', 'on_hold', 'in_progress'] as $status)
                    <option value="{{ $status }}" {{ old('ticket_status', $ticket->status) === $status ? 'selected' : '' }}>
                        {{ ucwords(str_replace('_', ' ', $status)) }}
                    </option>
                @endforeach
            </x-admin::select>
            <x-admin::select
                name="ticket_priority"
                label="{{ __('admin/tickets.ticket_priority_label') }}"
                helper="{{ __('admin/tickets.ticket_priority_helper') }}"
                required
            >
                @foreach (['low', 'normal', 'medium', 'high'] as $priority)
                    <option value="{{ $priority }}" {{ old('ticket_priority', $ticket->priority) === $priority ? 'selected' : '' }}>
                        {{ ucwords($priority) }}
                    </option>
                @endforeach
            </x-admin::select>

            <x-admin::select
                name="ticket_department"
                label="{{ __('admin/tickets.ticket_department_label') }}"
                helper="{{ __('admin/tickets.ticket_department_helper') }}"
            >
                @foreach (Billmora::getTicket('ticketing_departments') as $department)
                    <option value="{{ $department }}" {{ old('ticket_department', $ticket->department) === $department ? 'selected' : '' }}>
                        {{ ucwords($department) }}
                    </option>
                @endforeach
            </x-admin::select>
            <x-admin::singleselect 
                name="ticket_assigned_id"
                label="{{ __('admin/tickets.ticket_assigned_label') }}"
                helper="{{ __('admin/tickets.ticket_assigned_helper') }}"
                :options="$assignedOptions"
                :selected="old('ticket_assigned_id', $ticket->assigned_to)"
            />
            @php
                $serviceOptions = $services->map(fn ($s) => [
                    'value' => $s->id,
                    'title' => ($s->service_number ? "{$s->service_number} - " : '') . $s->name,
                    'subtitle' => ucfirst($s->status),
                    'group' => $s->user_id,
                ])->values()->all();
            @endphp
            <x-admin::singleselect
                name="ticket_service_id"
                label="{{ __('admin/tickets.ticket_service_label') }}"
                helper="{{ __('admin/tickets.ticket_service_helper') }}"
                :options="$serviceOptions"
                :selected="old('ticket_service_id', $ticket->service_id)"
                filter-by="ticket_user_id"
                :filter-value="old('ticket_user_id', $ticket->user_id)"
            />
        </div>
    </div>
    <div class="flex gap-4 ml-auto">
        <a href="{{ route('admin.tickets') }}" class="bg-billmora-neutral-50 border-2 border-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 text-billmora-primary-500 hover:text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
            {{ __('common.cancel') }}
        </a>
        <button type="submit" class="bg-billmora-primary-500 hover:bg-billmora-primary-600 px-3 py-2 text-white rounded-lg transition-colors ease-in-out duration-150 cursor-pointer">
            {{ __('common.save') }}
        </button>
    </div>
</form>
@endsection
