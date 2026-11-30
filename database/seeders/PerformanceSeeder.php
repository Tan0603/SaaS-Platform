<?php

namespace Database\Seeders;

use App\Services\InvoiceCalculator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Large, consistent data set for the performance check (PLAN Phase 10).
 *
 * Per tenant (default: every tenant): ~500 customers, ~5,000 invoices, ~15,000 items, ~5,000 payments spread over
 * the last 24 months. Rows are built in PHP and written with chunked bulk DB::table()->insert() (1,000 rows per
 * statement), never one model at a time. Raw inserts bypass tenancy, so tenant_id is set explicitly on every row.
 *
 * Meant to run AFTER `migrate:fresh --seed`; it ADDS data on top of whatever exists (sequences continue after the
 * tenant's current maximum), so running it twice simply doubles the volume:
 *
 *     php artisan migrate:fresh --seed
 *     php artisan db:seed --class=PerformanceSeeder
 *
 * Consistency (verified by `php artisan app:check-consistency`):
 *  - line total = InvoiceCalculator::lineTotal(); subtotal = total = exact sum of the invoice's line totals;
 *  - issued and void invoices get a gap-free per-tenant sequence and number = invoice_prefix + 5-digit sequence;
 *    drafts have neither;
 *  - payments exist only on issued invoices; active payments sum to amount_paid_cents (never above the total),
 *    status follows (unpaid / partial / paid); a few voided payments are excluded from that sum;
 *  - issue_date <= due_date, paid_at between the issue date and today.
 */
class PerformanceSeeder extends Seeder
{
    private const CHUNK = 1000;

    private const METHODS = ['cash', 'bank_transfer', 'cheque', 'card', 'e_wallet'];

    private const TERMS = [14, 30, 30, 45, 60];

    private const ADJECTIVES = ['Prime', 'Apex', 'Golden', 'Sunrise', 'Bright', 'Metro', 'Pioneer', 'Summit', 'Eastern', 'Global', 'Swift', 'Harbour', 'Orchid', 'Delta', 'Nova'];

    private const NOUNS = ['Trading', 'Logistics', 'Holdings', 'Engineering', 'Resources', 'Supplies', 'Solutions', 'Foods', 'Marketing', 'Industries', 'Consulting', 'Builders'];

    private const DESCRIPTIONS = ['Consulting hours', 'Monthly subscription', 'Hardware supply', 'Installation service', 'Maintenance contract', 'Training session', 'Software licence', 'Delivery charge', 'Design work', 'Support package'];

    /** Quantities in hundredths (1.5 => 150). */
    private const QUANTITIES = [100, 100, 100, 200, 300, 150, 500, 1000, 250];

    /**
     * @param  int  $customers  new customers per tenant
     * @param  int  $invoices  new invoices per tenant (items and payments follow, roughly 3 and 1 per invoice)
     * @param  int  $days  invoices are issued within the last $days days
     * @param  list<string>|null  $tenantIds  limit to these tenants (null = all)
     */
    public function __construct(
        public int $customers = 500,
        public int $invoices = 5000,
        public int $days = 730,
        public ?array $tenantIds = null,
    ) {}

    public function run(): void
    {
        $tenants = DB::table('tenants')
            ->when($this->tenantIds !== null, fn ($query) => $query->whereIn('id', $this->tenantIds))
            ->orderBy('id')
            ->get(['id', 'invoice_prefix']);

        foreach ($tenants as $tenant) {
            $started = microtime(true);
            $counts = DB::transaction(fn () => $this->seedTenant($tenant->id, (string) $tenant->invoice_prefix));

            $this->command?->info(sprintf(
                '%s: %d customers, %d invoices, %d items, %d payments in %.1fs',
                $tenant->id, $counts['customers'], $counts['invoices'], $counts['items'], $counts['payments'],
                microtime(true) - $started,
            ));
        }
    }

    /** @return array{customers: int, invoices: int, items: int, payments: int} */
    private function seedTenant(string $tenantId, string $prefix): array
    {
        // The sequence belongs to the tenant: lock its row so two seeders (or an issue action) cannot race.
        DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();

        $customerIds = $this->insertCustomers($tenantId);
        if ($customerIds === []) {
            $customerIds = DB::table('customers')->where('tenant_id', $tenantId)->whereNull('deleted_at')->pluck('id')->all();
        }
        if ($customerIds === [] || $this->invoices < 1) {
            return ['customers' => count($customerIds), 'invoices' => 0, 'items' => 0, 'payments' => 0];
        }

        $calculator = app(InvoiceCalculator::class);
        $now = now();
        $today = today();
        $sequence = (int) DB::table('invoices')->where('tenant_id', $tenantId)->max('sequence');
        $ids = $this->reserveInvoiceIds($this->invoices);

        // Oldest first, so sequence numbers grow with the issue date like real numbering.
        $ages = array_map(fn () => random_int(0, $this->days - 1), range(1, $this->invoices));
        rsort($ages);

        $invoiceRows = $itemRows = $paymentRows = [];

        foreach ($ages as $i => $daysAgo) {
            $invoiceId = $ids[$i];
            $issueDate = $today->copy()->subDays($daysAgo);
            $dueDate = $issueDate->copy()->addDays(self::TERMS[array_rand(self::TERMS)]);
            $issuedAt = $this->capAt($issueDate->copy()->setTime(9, 0), $now);

            // Items and exact integer totals.
            $subtotal = 0;
            $count = $this->itemCount();
            for ($position = 1; $position <= $count; $position++) {
                $quantity = self::QUANTITIES[array_rand(self::QUANTITIES)];
                $unitPrice = random_int(1000, 150000);
                $line = $calculator->lineTotal($quantity, $unitPrice);
                $subtotal += $line;

                $itemRows[] = [
                    'tenant_id' => $tenantId,
                    'invoice_id' => $invoiceId,
                    'position' => $position,
                    'description' => self::DESCRIPTIONS[array_rand(self::DESCRIPTIONS)],
                    'quantity' => intdiv($quantity, 100).'.'.str_pad((string) ($quantity % 100), 2, '0', STR_PAD_LEFT),
                    'unit_price_cents' => $unitPrice,
                    'line_total_cents' => $line,
                    'created_at' => $issuedAt,
                    'updated_at' => $issuedAt,
                ];
            }

            $state = $this->state();
            $number = $invoiceSequence = null;
            if ($state !== 'draft') {
                $invoiceSequence = ++$sequence;
                $number = $prefix.str_pad((string) $invoiceSequence, 5, '0', STR_PAD_LEFT);
            }

            // Payments only on issued invoices.
            $paid = 0;
            if ($state === 'issued') {
                foreach ($this->paymentAmounts($subtotal, $daysAgo > 90) as $n => $amount) {
                    $paid += $amount;
                    $paidAt = $this->paymentDate($issueDate, $today, $n);
                    $paymentRows[] = $this->payment($tenantId, $invoiceId, $amount, $paidAt, voided: false);
                }

                if (random_int(1, 100) <= 3) {
                    $paymentRows[] = $this->payment($tenantId, $invoiceId, random_int(1, $subtotal), $this->paymentDate($issueDate, $today, 0), voided: true);
                }
            }

            $invoiceRows[] = [
                'id' => $invoiceId,
                'tenant_id' => $tenantId,
                'customer_id' => $customerIds[(int) floor(count($customerIds) * (random_int(0, 999) / 1000) ** 2)],
                'sequence' => $invoiceSequence,
                'number' => $number,
                'issue_date' => $issueDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'state' => $state,
                'status' => match (true) {
                    $paid <= 0 => 'unpaid',
                    $paid >= $subtotal => 'paid',
                    default => 'partial',
                },
                'subtotal_cents' => $subtotal,
                'total_cents' => $subtotal,
                'amount_paid_cents' => $paid,
                'issued_at' => $state === 'draft' ? null : $issuedAt,
                'voided_at' => $state === 'void' ? $this->capAt($issueDate->copy()->setTime(15, 0)->addDay(), $now) : null,
                'void_reason' => $state === 'void' ? 'Seed: raised by mistake' : null,
                'created_at' => $issuedAt,
                'updated_at' => $issuedAt,
            ];
        }

        $this->insertChunked('invoices', $invoiceRows);
        $this->insertChunked('invoice_items', $itemRows);
        $this->insertChunked('payments', $paymentRows);

        return [
            'customers' => $this->customers,
            'invoices' => count($invoiceRows),
            'items' => count($itemRows),
            'payments' => count($paymentRows),
        ];
    }

    /** @return list<int> ids of the newly inserted customers */
    private function insertCustomers(string $tenantId): array
    {
        if ($this->customers < 1) {
            return [];
        }

        $token = substr(md5(uniqid('', true)), 0, 6);
        $stamp = now();
        $rows = [];

        for ($i = 1; $i <= $this->customers; $i++) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'name' => self::ADJECTIVES[array_rand(self::ADJECTIVES)].' '.self::NOUNS[array_rand(self::NOUNS)]." #{$token}-{$i}",
                'email' => "customer{$i}.{$token}@perf.test",
                'phone' => '+60'.random_int(100000000, 199999999),
                'address' => random_int(1, 99).' Jalan Contoh '.random_int(1, 30).', Kuala Lumpur',
                'registration_no' => null,
                'payment_terms_days' => self::TERMS[array_rand(self::TERMS)],
                'created_at' => $stamp,
                'updated_at' => $stamp,
                // Every 50th customer is archived (their invoices stay).
                'deleted_at' => $i % 50 === 0 ? $stamp : null,
            ];
        }

        $this->insertChunked('customers', $rows);

        return DB::table('customers')
            ->where('tenant_id', $tenantId)
            ->where('email', 'like', "%.{$token}@perf.test")
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /**
     * Reserve ids from the invoices id sequence in ONE statement, so items and payments can reference them
     * before the invoices exist.
     *
     * @return list<int>
     */
    private function reserveInvoiceIds(int $count): array
    {
        $rows = DB::select("SELECT nextval(pg_get_serial_sequence('invoices', 'id')) AS id FROM generate_series(1, ?)", [$count]);

        return array_map(fn ($row) => (int) $row->id, $rows);
    }

    /** Mostly issued, a few drafts and void invoices. */
    private function state(): string
    {
        $roll = random_int(1, 100);

        return match (true) {
            $roll <= 5 => 'draft',
            $roll <= 9 => 'void',
            default => 'issued',
        };
    }

    /** 1 to 5 items, about 3 on average. */
    private function itemCount(): int
    {
        $roll = random_int(1, 100);

        return match (true) {
            $roll <= 10 => 1,
            $roll <= 35 => 2,
            $roll <= 65 => 3,
            $roll <= 85 => 4,
            default => 5,
        };
    }

    /**
     * Active payment amounts for an issued invoice (sum <= total). Old invoices are mostly settled, recent ones
     * mostly open, so a realistic share of the open ones is overdue.
     *
     * @return list<int>
     */
    private function paymentAmounts(int $total, bool $old): array
    {
        $roll = random_int(1, 100);
        [$paid, $partial] = $old ? [78, 8] : [30, 20];

        if ($roll <= $paid) {
            $paidInFull = $total;
        } elseif ($roll <= $paid + $partial) {
            $paidInFull = max(1, min($total - 1, intdiv($total * random_int(10, 90), 100)));
        } else {
            return [];
        }

        // One payment, or two that add up exactly.
        if (random_int(1, 100) <= 75 || $paidInFull < 2) {
            return [$paidInFull];
        }

        $first = max(1, min($paidInFull - 1, intdiv($paidInFull * random_int(30, 70), 100)));

        return [$first, $paidInFull - $first];
    }

    /** On or after the issue date, never in the future; later payments come after earlier ones. */
    private function paymentDate(Carbon $issueDate, Carbon $today, int $n): Carbon
    {
        $date = $issueDate->copy()->addDays(random_int(0, 20) + $n * random_int(5, 25));

        return $date->greaterThan($today) ? $today->copy() : $date;
    }

    /** @return array<string, mixed> */
    private function payment(string $tenantId, int $invoiceId, int $amount, Carbon $paidAt, bool $voided): array
    {
        $stamp = $this->capAt($paidAt->copy()->setTime(10, 0), now());

        return [
            'tenant_id' => $tenantId,
            'invoice_id' => $invoiceId,
            'amount_cents' => $amount,
            'paid_at' => $paidAt->toDateString(),
            'method' => self::METHODS[array_rand(self::METHODS)],
            'reference' => random_int(1, 100) <= 60 ? 'REF-'.random_int(100000, 999999) : null,
            'voided_at' => $voided ? $stamp : null,
            'void_reason' => $voided ? 'Seed: entered in error' : null,
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ];
    }

    private function capAt(Carbon $date, Carbon $max): Carbon
    {
        return $date->greaterThan($max) ? $max->copy() : $date;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insertChunked(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
