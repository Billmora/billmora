<?php

namespace Tests\Feature;

use App\Models\Catalog;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\Plugin;
use App\Models\Tax;
use App\Models\Ticket;
use App\Models\Tld;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiV1ConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Currency $usd;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        \App\Models\Setting::create([
            'category' => 'general',
            'key' => 'company_date_format',
            'value' => 'Y-m-d',
        ]);

        $this->usd = Currency::create([
            'code' => 'USD',
            'prefix' => '$',
            'format' => '1,234.56',
            'base_rate' => 1,
            'is_default' => true,
        ]);

        $this->user = User::create([
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => Hash::make('password123'),
            'status' => 'active',
            'language' => 'en_US',
        ]);

        Sanctum::actingAs($this->user, ['*']);
    }

    public function test_ticket_enum_validation_and_reply_endpoint(): void
    {
        $createRes = $this->postJson('/api/v1/tickets', [
            'user_id' => $this->user->id,
            'subject' => 'Help needed',
            'department' => 'Support',
            'priority' => 'normal',
            'message' => 'Initial message',
        ]);
        $createRes->assertCreated()
            ->assertJsonPath('data.priority', 'normal')
            ->assertJsonPath('data.status', 'open');

        $ticketId = $createRes->json('data.id');
        $ticket = Ticket::findOrFail($ticketId);
        $this->assertNotNull($ticket->last_reply_at);

        // Old invalid enum value must be rejected
        $this->putJson("/api/v1/tickets/{$ticketId}", ['status' => 'customer-reply'])
            ->assertStatus(422);

        // Valid DB enum values must succeed
        $this->putJson("/api/v1/tickets/{$ticketId}", ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');

        // Reply endpoint must create message and update status
        $this->postJson("/api/v1/tickets/{$ticketId}/messages", [
            'user_id' => $this->user->id,
            'message' => 'Staff response',
            'is_staff_reply' => true,
        ])->assertCreated()
            ->assertJsonPath('data.is_staff_reply', true);

        $this->assertSame('answered', $ticket->fresh()->status);
    }

    public function test_user_search_does_not_bypass_status_filter_and_credits_work(): void
    {
        User::create([
            'first_name' => 'AlphaMatch',
            'last_name' => 'One',
            'email' => 'alpha1@example.test',
            'password' => Hash::make('password123'),
            'status' => 'inactive',
        ]);
        User::create([
            'first_name' => 'AlphaMatch',
            'last_name' => 'Two',
            'email' => 'alpha2@example.test',
            'password' => Hash::make('password123'),
            'status' => 'active',
        ]);

        $res = $this->getJson('/api/v1/users?status=inactive&search=AlphaMatch')
            ->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertSame('inactive', $res->json('data.0.status'));

        // Credits endpoints
        $this->putJson("/api/v1/users/{$this->user->id}/credits/USD", ['balance' => 42.50])
            ->assertOk()
            ->assertJsonPath('data.balance', '42.50');

        $this->getJson("/api/v1/users/{$this->user->id}/credits")
            ->assertOk()
            ->assertJsonPath('data.0.currency', 'USD');

        $this->putJson("/api/v1/users/{$this->user->id}/credits/USD", ['balance' => -1])
            ->assertStatus(422);
    }

    public function test_transactions_reject_negative_amounts_and_invoice_refund_works(): void
    {
        $otherUser = User::create([
            'first_name' => 'Other',
            'last_name' => 'Client',
            'email' => 'other@example.test',
            'password' => Hash::make('password123'),
            'status' => 'active',
        ]);

        $invoice = Invoice::create([
            'user_id' => $this->user->id,
            'invoice_number' => 'INV-TEST-1',
            'source' => 'manual',
            'status' => 'paid',
            'currency' => 'USD',
            'subtotal' => 50,
            'discount' => 0,
            'total' => 50,
            'due_date' => now()->addDay(),
            'paid_at' => now(),
        ]);

        // Negative amount rejected on manual transaction endpoint
        $this->postJson('/api/v1/transactions', [
            'user_id' => $this->user->id,
            'invoice_id' => $invoice->id,
            'amount' => -10,
            'fee' => 0,
            'description' => 'Bad refund',
        ])->assertStatus(422);

        // Cross-user invoice rejected
        $this->postJson('/api/v1/transactions', [
            'user_id' => $otherUser->id,
            'invoice_id' => $invoice->id,
            'amount' => 10,
            'fee' => 0,
            'description' => 'Wrong user',
        ])->assertStatus(422);

        // Valid manual transaction succeeds
        $this->postJson('/api/v1/transactions', [
            'user_id' => $this->user->id,
            'invoice_id' => $invoice->id,
            'amount' => 50,
            'fee' => 0,
            'description' => 'Manual payment',
        ])->assertCreated();

        // Full refund via refund endpoint marks invoice refunded
        $this->postJson("/api/v1/invoices/{$invoice->id}/refund", [
            'refund_type' => 'manual',
            'refund_amount' => 50,
            'refund_reference' => 'REF-1',
        ])->assertCreated()
            ->assertJsonPath('data.amount', '-50.00');

        $this->assertSame('refunded', $invoice->fresh()->status);
    }

    public function test_coupons_currencies_taxes_tlds_and_catalog_destroy_guard(): void
    {
        Tax::create(['name' => 'VAT', 'value' => 10, 'country' => 'US']);

        $this->getJson('/api/v1/currencies')->assertOk()->assertJsonPath('data.0.code', 'USD');
        $this->getJson('/api/v1/taxes')->assertOk()->assertJsonPath('data.0.name', 'VAT');

        $this->postJson('/api/v1/coupons', [
            'code' => 'SAVE150',
            'type' => 'percentage',
            'value' => 150,
        ])->assertStatus(422);

        $couponRes = $this->postJson('/api/v1/coupons', [
            'code' => 'SAVE20',
            'type' => 'percentage',
            'value' => 20,
            'client_restriction' => 'new_client',
        ])->assertCreated();
        $this->deleteJson('/api/v1/coupons/' . $couponRes->json('data.id'))->assertOk();

        // TLD rejects min_years > max_years and non-registrar plugin
        $gateway = Plugin::create([
            'type' => 'gateway',
            'provider' => 'FakeGw',
            'name' => 'Fake GW',
            'version' => '1.0.0',
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/tlds', [
            'tld' => '.test',
            'status' => 'visible',
            'plugin_id' => $gateway->id,
            'min_years' => 3,
            'max_years' => 1,
        ])->assertStatus(422);

        $tld = Tld::create([
            'tld' => '.example',
            'status' => 'visible',
            'min_years' => 1,
            'max_years' => 5,
        ]);

        $this->putJson("/api/v1/tlds/{$tld->id}/prices", [
            'currency' => 'USD',
            'register_price' => 10,
            'transfer_price' => 10,
            'renew_price' => 12,
        ])->assertCreated()->assertJsonPath('data.renew_price', '12.00');

        // Catalog with package cannot be deleted
        $catalog = Catalog::create(['name' => 'Hosting', 'slug' => 'hosting', 'description' => 'Web hosting', 'status' => 'visible']);
        Package::create([
            'catalog_id' => $catalog->id,
            'name' => 'Basic',
            'slug' => 'basic',
            'description' => 'Basic plan',
            'status' => 'visible',
        ]);
        $this->deleteJson("/api/v1/catalogs/{$catalog->id}")->assertStatus(422);
    }
}
