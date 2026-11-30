# SaaS Accounting System

A simplified multi-tenant accounting application. Each company (tenant) manages its own **customers**, **invoices** and
**payments**, and sees its own dashboard and reports. Data is strictly isolated per tenant.

Stack: Laravel 12, Vue 3 + Inertia (TypeScript, Tailwind, shadcn-vue), PostgreSQL 18, Redis (cache, queue, sessions),
`stancl/tenancy` in single-database mode, Mailpit for local email, Docker for the services.

- Design notes: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md)
- Database schema (ERD, constraints, indexes): [docs/ERD.md](docs/ERD.md)
- Build plan and business rules: [PLAN.md](PLAN.md)

## Requirements

| Tool | Version |
|---|---|
| PHP | 8.2 or newer (developed on 8.4), with the `pdo_pgsql` extension. Redis is reached through `predis` (pure PHP), so no Redis extension is needed |
| Composer | 2.x |
| Node.js + npm | Node 20 or newer (developed on Node 26) |
| Docker (with Compose) | any recent version; it only runs PostgreSQL, Redis and Mailpit |

Laravel, the queue worker, the scheduler and Vite run on your machine; Docker runs only the services.

## Setup

```bash
git clone <repository-url> saas-accounting
cd saas-accounting

cp .env.example .env            # defaults already match the Docker services below
composer install
npm install
php artisan key:generate

docker compose up -d --wait     # PostgreSQL 18, Redis, Mailpit (compose project "saas-accounting")
php artisan migrate --seed      # schema + two demo companies with demo data

npm run dev                     # app server + queue worker + scheduler + Vite (see below)
```

Then open **http://localhost:8000**.

| What | Address |
|---|---|
| App | http://localhost:8000 |
| Mailpit (inbox for invoice emails) | http://localhost:8025 |
| PostgreSQL | `127.0.0.1:5432`, user `postgres`, no password (local use only), databases `saas_platform` and `saas_platform_testing` |
| Redis | `127.0.0.1:6379` |

**Databases.** The first `docker compose up` creates `saas_platform` (the app) and, through
`docker/postgres/init/01-create-testing-db.sql`, `saas_platform_testing` (the test suite). If your Postgres volume already
existed before that script, create it by hand once:
`docker compose exec postgres psql -U postgres -c "CREATE DATABASE saas_platform_testing"`.

**Demo logins** (password `password` for both). Each user belongs to one company and sees only that company's data:

| User | Company |
|---|---|
| `admin@acme.test` | Acme Sdn Bhd |
| `admin@globex.test` | Globex Sdn Bhd |

The demo seed gives each company 15 customers and 60 invoices over the last 12 months (drafts, unpaid, partial, paid,
overdue, void, a few voided payments).

### Optional: large data set (performance check)

```bash
php artisan db:seed --class=PerformanceSeeder   # adds ~500 customers, ~5,000 invoices, ~15,000 items, ~5,000 payments per company
php artisan app:check-consistency               # re-derives totals, balances and statuses in SQL; must print "0 bad rows"
```

The seeder writes with chunked bulk inserts (about 10 seconds for both companies) and keeps every number consistent. It
adds data on top of what exists, so run it once after `migrate --seed`. Measurements are in the Performance section of
[docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## What `npm run dev` starts

`npm run dev` (also `composer dev`) runs `docker compose up -d --wait`, prints the URLs, and then starts four processes with
`concurrently`:

| Process | Command |
|---|---|
| server | `php artisan serve` (port 8000) |
| queue worker | `php artisan queue:listen --tries=1` (Redis queue; sends the invoice emails) |
| scheduler | `php artisan schedule:work` |
| Vite | `vite` (hot reload) |

To run them separately: `php artisan serve`, `php artisan queue:work` (or `queue:listen`), `php artisan schedule:work`, `npm run dev:vite`.

**Scheduler.** The only scheduled task is registered in `routes/console.php`:
`php artisan tenants:run invoices:mark-overdue` every day at 00:05. `tenants:run` initialises each company in turn, so the
command only ever sees one company's invoices. In production, run `php artisan schedule:run` every minute from cron (or keep
`schedule:work` running). You can trigger it by hand with `php artisan tenants:run invoices:mark-overdue`; running
`php artisan invoices:mark-overdue` directly refuses to run without a tenant.

## Tests and code quality

```bash
php artisan test            # feature + unit tests
vendor/bin/pint --test      # code style check (vendor/bin/pint fixes it)
npm run build               # production frontend build
npx vue-tsc --noEmit        # TypeScript check of the Vue code
npm run lint                # ESLint (fixes what it can); npm run format:check for Prettier
php artisan app:check-consistency
```

`phpunit.xml` points the tests at the PostgreSQL database `saas_platform_testing` (not SQLite, so row locks and `CHECK`
constraints are real) and uses `RefreshDatabase`, so your `saas_platform` data is never touched. It also sets the array
cache, array mail and the synchronous queue. A few tests use the real Redis store and a database queue; keep the Docker
services running while testing.

Tests cover authentication, invoice creation, payment processing (partial, full, overpayment rejected, concurrent
payments), overdue logic, the scheduler, queued email idempotency and tenant context, dashboard cache invalidation,
reports, and a cross-tenant sweep of every route that takes an id.

## Features (mapped to the assessment spec)

| Spec item | Where |
|---|---|
| Authentication (login / logout) | Laravel Vue starter kit login; registration and password reset are disabled, accounts are provisioned per company |
| Customers CRUD (name, email, phone, address) | `/customers`; a customer with invoices is archived (soft delete) and can be restored, one without can be deleted permanently |
| Invoices with multiple items; server-side subtotal and total; issue/due date; status | `/invoices`; drafts are editable, *Issue* assigns the number (`IV-00001`) and emails the customer, issued invoices are voided, never deleted |
| Payments, partial payments, no overpayment, automatic status | payment form on the invoice page and the `/payments` screen; payments are voided, never deleted |
| Overdue computed | `Invoice::overdue()` scope and `is_overdue` accessor; nothing stores "overdue" |
| Dashboard (tenant-scoped) | `/dashboard`: month revenue, outstanding, paid, overdue, plus three charts |
| Reports | `/reports/sales` (date range), `/reports/outstanding` (receivables aging), `/reports/customers` (customer invoice summary) |
| Multi-tenancy with `stancl/tenancy` | models, relationships, validation, queued jobs, scheduler and cache are all tenant-scoped |
| Redis queue, idempotent email jobs | `SendInvoiceEmail` (issued and overdue reminder emails) |
| Redis cache, per-tenant dashboard cache with invalidation | `DashboardCache` |
| Daily overdue task | `tenants:run invoices:mark-overdue` |
| Tests, factories, database refresh | `tests/`, `database/factories/` |
| Seeding at volume | `PerformanceSeeder` |
| UI states | every page handles loading, error and empty states |

### Metric definitions

Only **issued** invoices and **non-voided** payments count anywhere. Drafts, void invoices and voided payments are excluded.
Money is integer cents everywhere.

**Dashboard** (`DashboardStatsService`, one SQL statement):

| Number | Definition |
|---|---|
| Revenue this month | sum of payments with `paid_at` in the current calendar month (cash basis) |
| Outstanding | sum of `total - paid` of issued invoices that are not fully paid |
| Paid | sum of `total` of issued invoices that are fully paid |
| Overdue | outstanding balance of issued, not-paid invoices with `due_date < today` |

**Reports** (`app/Services/Reports/*`, all `SUM` / `COUNT` / `GROUP BY` in SQL):

| Report | Definition |
|---|---|
| Sales | issued invoices with `issue_date` in the range (both ends inclusive; default is the current month, maximum 2 years), grouped by month. **Billed** = sum of totals. **Collected** = amount paid so far against those same invoices, so a payment is attributed to the month the invoice was issued, not the month it was paid. **Outstanding** = billed - collected |
| Outstanding / aging | issued, not-paid invoices with a balance, bucketed by days past due: Current (not yet due or due today), 1-30, 31-60, 61-90, 90+. Filters: customer, overdue only |
| Customer summary | per customer (optional issue-date range): invoice count, billed, paid, balance, and overdue (unpaid balance of invoices past due). Customers without invoices show zeros |

## Key design decisions

- **Tenancy by user.** There is one site and one login page. The tenant is read from `users.tenant_id` by the
  `InitializeTenancyByUser` middleware, which runs before route model binding. Every model uses `BelongsToTenant` and has a
  `tenant_id` column (including `invoice_items`, `payments` and `invoice_email_logs`), so another company's id is a 404.
  Validation `exists` / `unique` rules are explicitly tenant-scoped because they bypass the Eloquent scope.
- **Integer cents.** Money is stored as `bigint` cents and parsed from strings; floats are never used. The server recalculates
  line totals, subtotal and total from the items and ignores any totals sent by the browser.
- **Overdue is computed, not stored.** `status` holds the payment state only (`unpaid`, `partial`, `paid`); a stored "overdue"
  would go stale at midnight. Overdue = `state = issued AND due_date < today AND status <> paid`, evaluated by a model scope and
  accessor. The daily job only records `overdue_notified_at` and queues one reminder email (see
  [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md)).
- **Overpayment is blocked three times.** (1) `StorePaymentRequest` gives a friendly field error; (2) `RecordPaymentAction`
  re-checks the balance inside a transaction after `lockForUpdate()` on the invoice row, so racing payments are serialised;
  (3) the database enforces `CHECK (amount_paid_cents BETWEEN 0 AND total_cents)`.
- **One writer.** `amount_paid_cents` and `status` are written only by `Invoice::recalculatePaymentState()`, which sums the
  non-voided payments from the database.
- **Idempotent email job.** `SendInvoiceEmail` claims a row in `invoice_email_logs` with a unique key
  `(tenant_id, invoice_id, event)`, locks it, sends, then sets `sent_at`; a retry after a crash sends, a duplicate does nothing.
  It is also `ShouldBeUnique` (per tenant), dispatched `afterCommit`, and refuses to run without a tenant context.
  `QueueTenancyBootstrapper` restores the right tenant inside the worker.
- **Per-tenant dashboard cache.** Redis, tagged per tenant by `CacheTenancyBootstrapper`, keyed by date, 10-minute TTL. The
  invoice and payment observers flush it after commit.
- **Scheduler per tenant.** `tenants:run` runs the overdue command once per company.
- **Business flow.** Modelled on Bukku: draft -> issued -> void, numbers assigned at issue time, payments voided rather than
  deleted, customers archived rather than deleted. Customer credit for overpayments and multi-invoice payments are out of
  scope (overpayment is rejected, as the spec requires).

## Performance

No N+1 queries (eager loading, and `Model::shouldBeStrict()` throws on lazy loading in development and tests), every list is
paginated, all totals come from SQL aggregates, foreign keys and `(tenant_id, ...)` lookup columns are indexed, and the
dashboard is cached per tenant. With about 5,000 invoices per tenant every page responds in under 300 ms and the cached
dashboard in a few milliseconds. Details, timings and `EXPLAIN` findings: the Performance section of
[docs/ARCHITECTURE.md](docs/ARCHITECTURE.md). For production also run `config:cache`, `route:cache`, `view:cache`, enable
OPcache, set `APP_DEBUG=false` and prefer the `phpredis` extension over `predis`.

## Project structure

```
app/
  Actions/{Invoices,Payments}/   one business write each, inside a transaction (CreateInvoiceAction, RecordPaymentAction, ...)
  Console/Commands/              invoices:mark-overdue, app:check-consistency
  Data/                          typed request data (money already in cents)
  Enums/                         InvoiceState, InvoiceStatus, PaymentMethod, InvoiceEmailEvent
  Exceptions/                    OverpaymentException, InvoiceNotPayableException
  Http/{Controllers,Middleware,Requests}/   thin controllers, FormRequests, InitializeTenancyByUser
  Jobs/SendInvoiceEmail.php      idempotent queued email
  Mail/  Models/  Observers/  Policies/
  Services/                      InvoiceCalculator, DashboardStatsService, DashboardChartsService, DashboardCache, Reports/*
  Support/Money.php              string-based money parsing and formatting
database/{migrations,factories,seeders}/
docker/postgres/init/            creates the test database
docs/                            ARCHITECTURE.md, ERD.md
resources/js/pages/              Vue + Inertia pages (auth, customers, invoices, payments, reports, settings, Dashboard)
routes/                          web.php, auth.php, settings.php, console.php (scheduler)
tests/{Feature,Unit}/
```

## Troubleshooting

- `SQLSTATE ... database "saas_platform_testing" does not exist`: see the Databases note under Setup.
- Port 5432, 6379, 1025 or 8025 already in use: stop the other service, or change `FORWARD_DB_PORT`,
  `FORWARD_REDIS_PORT`, `FORWARD_MAILPIT_PORT`, `FORWARD_MAILPIT_DASHBOARD_PORT` (and the matching `.env` values).
- Emails not arriving: check that the queue worker is running and look in Mailpit at http://localhost:8025.
- Windows, strange `Class ... not found` errors in `vendor/` right after `composer install`: the project folder path is too long and Composer truncated deeply nested file names. Clone into a short path such as `C:\dev\saas-accounting` and reinstall.
- Start over with demo data: `php artisan migrate:fresh --seed` (this wipes the `saas_platform` database).
