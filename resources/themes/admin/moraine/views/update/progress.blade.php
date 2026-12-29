@extends('admin::layouts.app')

@section('title', __('admin/update.updating_title'))

@section('body')
    <div
        class="grid gap-5"
        x-data="updateProgress(@js($initialStatus ?? ['state' => 'idle']), @js($initialLogs ?? []))"
        x-init="init()"
    >
        {{-- Header --}}
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <h2 class="text-2xl font-bold text-slate-600">{{ __('admin/update.updating_title') }}</h2>
                <span x-show="state === 'running'" class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold uppercase bg-blue-100 text-blue-600">
                    <span class="w-1.5 h-1.5 rounded-full bg-blue-500 animate-pulse"></span>
                    {{ __('admin/update.progress.running') }}
                </span>
                <span x-show="state === 'completed'" x-cloak class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold uppercase bg-green-100 text-green-600">
                    <span class="w-1.5 h-1.5 rounded-full bg-green-500"></span>
                    {{ __('admin/update.progress.completed') }}
                </span>
                <span x-show="state === 'failed'" x-cloak class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold uppercase bg-red-100 text-red-600">
                    <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span>
                    {{ __('admin/update.progress.failed') }}
                </span>
                <span x-show="state === 'stale'" x-cloak class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold uppercase bg-red-100 text-red-600">
                    <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span>
                    {{ __('admin/update.progress.stale') }}
                </span>
            </div>
            <span x-show="elapsedLabel" x-text="elapsedLabel" class="font-mono text-sm font-semibold text-slate-500"></span>
        </div>

        {{-- Progress & Log Card --}}
        <div class="bg-white rounded-2xl p-5 sm:p-6 border-2 border-billmora-neutral-100 grid gap-4">
            {{-- Progress Bar --}}
            <div class="grid gap-2">
                <div class="flex items-center justify-between text-xs font-semibold text-slate-500">
                    <span x-text="stepLabel"></span>
                    <span x-text="progressPercent + '%'" class="font-mono"></span>
                </div>
                <div class="w-full h-2 rounded-full bg-billmora-neutral-100 overflow-hidden">
                    <div
                        class="h-full rounded-full transition-all duration-300"
                        :class="{
                            'bg-billmora-primary-500': state === 'running',
                            'bg-green-500': state === 'completed',
                            'bg-red-500': state === 'failed' || state === 'stale',
                        }"
                        :style="'width: ' + progressPercent + '%'"
                    ></div>
                </div>
            </div>

            {{-- Log Header --}}
            <div class="flex items-center justify-between gap-3 pt-1">
                <div class="min-w-0">
                    <h3 class="text-sm font-bold text-slate-700">{{ __('admin/update.progress.log_title') }}</h3>
                    <p class="text-xs text-slate-500 truncate">{{ __('admin/update.progress.log_description') }}</p>
                </div>
                <button
                    type="button"
                    x-on:click="copyLogs()"
                    x-show="logs.length > 0"
                    class="inline-flex items-center gap-1.5 shrink-0 px-3 py-1.5 rounded-lg text-xs font-semibold bg-billmora-neutral-50 border-2 border-billmora-neutral-200 hover:bg-billmora-neutral-100 text-slate-700 transition-colors cursor-pointer"
                >
                    <x-lucide-copy class="w-3.5 h-3.5" />
                    <span x-text="copied ? @js(__('admin/update.progress.copied')) : @js(__('admin/update.progress.copy_log'))"></span>
                </button>
            </div>

            {{-- Light Moraine Log Output --}}
            <div
                class="bg-billmora-neutral-50 border-2 border-billmora-neutral-100 rounded-xl p-4 font-mono text-xs sm:text-sm leading-relaxed max-h-96 overflow-y-auto"
                x-ref="logArea"
                x-on:scroll="handleScroll()"
            >
                <template x-if="logs.length === 0">
                    <div class="flex items-center gap-2.5 text-slate-500">
                        <span class="w-1.5 h-1.5 rounded-full bg-blue-500 animate-pulse shrink-0"></span>
                        <span>{{ __('admin/update.progress.waiting') }}</span>
                    </div>
                </template>

                <template x-for="(log, index) in logs" :key="index">
                    <div class="flex items-start gap-2.5 py-1">
                        <span
                            class="w-1.5 h-1.5 rounded-full mt-2 shrink-0"
                            :class="{
                                'bg-green-500': log.status === 'success',
                                'bg-red-500': log.status === 'error',
                                'bg-amber-500': log.status === 'warning',
                                'bg-blue-500 animate-pulse': log.status === 'running',
                            }"
                        ></span>
                        <span class="text-slate-400 shrink-0" x-text="log.time"></span>
                        <span
                            class="break-words"
                            :class="{
                                'text-slate-700': log.status === 'success' || log.status === 'running',
                                'text-red-600 font-semibold': log.status === 'error',
                                'text-amber-700': log.status === 'warning',
                            }"
                            x-text="log.message"
                        ></span>
                    </div>
                </template>
            </div>
        </div>

        {{-- Result Alerts --}}
        <template x-if="state === 'completed'">
            <x-admin::alert variant="success" title="{{ __('admin/update.progress.success_title') }}">
                <p class="text-sm" x-text="@js(__('admin/update.progress.success_message')).replace(':version', version || '')"></p>
            </x-admin::alert>
        </template>

        <template x-if="state === 'failed'">
            <x-admin::alert variant="danger" title="{{ __('admin/update.progress.failed_title') }}">
                <p class="text-sm">{{ __('admin/update.progress.failed_message') }}</p>
            </x-admin::alert>
        </template>

        <template x-if="state === 'stale'">
            <x-admin::alert variant="danger" title="{{ __('admin/update.progress.stale_title') }}">
                <p class="text-sm">{{ __('admin/update.progress.stale_message') }}</p>
            </x-admin::alert>
        </template>

        {{-- Actions --}}
        <div class="flex flex-wrap items-center justify-end gap-3" x-show="state !== 'running'" x-cloak>
            <button
                type="button"
                x-show="state === 'completed'"
                x-on:click="window.location.reload()"
                class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg font-semibold text-sm bg-billmora-neutral-50 border-2 border-billmora-neutral-200 hover:bg-billmora-neutral-100 text-slate-700 transition-colors cursor-pointer"
            >
                <x-lucide-refresh-cw class="w-4 h-4" />
                {{ __('admin/update.progress.reload') }}
            </button>
            <form action="{{ route('admin.update.dismiss') }}" method="POST" class="m-0" novalidate>
                @csrf
                <button
                    type="submit"
                    class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg font-semibold text-sm text-white bg-billmora-primary-500 hover:bg-billmora-primary-600 transition-colors cursor-pointer"
                >
                    {{ __('admin/update.progress.dismiss') }}
                </button>
            </form>
        </div>
    </div>

    <script>
        function updateProgress(initialStatus, initialLogs) {
            return {
                logs: initialLogs || [],
                state: initialStatus?.state || 'idle',
                version: initialStatus?.version || null,
                step: Number(initialStatus?.step || 0),
                totalSteps: Number(initialStatus?.total_steps || {{ \App\Services\UpdateService::TOTAL_STEPS }}),
                startedAt: initialStatus?.started_at ? Date.parse(initialStatus.started_at) : null,
                elapsedSeconds: 0,
                copied: false,
                shouldAutoScroll: true,
                pollInterval: null,
                timerInterval: null,
                baseTitle: @js(__('admin/update.updating_title')),

                get progressPercent() {
                    if (this.state === 'completed') return 100;
                    if (this.totalSteps <= 0) return 0;
                    return Math.min(99, Math.round((this.step / this.totalSteps) * 100));
                },

                get stepLabel() {
                    const current = this.state === 'completed' ? this.totalSteps : this.step;
                    return @js(__('admin/update.progress.step_label'))
                        .replace(':current', String(current))
                        .replace(':total', String(this.totalSteps));
                },

                get elapsedLabel() {
                    if (!this.startedAt) return '';
                    const mins = String(Math.floor(this.elapsedSeconds / 60)).padStart(2, '0');
                    const secs = String(this.elapsedSeconds % 60).padStart(2, '0');
                    return mins + ':' + secs;
                },

                init() {
                    this.updateElapsed();
                    this.updateTitle();
                    this.$nextTick(() => this.scrollToBottom());

                    if (this.state === 'running') {
                        this.pollInterval = setInterval(() => this.fetchStatus(), 1500);
                        this.timerInterval = setInterval(() => this.updateElapsed(), 1000);
                    }
                },

                updateElapsed() {
                    if (!this.startedAt) return;
                    this.elapsedSeconds = Math.max(0, Math.floor((Date.now() - this.startedAt) / 1000));
                },

                updateTitle() {
                    if (this.state === 'running') {
                        document.title = @js(__('admin/update.progress.running')) + ' - ' + this.baseTitle;
                    } else if (this.state === 'completed') {
                        document.title = @js(__('admin/update.progress.completed')) + ' - ' + this.baseTitle;
                    } else if (this.state === 'failed' || this.state === 'stale') {
                        document.title = @js(__('admin/update.progress.failed')) + ' - ' + this.baseTitle;
                    } else {
                        document.title = this.baseTitle;
                    }
                },

                handleScroll() {
                    const el = this.$refs.logArea;
                    if (!el) return;
                    this.shouldAutoScroll = (el.scrollHeight - el.scrollTop - el.clientHeight) < 40;
                },

                scrollToBottom() {
                    const el = this.$refs.logArea;
                    if (el && this.shouldAutoScroll) {
                        el.scrollTop = el.scrollHeight;
                    }
                },

                async copyLogs() {
                    const text = this.logs.map((l) => `[${l.time}] [${l.status.toUpperCase()}] ${l.message}`).join('\n');
                    try {
                        await navigator.clipboard.writeText(text);
                        this.copied = true;
                        setTimeout(() => { this.copied = false; }, 2000);
                    } catch (e) {
                        // Ignore clipboard errors in non-secure contexts
                    }
                },

                async fetchStatus() {
                    try {
                        const response = await fetch('{{ route("admin.update.status") }}');
                        const data = await response.json();

                        this.state = data.status?.state || 'idle';
                        this.version = data.status?.version || this.version;
                        this.step = Number(data.status?.step ?? this.step);
                        this.totalSteps = Number(data.status?.total_steps ?? this.totalSteps);
                        if (data.status?.started_at) {
                            this.startedAt = Date.parse(data.status.started_at);
                        }
                        this.logs = data.logs || [];

                        this.updateTitle();
                        this.$nextTick(() => this.scrollToBottom());

                        if (['completed', 'failed', 'stale', 'idle'].includes(this.state)) {
                            this.updateElapsed();
                            clearInterval(this.pollInterval);
                            clearInterval(this.timerInterval);
                        }
                    } catch (e) {
                        // Silently ignore transient errors during cache/OPcache reloads
                    }
                },
            };
        }
    </script>
@endsection
