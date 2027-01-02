@extends('admin::layouts.app')

@section('title', __('admin/update.title'))

@section('body')
    <div class="grid gap-5">
        {{-- Header --}}
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <h2 class="text-2xl font-bold text-slate-600">{{ __('admin/update.title') }}</h2>
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                <form action="{{ route('admin.update.check') }}" method="POST" class="m-0" novalidate>
                    @csrf
                    <button type="submit"
                        class="inline-flex items-center justify-center gap-1.5 w-full sm:w-auto bg-billmora-neutral-50 border-2 border-billmora-neutral-200 hover:bg-billmora-neutral-100 px-3 py-2 text-slate-700 font-semibold text-sm rounded-lg transition-colors duration-150 cursor-pointer">
                        <x-lucide-refresh-cw class="w-4 h-4" />
                        {{ __('admin/update.actions.check') }}
                    </button>
                </form>
                @if($selfUpdateEnabled && $isUpdateAvailable && $release)
                    @can('update.execute')
                        <button type="button" id="updateBtn"
                            x-data
                            x-on:click="$store.modal.open = 'updateConfirmationModal'"
                            @if(!$allRequirementsMet) disabled @endif
                            class="inline-flex items-center justify-center gap-1.5 w-full sm:w-auto bg-billmora-primary-500 hover:bg-billmora-primary-600 disabled:opacity-50 disabled:cursor-not-allowed px-4 py-2 text-white font-semibold text-sm rounded-lg transition-colors duration-150 cursor-pointer">
                            <x-lucide-download class="w-4 h-4" />
                            {{ __('admin/update.actions.update', ['version' => $release['tag_name']]) }}
                        </button>
                    @endcan
                @endif
            </div>
        </div>

        {{-- Version Comparison Card --}}
        <div class="bg-white rounded-2xl p-5 border-2 border-billmora-neutral-100">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <div class="p-3 rounded-full bg-emerald-100 text-emerald-600 shrink-0">
                        <x-lucide-git-branch class="w-5 h-5" />
                    </div>
                    <div class="flex flex-wrap items-center gap-6 sm:gap-10">
                        <div class="flex flex-col">
                            <span class="text-xs font-semibold text-slate-400 uppercase">{{ __('admin/update.version.current') }}</span>
                            <span class="text-xl font-bold text-slate-700">{{ $currentVersion }}</span>
                        </div>
                        <div class="flex flex-col">
                            <span class="text-xs font-semibold text-slate-400 uppercase">{{ __('admin/update.version.latest') }}</span>
                            <span class="text-xl font-bold {{ $release ? 'text-billmora-primary-500' : 'text-slate-400' }}">
                                {{ $release['tag_name'] ?? 'N/A' }}
                            </span>
                        </div>
                    </div>
                </div>
                @if($isUpdateAvailable)
                    <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-blue-100 text-blue-600 self-start sm:self-center shrink-0">
                        {{ __('admin/update.version.update_available') }}
                    </span>
                @elseif($release)
                    <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-green-100 text-green-600 self-start sm:self-center shrink-0">
                        {{ __('admin/update.version.up_to_date') }}
                    </span>
                @else
                    <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-billmora-neutral-100 text-slate-600 self-start sm:self-center shrink-0">
                        {{ __('admin/update.version.unknown') }}
                    </span>
                @endif
            </div>
        </div>

        @if(!$selfUpdateEnabled)
            <x-admin::alert variant="primary" title="{{ __('admin/update.docker.title') }}">
                <p class="text-sm">{{ __('admin/update.docker.description') }}</p>
                <code class="mt-1 inline-block px-2.5 py-1 text-xs font-mono bg-white/80 border border-violet-200 rounded-md text-slate-700">{{ __('admin/update.docker.command') }}</code>
            </x-admin::alert>
        @endif

        {{-- Requirements Card (Compact 2-Column Original Style) --}}
        <div class="bg-white rounded-2xl p-5 border-2 border-billmora-neutral-100 grid gap-4">
            <div class="flex items-start sm:items-center gap-3">
                <div class="p-2.5 rounded-full bg-blue-100 text-blue-500 shrink-0">
                    <x-lucide-shield class="w-5 h-5" />
                </div>
                <div>
                    <h3 class="text-base font-bold text-slate-700">{{ __('admin/update.requirements.title') }}</h3>
                    <p class="text-sm text-slate-500">{{ __('admin/update.requirements.description') }}</p>
                </div>
            </div>

            <div class="grid grid-cols-1 xl:grid-cols-2 gap-3">
                @foreach($requirements as $requirement)
                    <div class="flex items-center justify-between gap-3 p-3.5 rounded-xl border-2 border-billmora-neutral-100 bg-billmora-neutral-50/60">
                        <div class="flex items-center gap-3 min-w-0">
                            @if($requirement['satisfied'])
                                <div class="p-1.5 rounded-full bg-green-100 text-green-600 shrink-0">
                                    <x-lucide-check class="w-4 h-4" />
                                </div>
                            @else
                                <div class="p-1.5 rounded-full bg-red-100 text-red-600 shrink-0">
                                    <x-lucide-x class="w-4 h-4" />
                                </div>
                            @endif

                            <div class="flex flex-col min-w-0">
                                <span class="text-sm font-bold text-slate-700 truncate">{{ $requirement['label'] }}</span>
                                <div class="mt-1 flex flex-wrap gap-1.5">
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 text-xs bg-white border border-billmora-neutral-100 rounded-md">
                                        <span class="text-slate-500">{{ __('admin/update.requirements.required') }}:</span>
                                        <span class="font-bold text-slate-700">{{ $requirement['required'] }}</span>
                                    </span>
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 text-xs bg-white border border-billmora-neutral-100 rounded-md">
                                        <span class="text-slate-500">{{ __('admin/update.requirements.current') }}:</span>
                                        <span class="font-bold {{ $requirement['satisfied'] ? 'text-green-600' : 'text-red-600' }}">{{ $requirement['current'] }}</span>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <span class="inline-flex items-center justify-center px-2.5 py-1 rounded-full text-xs font-bold shrink-0 {{ $requirement['satisfied'] ? 'bg-green-100 text-green-600' : 'bg-red-100 text-red-600' }}">
                            {{ $requirement['satisfied'] ? __('admin/update.requirements.passed') : __('admin/update.requirements.failed') }}
                        </span>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- Release Notes & Warning --}}
        @if($isUpdateAvailable && $release)
            <x-admin::alert variant="warning" title="{{ __('admin/update.warning.title') }}">
                <p class="text-sm">{{ __('admin/update.warning.backup') }}</p>
            </x-admin::alert>

            <div class="bg-white rounded-2xl border-2 border-billmora-neutral-100 overflow-hidden" x-data="{ open: false }">
                <div class="flex items-center justify-between gap-3 px-5 py-3.5">
                    <button type="button" x-on:click="open = !open"
                        class="flex items-center gap-2 min-w-0 text-left cursor-pointer group">
                        <x-lucide-chevron-right class="w-4 h-4 text-slate-400 shrink-0 transition-transform duration-150" x-bind:class="open ? 'rotate-90' : ''" />
                        <span class="text-sm font-bold text-slate-700 group-hover:text-billmora-primary-500 transition-colors truncate">
                            {{ __('admin/update.release.title', ['version' => $release['tag_name']]) }}
                        </span>
                        @if($release['published_at'])
                            <span class="text-xs text-slate-400 shrink-0 hidden sm:inline">
                                {{ \Carbon\Carbon::parse($release['published_at'])->format('M d, Y') }}
                            </span>
                        @endif
                    </button>
                    @if($release['html_url'])
                        <a href="{{ $release['html_url'] }}" target="_blank" rel="noopener noreferrer"
                            class="inline-flex items-center gap-1 text-sm font-semibold text-billmora-primary-500 hover:underline shrink-0">
                            <x-lucide-external-link class="w-4 h-4" />
                            {{ __('admin/update.release.view_github') }}
                        </a>
                    @endif
                </div>
                <div x-show="open" x-cloak class="border-t-2 border-billmora-neutral-100 bg-billmora-neutral-50 p-4 sm:p-5 overflow-x-auto break-words">
                    <div class="text-sm text-slate-600 leading-relaxed [&_p]:mb-3 [&_p:last-child]:mb-0 [&_ul]:list-disc [&_ul]:pl-5 [&_ul]:mb-3 [&_li]:mb-1 [&_h1]:font-bold [&_h1]:text-slate-700 [&_h1]:text-base [&_h1]:mb-2 [&_h1]:mt-3 [&_h1:first-child]:mt-0 [&_h2]:font-bold [&_h2]:text-slate-700 [&_h2]:text-sm [&_h2]:mb-2 [&_h2]:mt-3 [&_h2:first-child]:mt-0 [&_h3]:font-bold [&_h3]:text-slate-700 [&_h3]:mb-2 [&_h3]:mt-3 [&_h3:first-child]:mt-0 [&_a]:text-billmora-primary-500 [&_a]:underline hover:[&_a]:text-billmora-primary-600 [&_code]:bg-billmora-neutral-100 [&_code]:px-1.5 [&_code]:py-0.5 [&_code]:rounded-md [&_code]:text-xs [&_code]:font-mono [&_strong]:font-bold [&_strong]:text-slate-700">
                        @if($release['body'])
                            {!! Str::markdown($release['body'], ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
                        @else
                            <p class="text-slate-400 italic">{{ __('admin/update.release.no_notes') }}</p>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </div>

    {{-- Confirmation Modal --}}
    @if($selfUpdateEnabled && $isUpdateAvailable && $release)
        <x-admin::modal.content
            modal="updateConfirmationModal"
            size="lg"
            variant="warning"
            position="simple"
            title="{{ __('admin/update.actions.confirm_title') }}"
            description="{{ __('admin/update.actions.confirm_message', ['version' => $release['tag_name']]) }}">

            <div class="flex flex-col-reverse sm:flex-row gap-3 sm:justify-end mt-4">
                <button type="button" x-on:click="$store.modal.close()"
                    class="px-5 py-2.5 rounded-xl font-semibold text-sm text-slate-600 bg-billmora-neutral-100 hover:bg-billmora-neutral-200 transition-colors text-center w-full sm:w-auto cursor-pointer">
                    {{ __('admin/update.actions.cancel_button') }}
                </button>
                <form action="{{ route('admin.update.execute') }}" method="POST" class="w-full sm:w-auto m-0" novalidate>
                    @csrf
                    <button type="submit"
                        class="flex items-center gap-2 px-5 py-2.5 rounded-xl font-semibold text-sm text-white bg-billmora-primary-500 hover:bg-billmora-primary-600 transition-colors w-full sm:w-auto justify-center cursor-pointer">
                        <x-lucide-zap class="w-4 h-4" />
                        {{ __('admin/update.actions.confirm_button') }}
                    </button>
                </form>
            </div>
        </x-admin::modal.content>
    @endif
@endsection
