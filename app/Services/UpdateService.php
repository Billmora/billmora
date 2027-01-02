<?php

namespace App\Services;

use App\Services\BillmoraService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\PhpExecutableFinder;

class UpdateService
{
    /**
     * GitHub repository identifier.
     */
    protected const GITHUB_REPO = 'billmora/billmora';

    /**
     * GitHub API base URL.
     */
    protected const GITHUB_API = 'https://api.github.com';

    /**
     * Cache key for latest release data.
     */
    protected const CACHE_KEY = 'billmora_latest_release';

    /**
     * Cache TTL for release data (24 hours in seconds).
     */
    protected const CACHE_TTL = 86400;

    /**
     * File path for persisting update logs (survives cache clears).
     */
    public const LOG_FILE = 'update-progress.json';

    /**
     * File path for persisting update status (survives cache clears).
     */
    public const STATUS_FILE = 'update-status.json';

    /**
     * File path for the exclusive update process lock (survives cache clears).
     */
    public const LOCK_FILE = 'update.lock';

    /**
     * Total number of discrete steps in executeUpdate().
     */
    public const TOTAL_STEPS = 9;

    /**
     * Temporary storage path for update files.
     */
    protected string $tempPath;

    /**
     * Directory holding original copies of overwritten files for rollback.
     */
    protected string $backupPath;

    /**
     * Relative paths backed up during the current update run.
     *
     * @var array<int, string>
     */
    protected array $backedUpFiles = [];

    /**
     * Relative paths newly created during the current update run.
     *
     * @var array<int, string>
     */
    protected array $createdFiles = [];

    /**
     * Collected log entries during update process.
     *
     * @var array<int, array{time: string, message: string, status: string}>
     */
    protected array $logs = [];

    /**
     * File handle for the active exclusive lock, if held.
     *
     * @var resource|null
     */
    protected $lockHandle = null;

    public function __construct()
    {
        $this->tempPath = storage_path('app/tmp/update');
        $this->backupPath = $this->tempPath . '/backup';
    }

    /**
     * Fetch the latest release data from GitHub API with caching.
     *
     * @param bool $fresh  Force a fresh fetch, bypassing cache.
     * @return array|null
     */
    public function getLatestRelease(bool $fresh = false): ?array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
            Cache::forget('billmora_latest_version');
        }

        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
            try {
                $response = Http::timeout(10)
                    ->withHeaders(['User-Agent' => 'Billmora-Update-Service'])
                    ->get(self::GITHUB_API . '/repos/' . self::GITHUB_REPO . '/releases/latest');

                if ($response->successful()) {
                    $data = $response->json();
                    $asset = $this->findTarballAsset($data);

                    return [
                        'tag_name' => $data['tag_name'] ?? null,
                        'name' => $data['name'] ?? null,
                        'body' => $data['body'] ?? null,
                        'published_at' => $data['published_at'] ?? null,
                        'html_url' => $data['html_url'] ?? null,
                        'tarball_url' => $asset['url'] ?? ($data['tarball_url'] ?? null),
                        'asset_size' => $asset['size'] ?? null,
                        'asset_sha256' => $asset['sha256'] ?? null,
                    ];
                }

                Log::channel('single')->warning('[SystemUpdate] GitHub release check returned non-success status', [
                    'status' => $response->status(),
                ]);
            } catch (\Throwable $e) {
                Log::channel('single')->warning('[SystemUpdate] Failed to check latest release from GitHub', [
                    'error' => $e->getMessage(),
                ]);
            }
            return null;
        });
    }

    /**
     * Determine if an update is available by comparing versions.
     *
     * @return bool
     */
    public function isUpdateAvailable(): bool
    {
        $release = $this->getLatestRelease();

        if (!$release || !$release['tag_name']) {
            return false;
        }

        $latest = ltrim($release['tag_name'], 'vV');
        $current = config('app.version');

        return version_compare($latest, $current, '>');
    }

    /**
     * Determine whether in-place self-updates are enabled for this deployment.
     *
     * @return bool
     */
    public function isSelfUpdateEnabled(): bool
    {
        return (bool) config('app.self_update_enabled', true);
    }

    /**
     * Get the current application version.
     *
     * @return string
     */
    public function getCurrentVersion(): string
    {
        return config('app.version');
    }

    /**
     * Check system requirements for performing an update.
     *
     * @return array<string, array{label: string, required: string, current: string, satisfied: bool}>
     */
    public function checkRequirements(): array
    {
        $composerBinary = $this->findComposerBinary();
        $freeBytes = @disk_free_space(base_path());
        $diskSatisfied = $freeBytes !== false && $freeBytes >= 104857600;
        $procOpenEnabled = $this->isProcOpenAvailable();

        $writableTargets = [
            base_path(),
            base_path('vendor'),
            base_path('bootstrap/cache'),
            storage_path('app'),
        ];
        $allWritable = collect($writableTargets)
            ->filter(fn ($path) => File::exists($path))
            ->every(fn ($path) => is_writable($path));

        return [
            'php_version' => [
                'label' => __('admin/update.requirements.items.php_version'),
                'required' => '≥ 8.3',
                'current' => PHP_VERSION,
                'satisfied' => version_compare(PHP_VERSION, '8.3.0', '>='),
            ],
            'phar_extension' => [
                'label' => __('admin/update.requirements.items.phar_extension'),
                'required' => __('admin/update.requirements.values.enabled'),
                'current' => class_exists('PharData') ? __('admin/update.requirements.values.enabled') : __('admin/update.requirements.values.disabled'),
                'satisfied' => class_exists('PharData'),
            ],
            'proc_open' => [
                'label' => __('admin/update.requirements.items.proc_open'),
                'required' => __('admin/update.requirements.values.enabled'),
                'current' => $procOpenEnabled ? __('admin/update.requirements.values.enabled') : __('admin/update.requirements.values.disabled'),
                'satisfied' => $procOpenEnabled,
            ],
            'composer' => [
                'label' => __('admin/update.requirements.items.composer'),
                'required' => __('admin/update.requirements.values.available'),
                'current' => $composerBinary ? __('admin/update.requirements.values.available') : __('admin/update.requirements.values.not_found'),
                'satisfied' => (bool) $composerBinary,
            ],
            'disk_space' => [
                'label' => __('admin/update.requirements.items.disk_space'),
                'required' => '≥ 100 MB',
                'current' => $freeBytes !== false ? $this->formatBytes($freeBytes) : 'Unknown',
                'satisfied' => $diskSatisfied,
            ],
            'writable' => [
                'label' => __('admin/update.requirements.items.writable'),
                'required' => __('admin/update.requirements.values.writable'),
                'current' => $allWritable ? __('admin/update.requirements.values.writable') : __('admin/update.requirements.values.read_only'),
                'satisfied' => $allWritable,
            ],
        ];
    }

    /**
     * Check whether proc_open is available and not disabled in php.ini.
     *
     * @return bool
     */
    public function isProcOpenAvailable(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }

        $disabled = array_map(
            fn ($fn) => strtolower(trim($fn)),
            explode(',', (string) ini_get('disable_functions'))
        );

        return !in_array('proc_open', $disabled, true);
    }

    /**
     * Execute the full update process.
     *
     * @param callable|null $onLog  Optional callback to receive log entries in real-time.
     * @return array{success: bool, logs: array, version: string|null}
     */
    public function executeUpdate(?callable $onLog = null, bool $dryRun = false): array
    {
        if (!$dryRun && !$this->isSelfUpdateEnabled()) {
            return ['success' => false, 'logs' => [['time' => now()->format('H:i:s'), 'message' => __('admin/update.docker.disabled_error'), 'status' => 'error']], 'version' => null];
        }

        $release = $this->getLatestRelease();

        if (!$dryRun && (!$release || !$this->isUpdateAvailable())) {
            return ['success' => false, 'logs' => [['time' => now()->format('H:i:s'), 'message' => __('admin/update.steps.no_update'), 'status' => 'error']], 'version' => null];
        }

        $newVersion = $release ? ltrim($release['tag_name'], 'vV') : 'testing';

        set_time_limit(0);
        ignore_user_abort(true);

        $this->backedUpFiles = [];
        $this->createdFiles = [];
        $filesApplied = false;

        try {
            // Step 1: Enable maintenance mode
            $this->writeStatus('running', $newVersion, 1);
            $this->log(__('admin/update.steps.maintenance_enabling'), 'running', $onLog);
            if (!$dryRun) $this->enableMaintenance();
            if ($dryRun) sleep(1);
            $this->log(__('admin/update.steps.maintenance_enabled'), 'success', $onLog);

            // Step 2: Download release archive
            $this->writeStatus('running', $newVersion, 2);
            $this->log(__('admin/update.steps.downloading', ['version' => $newVersion]), 'running', $onLog);
            if (!$dryRun) {
                if (empty($release['tarball_url'])) {
                    throw new \RuntimeException('No downloadable release archive URL found.');
                }
                $archivePath = $this->downloadRelease(
                    $release['tarball_url'],
                    $release['asset_size'] ?? null,
                    $release['asset_sha256'] ?? null
                );
            }
            if ($dryRun) sleep(2);
            $this->log(__('admin/update.steps.download_complete'), 'success', $onLog);

            // Step 3: Extract and overwrite files (with backup for rollback)
            $this->writeStatus('running', $newVersion, 3);
            $this->log(__('admin/update.steps.extracting'), 'running', $onLog);
            if (!$dryRun) {
                $filesApplied = true;
                $this->extractRelease($archivePath);
            }
            if ($dryRun) sleep(1);
            $this->log(__('admin/update.steps.extracted'), 'success', $onLog);

            // Step 4: Run composer install
            $this->writeStatus('running', $newVersion, 4);
            $this->log(__('admin/update.steps.composer_installing'), 'running', $onLog);
            if (!$dryRun) $this->runComposerInstall();
            if ($dryRun) sleep(3);
            $this->log(__('admin/update.steps.composer_installed'), 'success', $onLog);

            // Step 5: Run database migrations
            $this->writeStatus('running', $newVersion, 5);
            $this->log(__('admin/update.steps.migrations_running'), 'running', $onLog);
            if (!$dryRun) $this->runMigrations();
            if ($dryRun) sleep(2);
            $this->log(__('admin/update.steps.migrations_complete'), 'success', $onLog);

            // Step 6: Clear and rebuild cache
            $this->writeStatus('running', $newVersion, 6);
            $this->log(__('admin/update.steps.cache_clearing'), 'running', $onLog);
            if (!$dryRun) $this->clearCache();
            if ($dryRun) sleep(1);
            $this->log(__('admin/update.steps.cache_cleared'), 'success', $onLog);

            $this->log(__('admin/update.steps.optimizing'), 'running', $onLog);
            if (!$dryRun) $this->optimizeApplication();
            if ($dryRun) sleep(1);
            $this->log(__('admin/update.steps.optimized'), 'success', $onLog);

            // Step 7: Restart queue workers
            $this->writeStatus('running', $newVersion, 7);
            $this->log(__('admin/update.steps.queue_restarting'), 'running', $onLog);
            if (!$dryRun) $this->restartQueues();
            if ($dryRun) sleep(1);
            $this->log(__('admin/update.steps.queue_restarted'), 'success', $onLog);

            // Step 8: Disable maintenance mode
            $this->writeStatus('running', $newVersion, 8);
            $this->log(__('admin/update.steps.maintenance_disabling'), 'running', $onLog);
            if (!$dryRun) $this->disableMaintenance();
            if ($dryRun) sleep(1);
            $this->log(__('admin/update.steps.maintenance_disabled'), 'success', $onLog);

            // Step 9: Cleanup
            $this->writeStatus('running', $newVersion, 9);
            $this->log(__('admin/update.steps.cleanup'), 'running', $onLog);
            if (!$dryRun) $this->cleanup();
            if ($dryRun) sleep(1);
            $this->log(__('admin/update.steps.cleanup_complete'), 'success', $onLog);

            // Clear version cache so it reflects the new version
            if (!$dryRun) {
                Cache::forget(self::CACHE_KEY);
                Cache::forget('billmora_latest_version');
            }

            $this->log(__('admin/update.steps.completed', ['version' => $newVersion]), 'success', $onLog);

            return ['success' => true, 'logs' => $this->logs, 'version' => $newVersion];

        } catch (\Throwable $e) {
            $this->log(__('admin/update.steps.error', ['message' => $e->getMessage()]), 'error', $onLog);

            if (!$dryRun) {
                if ($filesApplied && (!empty($this->backedUpFiles) || !empty($this->createdFiles))) {
                    try {
                        $this->log(__('admin/update.steps.rollback_started'), 'warning', $onLog);
                        $this->rollbackFiles();
                        $this->log(__('admin/update.steps.rollback_complete'), 'warning', $onLog);
                    } catch (\Throwable $ex) {
                        Log::channel('single')->error('[SystemUpdate] Rollback failed', [
                            'error' => $ex->getMessage(),
                        ]);
                    }
                }

                // Ensure maintenance mode is disabled on failure
                try {
                    $this->disableMaintenance();
                    $this->log(__('admin/update.steps.maintenance_disabled_after_error'), 'warning', $onLog);
                } catch (\Throwable $ex) {
                    Log::channel('single')->error('[SystemUpdate] Failed to disable maintenance mode after error', [
                        'error' => $ex->getMessage(),
                    ]);
                }

                try {
                    $this->cleanup();
                } catch (\Throwable $ex) {
                    // Ignore
                }
            }

            return ['success' => false, 'logs' => $this->logs, 'version' => null];
        }
    }

    /**
     * Download the release archive from GitHub.
     *
     * @param string   $url   The download URL for the release tarball.
     * @param int|null $expectedSize  Expected file size for validation.
     * @return string  Path to the downloaded archive.
     *
     * @throws \RuntimeException
     */
    protected function downloadRelease(string $url, ?int $expectedSize = null, ?string $expectedSha256 = null): string
    {
        File::ensureDirectoryExists($this->tempPath);

        $archivePath = $this->tempPath . '/billmora-update.tar.gz';

        $response = Http::timeout(120)
            ->withHeaders(['User-Agent' => 'Billmora-Update-Service'])
            ->withOptions(['sink' => $archivePath])
            ->get($url);

        if (!$response->successful()) {
            File::delete($archivePath);
            throw new \RuntimeException('Failed to download the release archive (HTTP ' . $response->status() . ').');
        }

        if (!File::exists($archivePath) || File::size($archivePath) === 0) {
            throw new \RuntimeException('Failed to download the release archive.');
        }

        // Validate file size if expected size is available
        if ($expectedSize && abs(File::size($archivePath) - $expectedSize) > 1024) {
            File::delete($archivePath);
            throw new \RuntimeException('Downloaded file size does not match expected size. File may be corrupted.');
        }

        // Validate SHA-256 digest when provided by GitHub release metadata
        if ($expectedSha256) {
            $actualSha256 = hash_file('sha256', $archivePath);
            if (!hash_equals(strtolower($expectedSha256), strtolower((string) $actualSha256))) {
                File::delete($archivePath);
                throw new \RuntimeException('Downloaded archive failed SHA-256 checksum verification.');
            }
        }

        return $archivePath;
    }

    /**
     * Extract the tar.gz release archive and overwrite existing application files.
     * Existing files are backed up first so they can be restored on failure.
     *
     * @param string $archivePath  Path to the downloaded tar.gz archive.
     * @return void
     *
     * @throws \RuntimeException
     */
    protected function extractRelease(string $archivePath): void
    {
        if (!class_exists('PharData')) {
            throw new \RuntimeException('PharData extension is required to extract .tar.gz archives.');
        }

        $extractPath = $this->tempPath . '/extracted';
        File::ensureDirectoryExists($extractPath);
        File::ensureDirectoryExists($this->backupPath);

        try {
            $phar = new \PharData($archivePath);
            $phar->extractTo($extractPath, null, true);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Failed to extract release archive: ' . $e->getMessage());
        }

        // GitHub tarballs extract into a subdirectory (e.g., "billmora-billmora-abc1234/")
        $dirs = File::directories($extractPath);
        $sourceDir = count($dirs) === 1 ? $dirs[0] : $extractPath;

        $basePath = base_path();

        // Copy files from source to application root
        $items = File::allFiles($sourceDir);
        foreach ($items as $file) {
            $relativePath = ltrim(
                str_replace('\\', '/', str_replace($sourceDir . DIRECTORY_SEPARATOR, '', $file->getPathname())),
                '/'
            );

            // Prevent path traversal and skip protected files/directories
            if (str_contains($relativePath, '../') || $this->isProtectedPath($relativePath)) {
                continue;
            }

            $targetPath = $basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

            if (File::exists($targetPath)) {
                $backupTarget = $this->backupPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
                File::ensureDirectoryExists(dirname($backupTarget));
                File::copy($targetPath, $backupTarget);
                $this->backedUpFiles[] = $relativePath;
            } else {
                $this->createdFiles[] = $relativePath;
            }

            File::ensureDirectoryExists(dirname($targetPath));
            File::copy($file->getPathname(), $targetPath);
        }
    }

    /**
     * Determine whether a relative archive path is protected from overwriting.
     *
     * @param string $relativePath  Normalized forward-slash relative path.
     * @return bool
     */
    public function isProtectedPath(string $relativePath): bool
    {
        $normalized = ltrim(str_replace('\\', '/', $relativePath), '/');

        if ($normalized === '.env') {
            return true;
        }

        foreach (['storage/', '.git/'] as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Restore backed-up files and remove newly created files after a failed update.
     *
     * @return void
     */
    protected function rollbackFiles(): void
    {
        $basePath = base_path();

        foreach ($this->backedUpFiles as $relativePath) {
            $backupTarget = $this->backupPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            $targetPath = $basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

            if (File::exists($backupTarget)) {
                File::ensureDirectoryExists(dirname($targetPath));
                File::copy($backupTarget, $targetPath);
            }
        }

        foreach ($this->createdFiles as $relativePath) {
            $targetPath = $basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

            if (File::exists($targetPath)) {
                File::delete($targetPath);
            }
        }
    }

    /**
     * Run composer install to update PHP dependencies.
     *
     * @return void
     *
     * @throws \RuntimeException
     */
    protected function runComposerInstall(): void
    {
        $composer = $this->findComposerBinary();

        if (!$composer) {
            throw new \RuntimeException('Composer binary not found. Please install Composer or add it to your PATH.');
        }

        $env = [];
        $currentComposerHome = getenv('COMPOSER_HOME');
        $currentHome = getenv('HOME');
        if (!$currentComposerHome && (!$currentHome || !is_writable($currentHome))) {
            $composerHome = storage_path('app/tmp/composer');
            File::ensureDirectoryExists($composerHome);
            $env['COMPOSER_HOME'] = $composerHome;
        }

        $process = new Process(
            [$composer, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction'],
            base_path(),
            !empty($env) ? $env : null
        );
        $process->setTimeout(300);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new \RuntimeException('Composer install failed: ' . $process->getErrorOutput());
        }
    }

    /**
     * Run database migrations.
     *
     * @return void
     */
    protected function runMigrations(): void
    {
        $exitCode = Artisan::call('migrate', ['--force' => true]);

        if ($exitCode !== 0) {
            throw new \RuntimeException(
                'Database migration failed: ' . trim(Artisan::output())
            );
        }
    }

    /**
     * Clear all application caches.
     *
     * @return void
     */
    protected function clearCache(): void
    {
        Artisan::call('optimize:clear');
    }

    /**
     * Rebuild the application optimization cache.
     *
     * @return void
     */
    protected function optimizeApplication(): void
    {
        Artisan::call('optimize');
    }

    /**
     * Signal queue workers to restart after their current job finishes.
     *
     * @return void
     */
    protected function restartQueues(): void
    {
        Artisan::call('queue:restart');
    }

    /**
     * Enable application maintenance mode using the Billmora setting.
     *
     * @return void
     */
    protected function enableMaintenance(): void
    {
        BillmoraService::setSetting('general', [
            'company_maintenance' => true,
            'company_maintenance_message' => __('admin/update.maintenance_message'),
        ]);
    }

    /**
     * Disable application maintenance mode.
     *
     * @return void
     */
    protected function disableMaintenance(): void
    {
        BillmoraService::setSetting('general', [
            'company_maintenance' => false,
        ]);
    }

    /**
     * Remove all temporary update files.
     *
     * @return void
     */
    protected function cleanup(): void
    {
        if (File::exists($this->tempPath)) {
            File::deleteDirectory($this->tempPath);
        }
    }

    /**
     * Remove the update progress and status JSON files.
     * Called after update is completed so stale state is not shown on next visit.
     *
     * @return void
     */
    public function cleanupUpdateState(): void
    {
        $logPath = storage_path('app/' . self::LOG_FILE);
        $statusPath = storage_path('app/' . self::STATUS_FILE);

        if (File::exists($logPath)) {
            File::delete($logPath);
        }

        if (File::exists($statusPath)) {
            File::delete($statusPath);
        }
    }

    /**
     * Find the tar.gz asset metadata (URL, size, optional SHA-256 digest) from GitHub release data.
     *
     * @param array $releaseData  Raw GitHub API response data.
     * @return array{url: string|null, size: int|null, sha256: string|null}
     */
    protected function findTarballAsset(array $releaseData): array
    {
        if (!empty($releaseData['assets'])) {
            foreach ($releaseData['assets'] as $asset) {
                if (str_ends_with($asset['name'] ?? '', '.tar.gz')) {
                    $digest = $asset['digest'] ?? null;
                    $sha256 = is_string($digest) && str_starts_with($digest, 'sha256:')
                        ? substr($digest, 7)
                        : null;

                    return [
                        'url' => $asset['browser_download_url'] ?? null,
                        'size' => $asset['size'] ?? null,
                        'sha256' => $sha256,
                    ];
                }
            }
        }

        return [
            'url' => $releaseData['tarball_url'] ?? null,
            'size' => null,
            'sha256' => null,
        ];
    }

    /**
     * Find the PHP CLI binary path (avoiding php-fpm).
     *
     * @return string|null
     */
    public function findPhpBinary(): ?string
    {
        if (PHP_SAPI === 'cli' && is_executable(PHP_BINARY)) {
            return PHP_BINARY;
        }

        $finder = new PhpExecutableFinder();
        $found = $finder->find();

        if ($found && !str_contains(basename($found), 'fpm')) {
            return $found;
        }

        foreach (['/usr/bin/php', '/usr/local/bin/php', 'php'] as $candidate) {
            if ($candidate === 'php' || is_executable($candidate)) {
                return $candidate;
            }
        }

        return $found ?: null;
    }

    /**
     * Find the Composer binary path.
     *
     * @return string|null
     */
    protected function findComposerBinary(): ?string
    {
        // Check common locations
        $possiblePaths = [
            'composer',
            '/usr/local/bin/composer',
            '/usr/bin/composer',
            base_path('composer.phar'),
        ];

        foreach ($possiblePaths as $path) {
            try {
                $process = new Process([$path, '--version']);
                $process->setTimeout(5);
                $process->run();
                if ($process->isSuccessful()) {
                    return $path;
                }
            } catch (\Exception $e) {
                continue;
            }
        }

        return null;
    }

    /**
     * Format bytes to human readable size.
     *
     * @param float|int $bytes
     * @return string
     */
    protected function formatBytes(float|int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $factor = floor((strlen((string) (int) $bytes) - 1) / 3);

        return sprintf("%.2f %s", $bytes / pow(1024, $factor), $units[$factor] ?? 'B');
    }

    /**
     * Add a log entry and optionally call the real-time callback.
     *
     * @param string        $message  The log message.
     * @param string        $status   The log status (running, success, error, warning).
     * @param callable|null $onLog    Optional real-time callback.
     * @return void
     */
    protected function log(string $message, string $status, ?callable $onLog = null): void
    {
        $entry = [
            'time' => now()->format('H:i:s'),
            'message' => $message,
            'status' => $status,
        ];

        $this->logs[] = $entry;

        // Persist to file for real-time polling (survives cache clears)
        $this->persistLogsToFile();

        // Write to Laravel log channel for debugging/tracking
        $logLevel = match ($status) {
            'error' => 'error',
            'warning' => 'warning',
            'success' => 'info',
            default => 'debug',
        };
        Log::channel('single')->{$logLevel}('[SystemUpdate] ' . $message);

        if ($onLog) {
            $onLog($entry);
        }
    }

    /**
     * Persist all collected logs to a JSON file for real-time frontend polling.
     *
     * @return void
     */
    protected function persistLogsToFile(): void
    {
        $path = storage_path('app/' . self::LOG_FILE);
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode($this->logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Write the current update status to a JSON file.
     *
     * @param string      $state    The process state (running, completed, failed).
     * @param string|null $version  The target version.
     * @param int|null    $step     Current step index (1..TOTAL_STEPS).
     * @return void
     */
    public function writeStatus(string $state, ?string $version = null, ?int $step = null): void
    {
        $path = storage_path('app/' . self::STATUS_FILE);
        File::ensureDirectoryExists(dirname($path));

        $existing = [];
        if (File::exists($path)) {
            $existing = json_decode(File::get($path), true) ?? [];
        }

        $payload = [
            'state' => $state,
            'version' => $version ?? ($existing['version'] ?? null),
            'step' => $state === 'completed' ? self::TOTAL_STEPS : ($step ?? ($existing['step'] ?? 0)),
            'total_steps' => self::TOTAL_STEPS,
            'updated_at' => now()->toIso8601String(),
        ];

        // Preserve original start time across step updates so elapsed timer stays accurate
        if ($state === 'running') {
            $payload['started_at'] = ($existing['state'] ?? null) === 'running' && !empty($existing['started_at'])
                ? $existing['started_at']
                : now()->toIso8601String();
        } elseif (!empty($existing['started_at'])) {
            $payload['started_at'] = $existing['started_at'];
        }

        File::put($path, json_encode($payload, JSON_PRETTY_PRINT));
    }

    /**
     * Acquire a non-blocking exclusive lock for the update process.
     *
     * @return bool
     */
    public function acquireLock(): bool
    {
        $path = storage_path('app/' . self::LOCK_FILE);
        File::ensureDirectoryExists(dirname($path));

        $handle = @fopen($path, 'c+');
        if (!is_resource($handle)) {
            return false;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }

        $this->lockHandle = $handle;
        return true;
    }

    /**
     * Release the update process lock if held.
     *
     * @return void
     */
    public function releaseLock(): void
    {
        if (is_resource($this->lockHandle)) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
        }
    }

    /**
     * Read the current update status from file.
     *
     * @return array
     */
    public static function readStatus(): array
    {
        $path = storage_path('app/' . self::STATUS_FILE);

        if (!File::exists($path)) {
            return ['state' => 'idle'];
        }

        $data = json_decode(File::get($path), true) ?? ['state' => 'idle'];

        // Auto-expire stale 'running' state after 15 minutes to prevent permanent lock
        // in case the background process crashed before writing the final status.
        if ($data['state'] === 'running' && isset($data['started_at'])) {
            $startedAt = \Carbon\Carbon::parse($data['started_at']);
            if ($startedAt->diffInMinutes(now()) > 15) {
                return ['state' => 'stale', 'version' => null, 'stale' => true];
            }
        }

        return $data;
    }

    /**
     * Read the current update logs from file.
     *
     * @return array
     */
    public static function readLogs(): array
    {
        $path = storage_path('app/' . self::LOG_FILE);
        if (File::exists($path)) {
            return json_decode(File::get($path), true) ?? [];
        }
        return [];
    }
}
