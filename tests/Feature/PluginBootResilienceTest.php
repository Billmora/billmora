<?php

namespace Tests\Feature;

use App\Models\Plugin;
use App\Services\PluginManager;
use App\Services\UpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PluginBootResilienceTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;
    private string $updateLogBackup = '';
    private bool $hadUpdateLog = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->tempDir = sys_get_temp_dir() . '/billmora_plugin_test_' . uniqid();
        File::ensureDirectoryExists($this->tempDir);

        $logPath = storage_path('app/' . UpdateService::STATUS_FILE);
        $this->hadUpdateLog = File::exists($logPath);
        if ($this->hadUpdateLog) {
            $this->updateLogBackup = File::get($logPath);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);

        $logPath = storage_path('app/' . UpdateService::STATUS_FILE);
        if ($this->hadUpdateLog) {
            File::put($logPath, $this->updateLogBackup);
        } elseif (File::exists($logPath)) {
            File::delete($logPath);
        }

        parent::tearDown();
    }

    public function test_detects_incompatible_get_checkout_schema_signature_before_autoload(): void
    {
        $pluginFile = $this->tempDir . '/LegacyProvisioning.php';
        File::put($pluginFile, <<<'PHP'
<?php

namespace Plugins\Provisionings\LegacyTest;

use App\Contracts\ProvisioningInterface;
use App\Support\AbstractPlugin;

class LegacyTestProvisioning extends AbstractPlugin implements ProvisioningInterface
{
    public function getCheckoutSchema(): array
    {
        return [];
    }
}
PHP);

        $manager = new PluginManager();
        $reason = $manager->checkPluginCompatibility('provisioning', 'LegacyTest', $pluginFile);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('getCheckoutSchema()', $reason);
        $this->assertStringContainsString('ProvisioningInterface', $reason);
    }

    public function test_accepts_compatible_get_checkout_schema_signature(): void
    {
        $pluginFile = $this->tempDir . '/ModernProvisioning.php';
        File::put($pluginFile, <<<'PHP'
<?php

namespace Plugins\Provisionings\ModernTest;

use App\Contracts\ProvisioningInterface;
use App\Support\AbstractPlugin;
use App\Support\ServiceCheckoutContext;

class ModernTestProvisioning extends AbstractPlugin implements ProvisioningInterface
{
    public function getCheckoutSchema(ServiceCheckoutContext $context): array
    {
        return [];
    }
}
PHP);

        $manager = new PluginManager();
        $reason = $manager->checkPluginCompatibility('provisioning', 'ModernTest', $pluginFile);

        $this->assertNull($reason);
    }

    public function test_boot_instance_skips_incompatible_plugin_and_records_it(): void
    {
        $provider = 'LegacyCompat' . uniqid();
        $pluginDir = base_path("plugin/Provisionings/{$provider}");
        $pluginFile = "{$pluginDir}/{$provider}Provisioning.php";

        File::ensureDirectoryExists($pluginDir);
        File::put($pluginFile, <<<PHP
<?php

namespace Plugins\\Provisionings\\{$provider};

use App\\Contracts\\ProvisioningInterface;
use App\\Support\\AbstractPlugin;

class {$provider}Provisioning extends AbstractPlugin implements ProvisioningInterface
{
    public function getCheckoutSchema(): array
    {
        return [];
    }
}
PHP);

        try {
            $plugin = Plugin::create([
                'provider' => $provider,
                'name' => $provider,
                'type' => 'provisioning',
                'is_active' => true,
                'config' => [],
            ]);

            $manager = new PluginManager();
            $this->assertNull($manager->bootInstance($plugin));

            $incompatible = $manager->getIncompatiblePlugins();
            $this->assertCount(1, $incompatible);
            $this->assertSame($provider, $incompatible[0]['provider']);
            $this->assertStringContainsString('getCheckoutSchema()', $incompatible[0]['reason']);
        } finally {
            File::deleteDirectory($pluginDir);
        }
    }

    public function test_should_skip_plugin_boot_when_system_update_is_running(): void
    {
        $logPath = storage_path('app/' . UpdateService::STATUS_FILE);

        File::put($logPath, json_encode(['state' => 'idle']));
        $this->assertFalse(PluginManager::shouldSkipPluginBoot());

        File::put($logPath, json_encode(['state' => 'running']));
        $this->assertTrue(PluginManager::shouldSkipPluginBoot());
    }
}
