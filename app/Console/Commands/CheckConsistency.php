<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Admin / integrity tool: counts rows that break an accounting invariant, across ALL tenants, with set-based SQL.
 * It prints counts only (never row data), so it cannot leak anything, and exits non-zero when any count is above 0.
 */
class CheckConsistency extends Command
{
    protected $signature = 'app:check-consistency';

    protected $description = 'Count rows that break invoice, payment and tenant integrity rules (exits 1 when any are found)';

    public function handle(): int
    {
        $rows = [];
        $bad = 0;

        foreach ($this->checks() as $label => $sql) {
            $count = (int) DB::selectOne("SELECT COUNT(*) AS n FROM ($sql) AS q")->n;
            $bad += $count;
            $rows[] = [$label, $count, $count === 0 ? 'ok' : 'FAIL'];
        }

        $this->table(['Check', 'Bad rows', 'Result'], $rows);

        if ($bad > 0) {
            $this->error("Consistency check failed: {$bad} bad row(s).");

            return self::FAILURE;
        }

        $this->info('Consistency check passed: 0 bad rows.');

        return self::SUCCESS;
    }

    /**
     * Each statement selects the offending rows (one row per problem).
     *
     * @return array<string, string>
     */
    private function checks(): array
    {
        $itemSums = 'SELECT invoice_id, SUM(line_total_cents) AS items_total FROM invoice_items GROUP BY invoice_id';
        $paymentSums = 'SELECT invoice_id, SUM(amount_cents) AS paid FROM payments WHERE voided_at IS NULL GROUP BY invoice_id';

        return [
            'Invoice subtotal/total differs from the sum of its items' => "
                SELECT i.id FROM invoices i
                LEFT JOIN ($itemSums) s ON s.invoice_id = i.id
                WHERE i.subtotal_cents <> COALESCE(s.items_total, 0) OR i.total_cents <> i.subtotal_cents",

            'Item line total differs from round(quantity x unit price)' => '
                SELECT id FROM invoice_items
                WHERE line_total_cents <> FLOOR(quantity * unit_price_cents + 0.5)',

            'amount_paid_cents differs from the sum of active payments' => "
                SELECT i.id FROM invoices i
                LEFT JOIN ($paymentSums) p ON p.invoice_id = i.id
                WHERE i.amount_paid_cents <> COALESCE(p.paid, 0)",

            'Status does not match amount paid vs total' => "
                SELECT id FROM invoices
                WHERE status <> CASE
                    WHEN amount_paid_cents <= 0 THEN 'unpaid'
                    WHEN amount_paid_cents >= total_cents THEN 'paid'
                    ELSE 'partial' END",

            'Invoice paid more than its total' => '
                SELECT id FROM invoices WHERE amount_paid_cents > total_cents',

            'Issued or void invoice without number or sequence' => "
                SELECT id FROM invoices WHERE state <> 'draft' AND (number IS NULL OR sequence IS NULL)",

            'Draft invoice with number or sequence' => "
                SELECT id FROM invoices WHERE state = 'draft' AND (number IS NOT NULL OR sequence IS NOT NULL)",

            'Tenant whose invoice sequence has gaps' => '
                SELECT tenant_id FROM invoices WHERE sequence IS NOT NULL
                GROUP BY tenant_id HAVING MAX(sequence) <> COUNT(sequence)',

            'Active payment on a draft or void invoice' => "
                SELECT p.id FROM payments p JOIN invoices i ON i.id = p.invoice_id
                WHERE p.voided_at IS NULL AND i.state <> 'issued'",

            'Payment dated before its invoice issue date' => '
                SELECT p.id FROM payments p JOIN invoices i ON i.id = p.invoice_id
                WHERE p.paid_at < i.issue_date',

            'Invoice item tenant differs from its invoice tenant' => '
                SELECT it.id FROM invoice_items it JOIN invoices i ON i.id = it.invoice_id
                WHERE it.tenant_id <> i.tenant_id',

            'Payment tenant differs from its invoice tenant' => '
                SELECT p.id FROM payments p JOIN invoices i ON i.id = p.invoice_id
                WHERE p.tenant_id <> i.tenant_id',

            'Invoice tenant differs from its customer tenant' => '
                SELECT i.id FROM invoices i JOIN customers c ON c.id = i.customer_id
                WHERE i.tenant_id <> c.tenant_id',
        ];
    }
}
