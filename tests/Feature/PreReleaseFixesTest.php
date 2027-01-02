<?php

namespace Tests\Feature;

use App\Models\Catalog;
use App\Models\Currency;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\Theme;
use App\Models\User;
use App\Services\TwoFactorService;
use Billmora;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ThemeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PreReleaseFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            ThemeSeeder::class,
        ]);

        Billmora::setGeneral([
            'company_maintenance' => false,
            'company_name' => 'Billmora Test',
        ]);

        Currency::create([
            'code' => 'USD',
            'prefix' => '$',
            'suffix' => 'USD',
            'format' => '1,234.56',
            'base_rate' => 1,
            'is_default' => true,
        ]);

        $this->client = User::create([
            'first_name' => 'Client',
            'last_name' => 'User',
            'email' => 'client@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);

        $this->admin = User::create([
            'first_name' => 'Admin',
            'last_name' => 'User',
            'email' => 'admin@example.com',
            'password' => 'secret123',
            'status' => 'active',
            'is_root_admin' => true,
        ]);

        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $role->givePermissionTo(['update.view', 'update.execute']);
        $this->admin->assignRole($role);
    }

    public function test_admin_update_page_and_execute_respect_disabled_self_update(): void
    {
        config(['app.self_update_enabled' => false]);

        Http::fake([
            'https://api.github.com/*' => Http::response([
                'tag_name' => 'v9.9.9',
                'name' => 'v9.9.9',
                'body' => 'Release notes',
                'published_at' => now()->toIso8601String(),
                'html_url' => 'https://github.com/billmora/billmora/releases/tag/v9.9.9',
                'tarball_url' => 'https://example.test/release.tar.gz',
            ], 200),
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.update'))
            ->assertOk()
            ->assertSee(__('admin/update.docker.title'))
            ->assertSee(__('admin/update.docker.command'))
            ->assertSee(__('admin/update.requirements.title'))
            ->assertDontSee('id="updateBtn"', false);

        $this->actingAs($this->admin)
            ->post(route('admin.update.execute'))
            ->assertRedirect(route('admin.update'))
            ->assertSessionHas('error', __('admin/update.docker.disabled_error'));
    }

    public function test_two_factor_qr_code_always_renders_inline_svg(): void
    {
        $service = app(TwoFactorService::class);
        $secret = $service->generateSecretKey();
        $qr = $service->generateQRCodeUrl('Billmora', 'client@example.com', $secret);

        $this->assertStringContainsString('<svg', $qr);
        $this->assertStringNotContainsString('data:image/png;base64,', $qr);
    }

    public function test_catalog_visibility_enforced_in_switcher_and_direct_access(): void
    {
        $visible = Catalog::create([
            'name' => 'Visible Hosting',
            'slug' => 'visible-hosting',
            'description' => 'Public catalog',
            'status' => 'visible',
        ]);

        $hidden = Catalog::create([
            'name' => 'Hidden Internal',
            'slug' => 'hidden-internal',
            'description' => 'Private catalog',
            'status' => 'hidden',
        ]);

        // Guest / client cannot directly open hidden catalog
        $this->get(route('client.store.catalog', ['catalog' => $hidden->slug]))
            ->assertNotFound();

        $this->actingAs($this->client)
            ->get(route('client.store.catalog', ['catalog' => $hidden->slug]))
            ->assertNotFound();

        // Client sees only visible catalogs in switcher
        $this->actingAs($this->client)
            ->get(route('client.store.catalog', ['catalog' => $visible->slug]))
            ->assertOk()
            ->assertSee('Visible Hosting')
            ->assertDontSee('Hidden Internal');

        // Admin can preview hidden catalog directly, while switcher stays visible-only
        $this->actingAs($this->admin)
            ->get(route('client.store.catalog', ['catalog' => $hidden->slug]))
            ->assertOk()
            ->assertViewHas('catalogs', function ($catalogs) {
                return $catalogs->pluck('slug')->all() === ['visible-hosting'];
            });
    }

    public function test_database_seeder_is_idempotent_and_preserves_user_customizations(): void
    {
        // Customize existing data before re-running DatabaseSeeder
        Setting::updateOrCreate(
            ['category' => 'general', 'key' => 'company_name'],
            ['value' => 'My Custom Host']
        );

        $clientTheme = Theme::where('type', 'client')->where('provider', 'moraine')->firstOrFail();
        $clientTheme->update([
            'is_active' => false,
            'config' => array_merge($clientTheme->config ?? [], ['auth_message_title' => 'Custom Welcome']),
        ]);

        // Replace default USD with custom default currency IDR
        Currency::query()->delete();
        Currency::create([
            'code' => 'IDR',
            'prefix' => 'Rp',
            'suffix' => null,
            'format' => '1.234,56',
            'base_rate' => 1,
            'is_default' => true,
        ]);

        // Initial seed creates notifications and any missing settings/themes
        $this->seed(DatabaseSeeder::class);

        $notification = Notification::where('key', 'user_registration')->firstOrFail();
        $notification->translations()->where('lang', 'en_US')->update([
            'subject' => 'Custom Registration Subject',
        ]);

        // Remove one setting key to verify new keys are still seeded on re-run
        Setting::where('category', 'general')->where('key', 'ordering_max_quantity')->delete();

        // Re-run full DatabaseSeeder (simulates container restart/redeploy)
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(
            'My Custom Host',
            Setting::where('category', 'general')->where('key', 'company_name')->value('value')
        );
        $this->assertSame(
            10,
            Setting::where('category', 'general')->where('key', 'ordering_max_quantity')->value('value')
        );

        $clientTheme->refresh();
        $this->assertFalse($clientTheme->is_active);
        $this->assertSame('Custom Welcome', $clientTheme->config['auth_message_title'] ?? null);

        $this->assertSame(
            'Custom Registration Subject',
            $notification->translations()->where('lang', 'en_US')->value('subject')
        );

        $this->assertSame(['IDR'], Currency::pluck('code')->all());
        $this->assertTrue((bool) Currency::where('code', 'IDR')->value('is_default'));
    }
}
