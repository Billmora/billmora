<?php

namespace Tests\Feature;

use App\Models\Catalog;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\NumberSequence;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackagePrice;
use App\Models\Registrant;
use App\Models\Service;
use App\Models\Tld;
use App\Models\User;
use App\Support\DocumentNumberGenerator;
use Billmora;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class DocumentNumberGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            \App\Events\Invoice\Created::class,
            \App\Events\Order\Created::class,
            \App\Events\Service\Created::class,
            \App\Events\Registrant\Created::class,
        ]);

        Currency::create([
            'code' => 'USD',
            'prefix' => '$',
            'suffix' => '',
            'format' => '1,234.56',
            'base_rate' => 1.0,
            'is_default' => true,
        ]);

        Billmora::setGeneral([
            'invoice_number_format' => 'INV-{number}',
            'invoice_number_padding' => 4,
            'invoice_number_increment' => 1,
            'ordering_number_format' => 'ORD-{number}',
            'ordering_number_padding' => 4,
            'ordering_number_increment' => 1,
            'service_number_format' => 'SRV-{number}',
            'service_number_padding' => 4,
            'service_number_increment' => 1,
            'domain_number_format' => 'DOM-{number}',
            'domain_number_padding' => 4,
            'domain_number_increment' => 1,
        ]);

        $this->user = User::create([
            'first_name' => 'Test',
            'last_name' => 'Client',
            'email' => 'client@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);
    }

    private function createInvoiceWithNumber(?string $invoiceNumber = null): Invoice
    {
        $invoice = new Invoice([
            'user_id' => $this->user->id,
            'invoice_number' => $invoiceNumber,
            'status' => 'unpaid',
            'currency' => 'USD',
            'subtotal' => 0,
            'discount' => 0,
            'tax' => 0,
            'total' => 0,
            'due_date' => now()->addDays(7),
        ]);
        $invoice->sendEmailNotification = false;
        $invoice->save();

        return $invoice;
    }

    public function test_migrated_whmcs_invoices_and_suffixed_rows_do_not_corrupt_sequence(): void
    {
        // Recreate exact scenario from WHMCS migration + legacy collision bug:
        // Highest valid number is INV-6029, while the latest row is INV-0002-14.
        foreach (['INV-1000', 'INV-1001', 'INV-6029', 'INV-0002', 'INV-0999', 'INV-1000-1', 'INV-0002-1', 'INV-0002-14'] as $existing) {
            $this->createInvoiceWithNumber($existing);
        }

        $first = $this->createInvoiceWithNumber();
        $second = $this->createInvoiceWithNumber();

        $this->assertSame('INV-6030', $first->invoice_number);
        $this->assertSame('INV-6031', $second->invoice_number);

        $sequence = NumberSequence::where('type', 'invoice')->where('format', 'INV-{number}')->first();
        $this->assertNotNull($sequence);
        $this->assertSame(6031, $sequence->last_number);
    }

    public function test_changing_format_prefix_starts_new_sequence_and_switching_back_resumes(): void
    {
        $this->createInvoiceWithNumber('INV-6029');

        Billmora::setGeneral(['invoice_number_format' => 'OVIN-{number}']);
        $ovinFirst = $this->createInvoiceWithNumber();
        $ovinSecond = $this->createInvoiceWithNumber();

        $this->assertSame('OVIN-0001', $ovinFirst->invoice_number);
        $this->assertSame('OVIN-0002', $ovinSecond->invoice_number);

        // Switching back to INV-{number} resumes from the INV sequence cleanly.
        Billmora::setGeneral(['invoice_number_format' => 'INV-{number}']);
        $invNext = $this->createInvoiceWithNumber();

        $this->assertSame('INV-6030', $invNext->invoice_number);
    }

    public function test_date_tokens_continue_sequence_without_resetting_across_year_month_or_day(): void
    {
        $year = date('Y');
        $month = date('m');
        $day = date('d');

        // {year} before {number}
        Billmora::setGeneral(['invoice_number_format' => 'YINV-{year}-{number}']);
        $this->createInvoiceWithNumber('YINV-2025-0150');
        $nextYear = $this->createInvoiceWithNumber();
        $this->assertSame("YINV-{$year}-0151", $nextYear->invoice_number);

        // {year}{month} before {number}
        Billmora::setGeneral(['invoice_number_format' => 'MINV-{year}{month}-{number}']);
        $this->createInvoiceWithNumber('MINV-202512-0042');
        $nextMonth = $this->createInvoiceWithNumber();
        $this->assertSame("MINV-{$year}{$month}-0043", $nextMonth->invoice_number);

        // {year}{month}{day} before {number}
        Billmora::setGeneral(['invoice_number_format' => 'DINV-{year}{month}{day}-{number}']);
        $this->createInvoiceWithNumber('DINV-20251231-0009');
        $nextDay = $this->createInvoiceWithNumber();
        $this->assertSame("DINV-{$year}{$month}{$day}-0010", $nextDay->invoice_number);

        // {number} before {year} — must NOT extract year as the sequence number
        Billmora::setGeneral(['invoice_number_format' => 'PINV-{number}-{year}']);
        $this->createInvoiceWithNumber('PINV-0150-2025');
        $nextSuffixYear = $this->createInvoiceWithNumber();
        $this->assertSame("PINV-0151-{$year}", $nextSuffixYear->invoice_number);
    }

    public function test_collision_after_sequence_seed_advances_number_without_dash_suffix(): void
    {
        $this->createInvoiceWithNumber(); // INV-0001 (seeds sequence at 1)
        $this->createInvoiceWithNumber('INV-0002'); // manually inserted collision
        $this->createInvoiceWithNumber('INV-0003'); // manually inserted collision

        $next = $this->createInvoiceWithNumber();

        $this->assertSame('INV-0004', $next->invoice_number);
        $this->assertSame(
            4,
            NumberSequence::where('type', 'invoice')->where('format', 'INV-{number}')->value('last_number')
        );
    }

    public function test_increment_padding_and_zero_increment_clamping(): void
    {
        Billmora::setGeneral([
            'invoice_number_format' => 'STEP-{number}',
            'invoice_number_padding' => 5,
            'invoice_number_increment' => 5,
        ]);

        $first = $this->createInvoiceWithNumber();
        $second = $this->createInvoiceWithNumber();

        $this->assertSame('STEP-00005', $first->invoice_number);
        $this->assertSame('STEP-00010', $second->invoice_number);

        // Increment of 0 must be clamped to 1 so it never enters an infinite loop.
        Billmora::setGeneral([
            'invoice_number_format' => 'ZERO-{number}',
            'invoice_number_padding' => 4,
            'invoice_number_increment' => 0,
        ]);

        $z1 = $this->createInvoiceWithNumber();
        $z2 = $this->createInvoiceWithNumber();

        $this->assertSame('ZERO-0001', $z1->invoice_number);
        $this->assertSame('ZERO-0002', $z2->invoice_number);
    }

    public function test_format_with_regex_metacharacters_works_correctly(): void
    {
        Billmora::setGeneral(['invoice_number_format' => 'INV.2026/[{number}]']);
        $this->createInvoiceWithNumber('INV.2026/[0009]');

        $next = $this->createInvoiceWithNumber();

        $this->assertSame('INV.2026/[0010]', $next->invoice_number);
    }

    public function test_build_pattern_handles_format_without_number_token(): void
    {
        [$regex, $prefix] = DocumentNumberGenerator::buildPattern('STATIC-REF');

        $this->assertNull($regex);
        $this->assertSame('STATIC-REF', $prefix);
    }

    public function test_order_service_and_registrant_use_independent_sequences(): void
    {
        $catalog = Catalog::create([
            'name' => 'Hosting',
            'slug' => 'hosting',
            'description' => 'Web hosting',
            'status' => 'visible',
        ]);
        $package = Package::create([
            'catalog_id' => $catalog->id,
            'name' => 'Basic',
            'slug' => 'basic',
            'description' => 'Basic plan',
            'status' => 'visible',
        ]);
        $price = PackagePrice::create([
            'package_id' => $package->id,
            'name' => 'Monthly',
            'type' => 'free',
            'rates' => [],
        ]);
        $tld = Tld::create([
            'tld' => '.test',
            'status' => 'visible',
        ]);

        $order = Order::create([
            'user_id' => $this->user->id,
            'currency' => 'USD',
            'subtotal' => 0,
            'discount' => 0,
            'setup_fee' => 0,
            'total' => 0,
            'status' => 'pending',
            'terms_accepted' => true,
        ]);

        $service = Service::create([
            'user_id' => $this->user->id,
            'order_id' => $order->id,
            'package_id' => $package->id,
            'package_price_id' => $price->id,
            'name' => 'Basic Service',
            'currency' => 'USD',
            'status' => 'pending',
            'billing_type' => 'free',
            'price' => 0,
            'setup_fee' => 0,
        ]);

        $registrant = Registrant::create([
            'user_id' => $this->user->id,
            'order_id' => $order->id,
            'tld_id' => $tld->id,
            'domain' => 'example.test',
            'type' => 'register',
            'years' => 1,
            'currency' => 'USD',
            'price' => 0,
            'status' => 'pending',
        ]);

        $invoice = $this->createInvoiceWithNumber();

        $this->assertSame('ORD-0001', $order->order_number);
        $this->assertSame('SRV-0001', $service->service_number);
        $this->assertSame('DOM-0001', $registrant->registrant_number);
        $this->assertSame('INV-0001', $invoice->invoice_number);
        $this->assertSame(4, NumberSequence::count());
    }
}
