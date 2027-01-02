<?php

namespace Tests\Feature;

use App\Services\UpdateService;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class UpdateServiceHardeningTest extends TestCase
{
    protected function tearDown(): void
    {
        File::delete(storage_path('app/' . UpdateService::STATUS_FILE));
        File::delete(storage_path('app/' . UpdateService::LOG_FILE));
        File::delete(storage_path('app/' . UpdateService::LOCK_FILE));
        File::deleteDirectory(storage_path('app/tmp/update'));
        parent::tearDown();
    }

    public function test_protected_path_matching_only_blocks_exact_env_storage_and_git(): void
    {
        $service = new UpdateService();

        $this->assertTrue($service->isProtectedPath('.env'));
        $this->assertTrue($service->isProtectedPath('storage/logs/laravel.log'));
        $this->assertTrue($service->isProtectedPath('.git/config'));

        $this->assertFalse($service->isProtectedPath('.env.example'));
        $this->assertFalse($service->isProtectedPath('.gitignore'));
        $this->assertFalse($service->isProtectedPath('.gitattributes'));
        $this->assertFalse($service->isProtectedPath('.github/workflows/ci.yml'));
        $this->assertFalse($service->isProtectedPath('storage-notes.md'));
    }

    public function test_check_requirements_includes_proc_open_and_disk_check(): void
    {
        $service = new UpdateService();
        $requirements = $service->checkRequirements();

        $this->assertArrayHasKey('proc_open', $requirements);
        $this->assertArrayHasKey('disk_space', $requirements);
        $this->assertArrayHasKey('writable', $requirements);
        $this->assertNotEmpty($requirements['disk_space']['current']);
    }

    public function test_exclusive_lock_prevents_concurrent_updates(): void
    {
        $first = new UpdateService();
        $second = new UpdateService();

        $this->assertTrue($first->acquireLock());
        $this->assertFalse($second->acquireLock());

        $first->releaseLock();
        $this->assertTrue($second->acquireLock());
        $second->releaseLock();
    }

    public function test_stale_running_status_returns_stale_state(): void
    {
        $statusPath = storage_path('app/' . UpdateService::STATUS_FILE);
        File::ensureDirectoryExists(dirname($statusPath));
        File::put($statusPath, json_encode([
            'state' => 'running',
            'version' => '1.2.3',
            'started_at' => Carbon::now()->subMinutes(20)->toIso8601String(),
            'updated_at' => Carbon::now()->subMinutes(20)->toIso8601String(),
        ]));

        $status = UpdateService::readStatus();
        $this->assertSame('stale', $status['state']);
        $this->assertTrue($status['stale']);
    }

    public function test_markdown_release_notes_strip_raw_html_and_unsafe_links(): void
    {
        $rendered = Str::markdown(
            "Hello <script>alert(1)</script> [click](javascript:alert(2))",
            ['html_input' => 'strip', 'allow_unsafe_links' => false]
        );

        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringNotContainsString('javascript:', $rendered);
    }

    public function test_download_release_rejects_http_error_and_bad_checksum(): void
    {
        Http::fake([
            'https://example.test/fail.tar.gz' => Http::response('Not found', 404),
            'https://example.test/ok.tar.gz' => Http::response('fake-archive-bytes', 200),
        ]);

        $service = new class extends UpdateService {
            public function testDownload(string $url, ?int $size = null, ?string $sha256 = null): string
            {
                return $this->downloadRelease($url, $size, $sha256);
            }
        };

        try {
            $service->testDownload('https://example.test/fail.tar.gz');
            $this->fail('Expected HTTP 404 to throw RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 404', $e->getMessage());
        }

        try {
            $service->testDownload('https://example.test/ok.tar.gz', null, str_repeat('0', 64));
            $this->fail('Expected bad SHA-256 checksum to throw RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('SHA-256', $e->getMessage());
        }
    }

    public function test_write_status_tracks_steps_and_preserves_started_at(): void
    {
        $service = new UpdateService();
        $service->writeStatus('running', '2.0.0', 1);
        $first = UpdateService::readStatus();

        $this->assertSame(1, $first['step']);
        $this->assertSame(UpdateService::TOTAL_STEPS, $first['total_steps']);
        $this->assertNotEmpty($first['started_at']);

        $service->writeStatus('running', null, 4);
        $second = UpdateService::readStatus();

        $this->assertSame(4, $second['step']);
        $this->assertSame('2.0.0', $second['version']);
        $this->assertSame($first['started_at'], $second['started_at']);

        $service->writeStatus('completed');
        $done = UpdateService::readStatus();

        $this->assertSame('completed', $done['state']);
        $this->assertSame(UpdateService::TOTAL_STEPS, $done['step']);
    }

    public function test_progress_view_contains_no_emojis(): void
    {
        $blade = File::get(resource_path('themes/admin/moraine/views/update/progress.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/[\x{2300}-\x{27BF}\x{1F300}-\x{1FAFF}]/u', $blade);
    }

    public function test_self_update_toggle_blocks_service_and_command_when_disabled(): void
    {
        config(['app.self_update_enabled' => false]);

        $service = new UpdateService();
        $this->assertFalse($service->isSelfUpdateEnabled());

        $result = $service->executeUpdate(null, false);
        $this->assertFalse($result['success']);
        $this->assertNull($result['version']);
        $this->assertSame(__('admin/update.docker.disabled_error'), $result['logs'][0]['message']);

        $this->artisan('billmora:update:execute')
            ->expectsOutput(__('admin/update.docker.disabled_error'))
            ->assertFailed();
    }

    public function test_update_view_shows_docker_alert_and_requirements_when_self_update_disabled(): void
    {
        $blade = File::get(resource_path('themes/admin/moraine/views/update/index.blade.php'));

        $this->assertStringContainsString("admin/update.docker.title", $blade);
        $this->assertStringContainsString("admin/update.requirements.title", $blade);
        $this->assertStringContainsString("@if(\$selfUpdateEnabled && \$isUpdateAvailable && \$release)", $blade);
    }
}
