<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Tenant;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PerformanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The bulk performance seeder (small counts here) and the consistency command that verifies its data. */
class PerformanceSeederTest extends TestCase
{
    use RefreshDatabase;

    private function seedTwoTenants(int $customers = 20, int $invoices = 100): void
    {
        Tenant::factory()->create(['id' => 'acme', 'invoice_prefix' => 'AC-']);
        Tenant::factory()->create(['id' => 'globex', 'invoice_prefix' => 'GX-']);

        (new PerformanceSeeder(customers: $customers, invoices: $invoices))->run();
    }

    public function test_it_seeds_consistent_data_per_tenant(): void
    {
        $this->seedTwoTenants();

        foreach (['acme', 'globex'] as $tenantId) {
            $this->assertSame(20, DB::table('customers')->where('tenant_id', $tenantId)->count());
            $this->assertSame(100, DB::table('invoices')->where('tenant_id', $tenantId)->count());
            $this->assertGreaterThan(100, DB::table('invoice_items')->where('tenant_id', $tenantId)->count());
            $this->assertGreaterThan(0, DB::table('payments')->where('tenant_id', $tenantId)->count());
        }

        $this->artisan('app:check-consistency')->assertExitCode(0);
    }

    public function test_it_creates_a_mix_of_states_with_overdue_invoices(): void
    {
        $this->seedTwoTenants(invoices: 400);

        tenancy()->initialize('acme');

        $this->assertGreaterThan(0, Invoice::query()->where('state', 'draft')->count());
        $this->assertGreaterThan(0, Invoice::query()->where('state', 'void')->count());
        foreach (['unpaid', 'partial', 'paid'] as $status) {
            $this->assertGreaterThan(0, Invoice::issued()->where('status', $status)->count(), $status);
        }
        $this->assertGreaterThan(0, Invoice::overdue()->count());
        $this->assertSame(0, DB::table('invoices')->where('tenant_id', 'acme')->whereRaw('due_date < issue_date')->count());
    }

    public function test_tenants_do_not_share_rows(): void
    {
        $this->seedTwoTenants();

        $this->assertSame(0, DB::table('invoices')
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->whereColumn('invoices.tenant_id', '<>', 'customers.tenant_id')->count());
        $this->assertSame(0, DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->whereColumn('invoice_items.tenant_id', '<>', 'invoices.tenant_id')->count());
        $this->assertSame(0, DB::table('payments')
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->whereColumn('payments.tenant_id', '<>', 'invoices.tenant_id')->count());

        tenancy()->initialize('acme');
        $this->assertSame(100, Invoice::query()->count());
        $this->assertSame(0, Invoice::query()->where('tenant_id', '<>', 'acme')->count());
    }

    public function test_sequences_are_gap_free_unique_and_numbers_use_the_tenant_prefix(): void
    {
        $this->seedTwoTenants();

        foreach (['acme' => 'AC-', 'globex' => 'GX-'] as $tenantId => $prefix) {
            $sequences = DB::table('invoices')->where('tenant_id', $tenantId)->whereNotNull('sequence')->orderBy('sequence')->pluck('sequence')->all();

            $this->assertNotEmpty($sequences);
            $this->assertSame(range(1, count($sequences)), $sequences);

            $invoice = DB::table('invoices')->where('tenant_id', $tenantId)->where('sequence', 7)->first();
            $this->assertSame($prefix.'00007', $invoice->number);
        }

        $this->assertSame(0, DB::table('invoices')->where('state', 'draft')->where(fn ($q) => $q->whereNotNull('number')->orWhereNotNull('sequence'))->count());
    }

    public function test_running_it_again_continues_the_sequence(): void
    {
        $this->seedTwoTenants(customers: 5, invoices: 30);
        $before = DB::table('invoices')->where('tenant_id', 'acme')->max('sequence');

        (new PerformanceSeeder(customers: 5, invoices: 30))->run();

        $sequences = DB::table('invoices')->where('tenant_id', 'acme')->whereNotNull('sequence')->orderBy('sequence')->pluck('sequence')->all();
        $this->assertGreaterThan($before, max($sequences));
        $this->assertSame(range(1, count($sequences)), $sequences);
        $this->artisan('app:check-consistency')->assertExitCode(0);
    }

    public function test_it_can_be_limited_to_some_tenants(): void
    {
        Tenant::factory()->create(['id' => 'acme']);
        Tenant::factory()->create(['id' => 'globex']);

        (new PerformanceSeeder(customers: 3, invoices: 10, tenantIds: ['globex']))->run();

        $this->assertSame(0, DB::table('invoices')->where('tenant_id', 'acme')->count());
        $this->assertSame(10, DB::table('invoices')->where('tenant_id', 'globex')->count());
    }

    public function test_the_demo_seed_also_passes_the_consistency_check(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('app:check-consistency')->assertExitCode(0);
    }

    public function test_the_consistency_command_detects_corrupted_rows(): void
    {
        $this->seedTwoTenants(customers: 5, invoices: 30);
        $this->artisan('app:check-consistency')->assertExitCode(0);

        // A total that no longer matches the items.
        $invoice = DB::table('invoices')->where('state', 'issued')->where('status', 'unpaid')->first();
        DB::table('invoices')->where('id', $invoice->id)->update(['total_cents' => $invoice->total_cents + 1, 'subtotal_cents' => $invoice->subtotal_cents + 1]);

        $this->artisan('app:check-consistency')->assertExitCode(1);
    }

    public function test_the_consistency_command_detects_a_wrong_status_and_a_tenant_mismatch(): void
    {
        $this->seedTwoTenants(customers: 5, invoices: 30);

        // Status that disagrees with the payments (the CHECK constraints allow it, the command must not).
        $invoice = DB::table('invoices')->where('state', 'issued')->where('status', 'paid')->first();
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'unpaid']);
        $this->artisan('app:check-consistency')->assertExitCode(1);
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'paid']);
        $this->artisan('app:check-consistency')->assertExitCode(0);

        // An item that belongs to another tenant than its invoice.
        $item = DB::table('invoice_items')->where('tenant_id', 'acme')->first();
        DB::table('invoice_items')->where('id', $item->id)->update(['tenant_id' => 'globex']);
        $this->artisan('app:check-consistency')->assertExitCode(1);
    }
}
