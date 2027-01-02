<?php

namespace App\Http\Controllers\Admin;

use App\Facades\Audit;
use App\Http\Controllers\Controller;
use App\Services\UpdateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class UpdateController extends Controller
{
    /**
     * Applies permission-based middleware for accessing the update system.
     * 
     * @return void
     */
    public function __construct()
    {
        $this->middleware('permission:update.view')->only(['index', 'check']);

        // progress(), status(), and dismiss() require execute permission as they expose/manage update state
        $this->middleware('permission:update.execute')->only(['execute', 'progress', 'status', 'dismiss']);
    }

    /**
     * Display the system update page (shows live progress view when an update is active or recently finished).
     *
     * @param \App\Services\UpdateService $updateService
     * @return \Illuminate\View\View
     */
    public function index(UpdateService $updateService)
    {
        $status = UpdateService::readStatus();

        if (in_array($status['state'] ?? 'idle', ['running', 'completed', 'failed', 'stale'], true)
            && Auth::user()?->can('update.execute')) {
            return view('admin::update.progress', [
                'initialStatus' => $status,
                'initialLogs' => UpdateService::readLogs(),
            ]);
        }

        $release = $updateService->getLatestRelease();
        $currentVersion = $updateService->getCurrentVersion();
        $isUpdateAvailable = $updateService->isUpdateAvailable();
        $selfUpdateEnabled = $updateService->isSelfUpdateEnabled();
        $requirements = $updateService->checkRequirements();
        $allRequirementsMet = collect($requirements)->every(fn ($r) => $r['satisfied']);

        return view('admin::update.index', compact(
            'release',
            'currentVersion',
            'isUpdateAvailable',
            'selfUpdateEnabled',
            'requirements',
            'allRequirementsMet',
        ));
    }

    /**
     * Force a fresh check for updates, bypassing the cache.
     *
     * @param \App\Services\UpdateService $updateService
     * @return \Illuminate\Http\RedirectResponse
     */
    public function check(UpdateService $updateService)
    {
        $updateService->getLatestRelease(fresh: true);

        return redirect()->route('admin.update')
            ->with('success', __('admin/update.check_complete'));
    }

    /**
     * Start the update process by spawning a background artisan command,
     * then redirect to the progress page.
     *
     * @param Request       $request
     * @param UpdateService $updateService
     * @return \Illuminate\Http\RedirectResponse
     */
    public function execute(Request $request, UpdateService $updateService)
    {
        if (!$updateService->isSelfUpdateEnabled()) {
            return redirect()->route('admin.update')
                ->with('error', __('admin/update.docker.disabled_error'));
        }

        // Prevent duplicate execution if already running (atomic lock + status check)
        $status = UpdateService::readStatus();
        if ($status['state'] === 'running') {
            return redirect()->route('admin.update');
        }

        // Validate requirements and update availability
        $requirements = $updateService->checkRequirements();
        $allRequirementsMet = collect($requirements)->every(fn ($r) => $r['satisfied']);

        if (!$allRequirementsMet) {
            return redirect()->route('admin.update')
                ->with('error', __('admin/update.requirements_not_met'));
        }

        if (!$updateService->isUpdateAvailable()) {
            return redirect()->route('admin.update')
                ->with('error', __('admin/update.no_update'));
        }

        $release = $updateService->getLatestRelease();
        $targetVersion = isset($release['tag_name']) ? ltrim($release['tag_name'], 'vV') : null;

        // Pre-mark status as running BEFORE spawning to eliminate the double-click race window
        $updateService->writeStatus('running', $targetVersion);

        Audit::system(Auth::id(), 'system.update.started', [
            'from_version' => $updateService->getCurrentVersion(),
            'to_version' => $release['tag_name'] ?? 'unknown',
        ]);

        // Spawn the artisan command as a truly detached background process
        if (!$this->spawnUpdateProcess($updateService, dryRun: false)) {
            $updateService->writeStatus('failed', $targetVersion);

            return redirect()->route('admin.update')
                ->with('error', __('admin/update.spawn_failed'));
        }

        return redirect()->route('admin.update');
    }

    /**
     * Redirect legacy progress URL to the unified system update page.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function progress()
    {
        return redirect()->route('admin.update');
    }

    /**
     * Clear a finished, failed, or stale update state and return to the update overview.
     *
     * @param  \App\Services\UpdateService  $updateService
     * @return \Illuminate\Http\RedirectResponse
     */
    public function dismiss(UpdateService $updateService)
    {
        $status = UpdateService::readStatus();

        if (($status['state'] ?? 'idle') === 'running') {
            return redirect()->route('admin.update');
        }

        $updateService->cleanupUpdateState();

        return redirect()->route('admin.update');
    }

    /**
     * Return the current update status and logs as JSON (for AJAX polling).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function status(UpdateService $updateService)
    {
        $status = UpdateService::readStatus();
        $logs = UpdateService::readLogs();

        // Auto-cleanup: remove progress/status files after 1 hour in a terminal state
        // so the progress page starts fresh on the next update cycle.
        if (in_array($status['state'], ['completed', 'failed', 'idle']) && isset($status['updated_at'])) {
            $finishedAt = \Carbon\Carbon::parse($status['updated_at']);
            if ($finishedAt->diffInHours(now()) >= 1) {
                $updateService->cleanupUpdateState();
            }
        }

        return response()->json([
            'status' => $status,
            'logs' => $logs,
        ]);
    }

    /**
     * Spawn the update artisan command as a truly detached background process
     * using proc_open, which properly detaches on both Windows and Unix.
     *
     * Unlike Symfony\Process::start(), proc_open with NUL/dev-null descriptors
     * ensures the child process is not terminated when the HTTP connection closes.
     *
     * @param bool $dryRun
     * @return void
     */
    private function spawnUpdateProcess(UpdateService $updateService, bool $dryRun): bool
    {
        if (!$updateService->isProcOpenAvailable()) {
            Log::channel('single')->error('[SystemUpdate] proc_open is unavailable or disabled');
            return false;
        }

        $phpBinary = $updateService->findPhpBinary() ?: 'php';
        $artisan = base_path('artisan');

        $command = [$phpBinary, $artisan, 'billmora:update:execute'];

        if ($dryRun) {
            $command[] = '--dry-run';
        }

        $isWindows = PHP_OS_FAMILY === 'Windows';
        $null = $isWindows ? 'NUL' : '/dev/null';

        // Redirect all stdio to null so the process is fully detached
        $descriptors = [
            0 => ['file', $null, 'r'],   // stdin
            1 => ['file', $null, 'w'],   // stdout
            2 => ['file', $null, 'w'],   // stderr
        ];

        $commandString = implode(' ', array_map('escapeshellarg', $command));

        $proc = proc_open($commandString, $descriptors, $pipes, base_path());

        if (is_resource($proc)) {
            Log::channel('single')->info('[SystemUpdate] Detached background process spawned', [
                'command' => $commandString,
            ]);

            // Immediately release — the process continues independently
            proc_close($proc);
            return true;
        }

        Log::channel('single')->error('[SystemUpdate] Failed to spawn background process', [
            'command' => $commandString,
        ]);

        return false;
    }
}
