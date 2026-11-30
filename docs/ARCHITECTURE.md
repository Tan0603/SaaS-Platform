# Architecture notes

Short design notes for the SaaS accounting system. Section numbers refer to [PLAN.md](../PLAN.md).

Contents: tenancy, request flow and layers, payments and locking, overdue, queued jobs, email idempotency, scheduler,
dashboard caching, reports, performance. The table definitions are in [ERD.md](ERD.md).

## Multi-tenancy

- **Model:** `stancl/tenancy` in single-database mode. Every business table has a `tenant_id` column, and every business
  model (`Customer`, `Invoice`, `InvoiceItem`, `Payment`, `InvoiceEmailLog`, `User`) uses `BelongsToTenant`: a global scope
  adds `WHERE tenant_id = <current tenant>` to every Eloquent query and relationship, and fills `tenant_id` on create.
- **Identification:** there is one site and one login page. After login, the `InitializeTenancyByUser` middleware reads
  `users.tenant_id` and initialises tenancy. It is prepended **before** `SubstituteBindings`, so route model binding
  (`{customer}`, `{invoice}`, `{payment}`) already carries the tenant scope: another company's id is a plain 404.
  Guest routes (login) run without tenancy so the login lookup can find any user; `users.email` is globally unique.
- **Validation:** `exists` / `unique` rules query the table directly and bypass the Eloquent scope, so each one adds
  `->where('tenant_id', tenant('id'))` (customer on an invoice, report customer filter, customer email uniqueness).
- **Raw SQL:** the few joins and sub-selects (customer summary, top customers chart, dashboard payments sub-select)
  repeat the tenant condition explicitly or start from a scoped model.
- **Jobs, scheduler, cache:** see the sections below (`QueueTenancyBootstrapper`, `tenants:run`, `CacheTenancyBootstrapper`).
- **Proof:** `tests/Feature/Tenancy/CrossTenantRoutesTest.php` calls every route that takes an id with another tenant's ids
  and expects 404 (it fails if a new parameterised route is added without being covered), and checks that the other
  tenant's rows are unchanged and that dashboard and reports never contain its amounts. `TenantIsolationTest`,
  `SendInvoiceEmailTest` and `MarkOverdueInvoicesTest` cover models, jobs and the scheduler.

## Request flow and layers

```
route (auth + InitializeTenancyByUser)
  -> Controller        thin: authorize (Policy), call one Action or Service, return an Inertia page or redirect
  -> FormRequest       validation only; tenant-scoped exists/unique; money strings checked, never floats
  -> Data object       typed input (money converted to integer cents)
  -> Action            ONE business write inside DB::transaction (row lock when money moves)
  -> Service           calculations (InvoiceCalculator) and read-only SQL (dashboard, reports)
  -> Model             BelongsToTenant, scopes, accessors, recalculatePaymentState()
  -> PostgreSQL        FKs, UNIQUE and CHECK constraints are the last line of defence
after commit: Observers flush the dashboard cache; the issue action dispatches the email job
```

The server always recalculates line totals, subtotal and total from the items (`InvoiceCalculator`); totals sent by the
browser are not even in the validated input.

## Payments and locking

Overpayment is blocked in three layers:

1. **Validation** (`StorePaymentRequest`): friendly field error from the stored balance (can be stale).
2. **Locked check** (`RecordPaymentAction`): inside `DB::transaction`, the invoice row is read with `lockForUpdate()`, the
   paid amount is re-summed from non-voided payments, and the new amount is compared with the real balance. A concurrent
   payment on the same invoice waits for the lock and then sees the updated balance. Only issued, unpaid invoices accept
   payments. `VoidPaymentAction` takes the locks in the same order (invoice first, then payment), so they cannot deadlock.
3. **Database:** `CHECK (amount_paid_cents BETWEEN 0 AND total_cents)` and `CHECK (amount_cents > 0)` reject anything the
   code missed. `PaymentConcurrencyTest` races two payments and attacks the constraint directly.

`amount_paid_cents` and `status` are written by one method only, `Invoice::recalculatePaymentState()`, which sums the
non-voided payments from the database (never trusts the stored copy). Payments are voided (`voided_at`), never deleted,
and an invoice with active payments cannot be edited or voided.

## Why "overdue" is computed, not stored

An invoice has two independent fields:

| Field | Values | Written by |
|---|---|---|
| `state` | `draft`, `issued`, `void` | issue / void actions |
| `status` | `unpaid`, `partial`, `paid` | `Invoice::recalculatePaymentState()` only |

**Overdue is neither.** It is a fact about *today*:

```
overdue  =  state = 'issued'  AND  due_date < today  AND  status != 'paid'
```

### The problem with storing it

If `status = 'overdue'` were saved in the database, it would be true only until something changes, and nothing
changes it at midnight except a job:

1. **It goes stale.** An invoice due yesterday stays `unpaid` until the scheduler runs. If the scheduler is late,
   down, or fails for one tenant, the dashboard and reports show wrong numbers. "Invoice state logic is unreliable"
   is an automatic fail.
2. **It needs a transition back.** A payment on an overdue invoice must move it to `partial` or `paid`, and a voided
   payment must move it back. That is a second writer of `status`, which breaks the rule that
   `recalculatePaymentState()` is the only writer.
3. **It mixes two questions.** "How much has been paid?" (`status`) and "is it late?" (a date comparison) have
   different inputs. One column cannot hold both without losing the payment state (a late *partial* invoice would
   have to forget that it is partial).

### What we do instead

The database stores only facts that do not depend on the current date (`state`, `status`, `due_date`, amounts).
"Overdue" is derived every time it is read, in the two places it is needed, and both use the same rule:

| Where | Code | Used for |
|---|---|---|
| SQL | `Invoice::scopeOverdue()` | invoice list filter, dashboard totals, reports, the daily reminder job |
| PHP | `Invoice::is_overdue` accessor and `display_status` | status badge on a single row |

`OverdueLogicTest` checks that the scope and the accessor always agree, and `travelTo()` is used to prove the
boundary: on the due date itself the invoice is **not** overdue, the next day it **is**.

The list filters mirror the badge. `display_status` shows `overdue` instead of `unpaid`/`partial`, so the
`unpaid` and `partial` filters (`Invoice::scopeWithDisplayStatus()`) exclude overdue invoices and the `overdue`
filter returns exactly the rows that show the Overdue badge.

### What the daily job is for

The scheduled command never decides what is overdue. It runs once per tenant, asks
`Invoice::overdue()` the same question as everyone else, and for invoices not yet notified it records
`overdue_notified_at` and queues a reminder email. That timestamp only prevents sending the reminder twice. It is
not the truth: an invoice is overdue because of its dates and payments, whether or not the job has run.

### Consequences

- A payment never has to "un-overdue" anything: `recalculatePaymentState()` updates `amount_paid_cents` and
  `status`, and the next read of the scope or accessor is already correct.
- Paying in full, partially, or voiding a payment all move the invoice in and out of overdue without extra code.
- Drafts and void invoices are never overdue, because the rule starts with `state = 'issued'`.
- The index `(tenant_id, state, status, due_date)` on `invoices` serves the overdue query.

## How queued jobs keep the tenant context

A queue worker has no logged-in user and no request, so nothing tells it which company a job belongs to. We use
stancl's `QueueTenancyBootstrapper` (enabled in `config/tenancy.php`):

1. **Dispatch.** When a job is dispatched while a tenant is initialised, the bootstrapper adds `tenant_id` to the
   job payload (the `jobs` row / Redis entry).
2. **Work.** Before the worker runs `handle()`, the `JobProcessing` listener initialises that tenant; after the job
   (success or failure) it ends tenancy again. Each job therefore starts in its own tenant and leaves none behind.
3. **Inside the job.** `Invoice::find()` is filtered by `BelongsToTenant`, so a job holding an id from another
   tenant finds nothing and exits. Jobs carry plain ids (`int $invoiceId`), never serialized models.

`SendInvoiceEmail` is dispatched with `->afterCommit()`, and always from inside tenancy (a `PendingDispatch` pushes
when it is destroyed, so it must be consumed in the tenant's scope). Tests cover this with a real database queue:
dispatch in tenant A, end tenancy, run `queue:work --once`, and assert the mail was built for A.

`ShouldBeUnique` is kept: its lock key is `"{tenant}:{invoice}:{event}"`, so tenants cannot block each other, and it
is released by the worker (which has the tenant initialised, so the key matches). `uniqueFor` is one hour so a lock
left by a dispatch whose transaction rolled back cannot block the invoice forever. It is only an optimisation; the
database is what guarantees "once".

## Email idempotency

Exactly one email per `(tenant, invoice, event)` is enforced by the database, not by the queue:

- `invoice_email_logs` has `UNIQUE (tenant_id, invoice_id, event)`.
- The job claims the slot with `INSERT ... ON CONFLICT DO NOTHING`, then, in a transaction, locks that row
  (`FOR UPDATE`). If `sent_at` is set it exits; otherwise it sends the mail and sets `sent_at`.
- Duplicate dispatch or two workers at once: the second waits for the row lock, sees `sent_at`, and exits.
- Crash or SMTP error before `sent_at` is written: the transaction rolls back (or leaves `sent_at` null), so the
  retry (`$tries = 5`, backoff 10 s / 60 s / 300 s) sends it. The one unavoidable gap is a crash after SMTP accepted
  the mail but before the commit, which gives at-least-once delivery in that rare case.
- The job re-checks the invoice at run time: drafts and void invoices never email, and an overdue reminder is
  skipped if the invoice was paid in the meantime.

## The scheduler runs per tenant

The daily command `invoices:mark-overdue` is scheduled as:

```php
Schedule::command('tenants:run invoices:mark-overdue')->dailyAt('00:05')->withoutOverlapping()->onOneServer();
```

`tenants:run` loops over every tenant, initialises it, runs our command, and ends tenancy before the next one, so
`Invoice::overdue()` only ever sees one tenant's invoices. The command refuses to run (exit code 1) when tenancy is
not initialised, so a direct `php artisan invoices:mark-overdue` cannot touch every tenant by accident.

For each overdue invoice without `overdue_notified_at` it stamps that column and queues one overdue email job.
It never changes `status`: overdue stays computed. The `overdue_notified_at` marker (plus the unique log row) makes
the daily run safe to repeat.

## Dashboard caching

The dashboard shows four numbers per tenant, all from one SQL statement (`DashboardStatsService`, `FILTER` aggregates
plus a tenant-scoped payments sub-select; no PHP loops). Only issued invoices and non-voided payments count; drafts,
void invoices and voided payments never do.

| Number | Definition |
|---|---|
| Revenue this month | sum of non-voided payments with `paid_at` in the current calendar month (cash basis) |
| Outstanding | sum of `total - paid` of issued invoices that are not paid |
| Paid | sum of `total` of issued paid invoices |
| Overdue | outstanding balance of issued, not-paid invoices with `due_date < today` (same rule as `Invoice::overdue()`) |

Dates are computed in PHP and bound as parameters (not `CURRENT_DATE`), so the dashboard and the invoice list always
agree, including under `travelTo()` in tests.

**Cache.** `DashboardCache` stores the result (cards and charts together) for 10 minutes under `dashboard:data:<today>`. `CacheTenancyBootstrapper`
tags every call with the current tenant, so Acme and Globex never share an entry. The date in the key makes the overdue
number change at midnight without any job. With no tenant initialised nothing is cached or flushed.

**Invalidation.** `InvoiceObserver` and `PaymentObserver` (created / updated / deleted) call
`DB::afterCommit(fn () => DashboardCache::flush())`. Waiting for the commit matters: flushing inside the transaction
would let a concurrent request re-cache the old numbers before the new ones are visible, and a rolled-back change
would flush for nothing. `flush()` forgets today's key only (older dated keys expire by TTL), which is why a version
counter was not needed. `invoices:mark-overdue` uses `saveQuietly()` (no observers), so it flushes explicitly.
Remaining gap: a request that read the database just before a commit and writes the cache just after the flush can
keep slightly old numbers until the 10-minute TTL ends.

**Charts.** `DashboardChartsService` adds three charts to the same cached payload (`{stats, charts}`), so one flush
invalidates cards and charts together. Each is one grouped SQL statement on the tenant-scoped models; the only PHP loop
is over the 12 month buckets (zero-filling). Drafts, void invoices and voided payments are excluded everywhere.

| Chart | Definition |
|---|---|
| Invoiced vs collected | last 12 calendar months (this month and the 11 before): `SUM(total)` of issued invoices by `issue_date`, and `SUM(amount)` of non-voided payments by `paid_at`, `GROUP BY date_trunc('month', ...)` |
| Invoices by status | issued invoices in four non-overlapping groups, exactly like the badges / list filters: overdue (past due, not paid), paid, and unpaid / partial that are not overdue (one `FILTER` query; count and sum of totals) |
| Top 5 customers | `SUM(total - paid)` of issued, not-paid invoices per customer (archived customers included), largest first; the customers join repeats `tenant_id` |

**Live refresh.** `Dashboard.vue` uses Inertia's `usePoll(30000)` to reload only the `stats`, `charts` and `month` props
every 30 seconds (paused while the tab is hidden). The server answers from the cache, so polling is cheap; a new
payment or invoice flushes the cache and shows up on the next poll. The page shows both the data time and the last check.

## Reports

Three read-only reports (`App\Services\Reports\*`, served by `ReportController`). Every number is a SQL `SUM` / `COUNT`
(with `FILTER`); the only PHP work is shaping rows for Inertia. All use the tenant-scoped Eloquent models, so each query
carries `tenant_id = <current tenant>`; the one raw join (customers to invoices) repeats the tenant condition on the
invoices side explicitly. Drafts, void invoices and voided payments never count (`state = 'issued'`;
`amount_paid_cents` is written by `recalculatePaymentState()` from non-voided payments only). "Today" is bound from PHP,
never `CURRENT_DATE`, so tests can freeze time. Money stays in integer cents. The existing indexes
(`tenant_id, issue_date`; `tenant_id, state, status, due_date`; `tenant_id, customer_id`) cover these queries.

| Report | Definition |
|---|---|
| Sales | issued invoices with `issue_date` in `[from, to]` (both inclusive; default = current month; max 2 years), grouped by `date_trunc('month', issue_date)`. Billed = `SUM(total)`, collected = `SUM(amount_paid)` of those same invoices (so a payment is attributed to the invoice's issue month, not its payment date), outstanding = billed - collected; plus a grand total row |
| Outstanding | issued, status not paid, balance > 0; filters: customer (tenant-scoped `exists`), overdue only. Aging by `today - due_date`: Current (<= 0, includes due today), 1-30, 31-60, 61-90, 90+ (> 90), one `FILTER` query; list ordered by due date, paginated, customer eager loaded |
| Customer summary | `customers LEFT JOIN invoices` (issued, optional `issue_date` range) `GROUP BY customer`: count, billed, paid, balance, overdue (unpaid balance with `due_date < today`). Sort column and direction come from a whitelist (validation rejects anything else). Customers with no invoices show zeros; archived customers only appear if they have invoices in range |

## Performance

Measured on the **test database** (`saas_platform_testing`, PostgreSQL 18 in Docker, Windows host, `APP_ENV=local`,
Redis cache, strict mode on). The dev database was never touched.

**Data (per tenant, 2 tenants):** about 515 customers, 5,060 invoices, 15,400 items, 4,700 payments (about 140 voided
per tenant), spread over the last 24 months. Per tenant about 3,200 paid, 900 unpaid, 450 partial, 230 draft, 215 void,
and about 1,200 overdue invoices (computed). `PerformanceSeeder` builds arrays in PHP and writes them with chunked bulk
`DB::table()->insert()` (1,000 rows per statement); invoice ids are reserved with one `nextval(...) FROM generate_series`
statement so items and payments can reference them. It sets `tenant_id` on every row, uses `InvoiceCalculator::lineTotal()`
for line totals, continues the gap-free per-tenant sequence, and runs in one transaction per tenant.
**Seeder time: 9.3 s for both tenants** (about 50,000 rows in total), including artisan boot.

**Consistency:** `php artisan app:check-consistency` runs 13 set-based SQL checks across all tenants and prints counts
only (exit code 1 if any count is above 0): totals vs items, line totals, `amount_paid_cents` vs active payments,
status vs amounts, overpaid, missing/extra numbers, sequence gaps, payments on non-issued invoices, payments before the
issue date, and `tenant_id` mismatches (items vs invoice, payments vs invoice, invoice vs customer).
Result after the performance seed: **all 13 checks 0**.

### Timings (acme, ~5,000 invoices)

"App time" is measured in-process (HTTP kernel, boot excluded, median of 5 warm runs; the "first" run includes
framework warm-up). "Wall" is `curl` against the PHP built-in server **with OPcache enabled**, 5 runs (the plain
`php artisan serve` without OPcache costs about 0.35 to 0.45 s per request for every route, even `/up`, so that number
measures bootstrapping, not the application). "DB" is the sum of query times for the page.

| Page | Queries | DB | App time (median) | Wall, OPcache |
|---|---|---|---|---|
| Dashboard, cold cache (all queries) | 5 | 29 ms | 46 ms (first run 244 ms) | not measured |
| Dashboard, warm cache (Redis) | 0 | 0 ms | 6 ms | about 65 ms (floor `/up`: 30 ms) |
| Customers (list / search / page 20) | 2 | 6 to 14 ms | 14 to 17 ms | 60 to 75 ms |
| Invoices (list / overdue / deep page 200) | 4 | 10 to 12 ms | 39 to 56 ms | 85 to 140 ms |
| Invoice show | 7 | 25 ms | 42 ms | 75 to 85 ms |
| Payments (list / page 100 / filtered) | 4 | 13 to 16 ms | 16 to 30 ms | 70 to 150 ms |
| Sales report (default / 2 years) | 2 | 5 to 12 ms | 13 to 21 ms | 65 to 120 ms |
| Outstanding report (all / overdue) | 5 | 16 to 18 ms | 46 to 58 ms | 95 to 120 ms |
| Customer summary report | 2 | 10 to 15 ms | 18 to 21 ms | 75 to 130 ms |

Targets: every page under 300 ms (met, worst wall time about 150 ms), cached dashboard under 50 ms (met, 6 ms of
application time). No lazy-loading exceptions: every page above returned 200 with `Model::shouldBeStrict()` on, and
query counts do not grow with the page contents.

### EXPLAIN (ANALYZE, BUFFERS) findings

Every statement executes in under 6 ms; most are under 1 ms.

- Filters, sorts and pagination use the composite indexes: `invoices (tenant_id, issue_date)` for the invoice list and
  date range (backward index scan, the page is read in about 0.05 ms), `(tenant_id, state, status, due_date)` for the
  overdue and paid filters and their counts (index only scans), `(tenant_id, customer_id)` for customer filters, the
  customer invoice counts and the outstanding report, `payments (tenant_id, paid_at)` for the payments list and the
  dashboard month sums, `payments (tenant_id, invoice_id)` and `invoice_items (invoice_id)` for the invoice page,
  `customers (tenant_id, name)` for the customer list.
- Remaining **Seq Scans are legitimate**: the dashboard `FILTER` aggregate, the status breakdown and the all-time
  customer summary read about 90 % of the tenant's invoices (4,592 of about 10,100 rows in the table), and the unfiltered
  payments count reads about half of the table; the planner is right that an index would not be cheaper. At this size
  each costs 2 to 5 ms, and the dashboard result is cached per tenant anyway.
- **No index was added**: no hot query was missing an index, so no new migration was needed.
- Not a database problem but noted: `invoices/Index` loads the customer filter dropdown unpaginated
  (`id, name` of all 515 customers, 0.7 ms, 515 rows in the page props). It is fine at this size; a search-as-you-type
  picker would be the next step for much larger customer lists.

### How to reproduce

```bash
# Use the TEST database only (the seeder adds data on top; run it right after a fresh migrate).
# There is no .env.testing, so point the process at the test DB with environment variables:
export DB_DATABASE=saas_platform_testing CACHE_PREFIX=perfcheck_
php artisan migrate:fresh --seed --force
php artisan db:seed --class=PerformanceSeeder --force   # ~500 customers / 5,000 invoices per tenant
php artisan app:check-consistency                       # must print "0 bad rows"
```

For timings, log in as `admin@acme.test`, run the app with OPcache (`php -d zend_extension=opcache -d
opcache.enable_cli=1 -S ...` from `public/` with Laravel's `server.php`) and time the pages with `curl -w '%{time_total}'`;
for plans, capture the SQL with `DB::listen` and run `EXPLAIN (ANALYZE, BUFFERS)` on it. `php artisan test` rebuilds the
test database (RefreshDatabase), which removes the performance data. For production, enable `config:cache`,
`route:cache`, `view:cache` and OPcache (PLAN P11).
