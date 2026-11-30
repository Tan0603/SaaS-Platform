<?php

namespace Tests\Feature\Tenancy;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Isolation sweep: logged in as tenant A, every route that takes an id (or an id-like parameter) is called with
 * tenant B's ids. Path parameters must give 404, ids in a body/query must be rejected, and B's rows must be untouched.
 * The route list is enumerated from the router: a new parameterised route that is not covered here fails the test.
 */
class CrossTenantRoutesTest extends TestCase
{
    use RefreshDatabase;

    private const B_TOTAL = 777000123;

    private const A_TOTAL = 11100;

    private Tenant $acme;

    private Tenant $globex;

    private User $userA;

    /** @var array<string, int> */
    private array $b = [];

    /** @var array<string, int> */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-24 12:00:00'));
        $this->acme = $this->createTenant('acme');
        $this->globex = $this->createTenant('globex');

        $this->a = $this->seedTenant($this->acme, self::A_TOTAL);
        $this->b = $this->seedTenant($this->globex, self::B_TOTAL);

        $this->userA = $this->actingAsTenantUser($this->acme);
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    /**
     * customer, draft invoice, issued unpaid invoice (distinctive total), issued invoice with a payment.
     *
     * @return array<string, int>
     */
    private function seedTenant(Tenant $tenant, int $total): array
    {
        $ids = $tenant->run(function () use ($total) {
            $customer = Customer::factory()->create();
            $draft = Invoice::factory()->create(['customer_id' => $customer->id]);
            $issued = Invoice::factory()->issued()->create(['customer_id' => $customer->id, 'issue_date' => '2026-10-01', 'due_date' => '2026-11-01']);
            $partial = Invoice::factory()->partial()->create(['customer_id' => $customer->id]);
            $payment = Payment::query()->where('invoice_id', $partial->id)->firstOrFail();

            Payment::withoutGlobalScopes()->where('invoice_id', $issued->id)->delete();
            Invoice::withoutGlobalScopes()->whereKey($issued->id)->update([
                'subtotal_cents' => $total, 'total_cents' => $total, 'amount_paid_cents' => 0, 'status' => 'unpaid',
            ]);

            return [
                'customer' => $customer->id,
                'draft' => $draft->id,
                'issued' => $issued->id,
                'partial' => $partial->id,
                'payment' => $payment->id,
            ];
        });
        tenancy()->end();

        return $ids;
    }

    /**
     * Route name => [method, uri, body]. Every id here belongs to tenant B.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function pathParameterRequests(): array
    {
        $b = $this->b;
        $customerBody = ['name' => 'Hijack', 'payment_terms_days' => 30];
        $invoiceBody = [
            'customer_id' => $this->a['customer'],
            'issue_date' => '2026-11-24',
            'due_date' => '2026-12-24',
            'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => '1.00']],
        ];

        return [
            'customers.show' => ['GET', "/customers/{$b['customer']}", []],
            'customers.edit' => ['GET', "/customers/{$b['customer']}/edit", []],
            'customers.update' => ['PUT', "/customers/{$b['customer']}", $customerBody],
            'customers.destroy' => ['DELETE', "/customers/{$b['customer']}", []],
            'customers.restore' => ['PATCH', "/customers/{$b['customer']}/restore", []],
            'customers.force-destroy' => ['DELETE', "/customers/{$b['customer']}/permanent", []],
            'invoices.show' => ['GET', "/invoices/{$b['issued']}", []],
            'invoices.edit' => ['GET', "/invoices/{$b['draft']}/edit", []],
            'invoices.update' => ['PUT', "/invoices/{$b['draft']}", $invoiceBody],
            'invoices.destroy' => ['DELETE', "/invoices/{$b['draft']}", []],
            'invoices.issue' => ['POST', "/invoices/{$b['draft']}/issue", []],
            'invoices.void' => ['POST', "/invoices/{$b['issued']}/void", ['reason' => 'Hijack']],
            'invoices.payments.store' => ['POST', "/invoices/{$b['issued']}/payments", ['amount' => '1.00', 'paid_at' => '2026-11-24', 'method' => 'cash']],
            'payments.void' => ['POST', "/payments/{$b['payment']}/void", ['reason' => 'Hijack']],
        ];
    }

    /**
     * Routes whose id arrives in the query string or body instead of the path (name => description).
     *
     * @return list<string>
     */
    private function bodyParameterRoutes(): array
    {
        return ['invoices.store', 'invoices.index', 'reports.outstanding'];
    }

    public function test_every_parameterised_route_is_covered_by_this_sweep(): void
    {
        $parameterised = collect(Route::getRoutes()->getRoutes())
            // Only the application's own controllers (framework and package routes such as storage/{path} are not ours).
            ->filter(fn ($route) => str_contains($route->uri(), '{') && str_starts_with($route->getActionName(), 'App\\'))
            ->map(fn ($route) => $route->getName() ?? $route->uri())
            ->values()
            ->all();

        $covered = array_keys($this->pathParameterRequests());

        $this->assertEqualsCanonicalizing(
            $covered,
            $parameterised,
            'A route with an id parameter is missing from (or no longer in) the cross-tenant sweep. Add it to pathParameterRequests().',
        );

        // The body/query routes must still exist.
        foreach ($this->bodyParameterRoutes() as $name) {
            $this->assertTrue(Route::has($name), "Route {$name} no longer exists.");
        }
    }

    public function test_tenant_b_ids_return_404_on_every_path_parameter_route_and_change_nothing(): void
    {
        $before = $this->snapshot();

        foreach ($this->pathParameterRequests() as $name => [$method, $uri, $body]) {
            $response = $this->call($method, $uri, $body);
            $this->assertSame(404, $response->getStatusCode(), "{$name} ({$method} {$uri}) must be 404 for another tenant's id.");
        }

        $this->assertSame($before, $this->snapshot(), "Tenant B's rows changed.");
    }

    public function test_tenant_b_ids_in_request_bodies_are_rejected(): void
    {
        $before = $this->snapshot();
        $item = [['description' => 'x', 'quantity' => 1, 'unit_price' => '1.00']];

        // invoices.store with B's customer
        $this->post('/invoices', [
            'customer_id' => $this->b['customer'], 'issue_date' => '2026-11-24', 'due_date' => '2026-12-24', 'items' => $item,
        ])->assertSessionHasErrors('customer_id');

        // invoices.update on A's own draft, moving it to B's customer
        $draftA = $this->a['draft'];
        $this->put("/invoices/{$draftA}", [
            'customer_id' => $this->b['customer'], 'issue_date' => '2026-11-24', 'due_date' => '2026-12-24', 'items' => $item,
        ])->assertSessionHasErrors('customer_id');

        // outstanding report filtered by B's customer
        $this->get('/reports/outstanding?customer_id='.$this->b['customer'])->assertSessionHasErrors('customer_id');

        // customer email uniqueness is per tenant: B's address does not block A, and A's request does not touch B
        $emailB = DB::table('customers')->where('id', $this->b['customer'])->value('email');
        $this->post('/customers', ['name' => 'Same email', 'email' => $emailB, 'payment_terms_days' => 30])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('tenant_id', 'acme')->where('customer_id', $this->b['customer'])->count());
        $this->assertSame($before, $this->snapshot(), "Tenant B's rows changed.");
    }

    public function test_invoice_list_filtered_by_another_tenants_customer_is_empty(): void
    {
        $page = $this->get('/invoices?customer_id='.$this->b['customer'])->assertOk()->viewData('page');

        $this->assertSame([], $page['props']['invoices']['data']);
        $this->assertStringNotContainsString((string) self::B_TOTAL, json_encode($page['props']));
    }

    public function test_dashboard_and_reports_contain_none_of_tenant_bs_amounts(): void
    {
        $b = (string) self::B_TOTAL;

        $dashboard = $this->get('/dashboard')->assertOk()->viewData('page')['props'];
        $this->assertStringNotContainsString($b, json_encode($dashboard));
        $this->assertSame(self::A_TOTAL, $dashboard['stats']['overdue_cents']);

        $this->assertStringNotContainsString($b, json_encode($this->get('/reports/sales?from=2026-11-01&to=2026-11-30')->assertOk()->viewData('page')['props']));
        $this->assertStringNotContainsString($b, json_encode($this->get('/reports/outstanding')->assertOk()->viewData('page')['props']));
        $this->assertStringNotContainsString($b, json_encode($this->get('/reports/customers')->assertOk()->viewData('page')['props']));

        $customers = $this->get('/reports/customers')->viewData('page')['props']['customers']['data'];
        $this->assertSame([$this->a['customer']], array_column($customers, 'id'));

        $payments = $this->get('/payments?include_voided=1')->assertOk()->viewData('page')['props']['payments']['data'];
        $this->assertNotContains($this->b['payment'], array_column($payments, 'id'));
    }

    /** @return array<string, string> a JSON dump of every tenant-B row, per table */
    private function snapshot(): array
    {
        $dump = [];

        foreach (['customers', 'invoices', 'invoice_items', 'payments', 'invoice_email_logs'] as $table) {
            $dump[$table] = DB::table($table)->where('tenant_id', 'globex')->orderBy('id')->get()->toJson();
        }

        return $dump;
    }
}
