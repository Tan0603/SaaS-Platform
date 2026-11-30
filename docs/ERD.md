# Database schema (ERD)

PostgreSQL 18, one database, row-level multi-tenancy (`stancl/tenancy`, single-database mode). Every business table carries
`tenant_id` (FK to `tenants.id`, `ON DELETE CASCADE`), including `invoice_items`, `payments` and `invoice_email_logs`, so the
tenant scope applies to every query directly. All money columns are integer cents (`bigint`); there are no floats. The tables
below are exactly what `database/migrations/` creates.

```mermaid
erDiagram
    tenants ||--o{ users : "has"
    tenants ||--o{ customers : "has"
    tenants ||--o{ invoices : "has"
    tenants ||--o{ invoice_items : "has"
    tenants ||--o{ payments : "has"
    tenants ||--o{ invoice_email_logs : "has"
    customers ||--o{ invoices : "billed on"
    invoices ||--o{ invoice_items : "contains"
    invoices ||--o{ payments : "settled by"
    invoices ||--o{ invoice_email_logs : "emailed"

    tenants {
        string id PK "slug, e.g. acme"
        string name "nullable"
        string invoice_prefix "varchar(10), default IV-"
        string currency "char(3) style, default MYR"
        smallint default_payment_terms_days "unsigned, default 30"
        json data "nullable, stancl/tenancy"
        timestamp created_at
        timestamp updated_at
    }
    users {
        bigint id PK
        string tenant_id FK "NOT NULL, indexed"
        string name
        string email UK "globally unique"
        timestamp email_verified_at "nullable"
        string password
        string remember_token "nullable"
        timestamp created_at
        timestamp updated_at
    }
    customers {
        bigint id PK
        string tenant_id FK
        string name
        string email "nullable, UNIQUE(tenant_id, email)"
        string phone "nullable"
        text address "nullable"
        string registration_no "nullable"
        smallint payment_terms_days "default 30, CHECK 0..365"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "archived = soft deleted"
    }
    invoices {
        bigint id PK
        string tenant_id FK
        bigint customer_id FK "RESTRICT"
        int sequence "nullable until issued, UNIQUE(tenant_id, sequence)"
        string number "nullable until issued, UNIQUE(tenant_id, number)"
        date issue_date
        date due_date "CHECK >= issue_date"
        string state "draft | issued | void"
        string status "unpaid | partial | paid"
        bigint subtotal_cents "default 0"
        bigint total_cents "default 0"
        bigint amount_paid_cents "default 0, CHECK 0..total_cents"
        timestamp issued_at "nullable"
        timestamp voided_at "nullable"
        string void_reason "nullable"
        timestamp overdue_notified_at "nullable, reminder marker only"
        timestamp created_at
        timestamp updated_at
    }
    invoice_items {
        bigint id PK
        string tenant_id FK
        bigint invoice_id FK "CASCADE"
        smallint position "default 0"
        string description
        decimal quantity "10,2 CHECK > 0"
        bigint unit_price_cents "CHECK >= 0"
        bigint line_total_cents
        timestamp created_at
        timestamp updated_at
    }
    payments {
        bigint id PK
        string tenant_id FK
        bigint invoice_id FK "RESTRICT"
        bigint amount_cents "CHECK > 0"
        date paid_at
        string method "cash | bank_transfer | cheque | card | e_wallet"
        string reference "nullable"
        timestamp voided_at "nullable"
        string void_reason "nullable"
        timestamp created_at
        timestamp updated_at
    }
    invoice_email_logs {
        bigint id PK
        string tenant_id FK
        bigint invoice_id FK "CASCADE"
        string event "issued | overdue"
        timestamp sent_at "nullable, null = claimed but not sent"
        timestamp created_at
        timestamp updated_at
    }
```

`overdue` is **not** a column value: it is computed as `state = 'issued' AND due_date < today AND status <> 'paid'`
(`Invoice::overdue()` scope and `is_overdue` accessor). `invoices.status` holds payment state only.

## Framework tables (not business data)

| Table | Purpose |
|---|---|
| `password_reset_tokens` | starter-kit table (self-service password reset is disabled, kept for the framework) |
| `sessions` | `sessions` migration exists; the app uses `SESSION_DRIVER=redis`, so it stays unused |
| `cache`, `cache_locks` | database cache tables; the app uses Redis (`CACHE_STORE=redis`), so they stay unused |
| `jobs`, `job_batches`, `failed_jobs` | queue tables; the app uses the Redis queue, `failed_jobs` receives permanently failed jobs |
| `migrations` | Laravel's migration log |

## Foreign keys

| FK | On delete | Why |
|---|---|---|
| every `tenant_id` -> `tenants.id` | cascade | removing a company removes all of its data |
| `invoices.customer_id` | restrict | a customer with invoices is archived (soft delete), never hard deleted |
| `invoice_items.invoice_id` | cascade | items have no meaning without their invoice |
| `payments.invoice_id` | restrict | payments are voided, never deleted with an invoice |
| `invoice_email_logs.invoice_id` | cascade | log rows belong to the invoice |

## Indexes

| Index | Reason |
|---|---|
| `users.email` UNIQUE | one site, one login page: an email identifies exactly one user and so one company |
| `users(tenant_id)` | per-tenant user lookups and cascade deletes (PostgreSQL does not index FKs automatically) |
| `customers(tenant_id, name)` | customer list sorted / searched by name within a tenant |
| `customers` UNIQUE `(tenant_id, email)` | email is unique per company, not globally (NULLs may repeat) |
| `invoices` UNIQUE `(tenant_id, sequence)` | gap-free per-company numbering; blocks a duplicate sequence under concurrency |
| `invoices` UNIQUE `(tenant_id, number)` | an invoice number is never reused within a company |
| `invoices(tenant_id, state, status, due_date)` | dashboard, outstanding / overdue lists and the daily overdue job |
| `invoices(tenant_id, issue_date)` | sales report by date range and monthly revenue |
| `invoices(tenant_id, customer_id)` | customer invoice list and customer summary report; also covers the FK |
| `invoice_items(invoice_id)` | load the items of an invoice (FK) |
| `invoice_items(tenant_id)` | tenant scope on the items table and cascade deletes |
| `payments(tenant_id, invoice_id)` | payment sums per invoice (`recalculatePaymentState`) and the invoice payment list |
| `payments(tenant_id, paid_at)` | revenue per period, payments screen date filter |
| `invoice_email_logs` UNIQUE `(tenant_id, invoice_id, event)` | idempotency: one email per invoice per event, even if a job retries |
| `invoice_email_logs(invoice_id)` | FK lookup / cascade |

## CHECK constraints (last line of defence)

| Constraint | Rule |
|---|---|
| `customers_payment_terms_days_check` | `payment_terms_days BETWEEN 0 AND 365` |
| `invoices_state_check` | `state IN ('draft','issued','void')` |
| `invoices_status_check` | `status IN ('unpaid','partial','paid')` (overdue is never stored) |
| `invoices_number_required_check` | `state = 'draft' OR number IS NOT NULL` (only drafts may lack a number) |
| `invoices_amount_paid_check` | `amount_paid_cents BETWEEN 0 AND total_cents`: overpayment is impossible at database level |
| `invoices_due_date_check` | `due_date >= issue_date` |
| `invoice_items_quantity_check` | `quantity > 0` |
| `invoice_items_unit_price_check` | `unit_price_cents >= 0` |
| `payments_amount_positive_check` | `amount_cents > 0` |
| `payments_method_check` | `method IN ('cash','bank_transfer','cheque','card','e_wallet')` |

## Normalization and design choices

- **3NF:** customers, invoices, items and payments are separate tables linked by FKs; nothing about a customer is copied onto an
  invoice, and item rows hold only their own description, quantity and price.
- **Deliberate, controlled denormalisation:** `invoices.subtotal_cents`, `total_cents` and `amount_paid_cents` are stored copies of
  `SUM(items)` and `SUM(active payments)`. They exist so lists, the dashboard and reports need no per-row joins or sums. Totals are
  written by the invoice actions (`InvoiceCalculator`), `amount_paid_cents` and `status` by `Invoice::recalculatePaymentState()`
  only, and `php artisan app:check-consistency` re-derives them from the child rows to prove they agree.
- **`tenant_id` on child tables:** repeated on `invoice_items`, `payments` and `invoice_email_logs` so the tenant scope (and indexes
  that start with `tenant_id`) apply without joining to `invoices`.
- **Money as integer cents** (`bigint`), quantities as `decimal(10,2)`; line total = round(quantity x unit price) computed by the server.
- **State vs status:** `state` is the document lifecycle (draft / issued / void), `status` the payment state. Overdue is derived, so
  it can never be stale.
- **Soft delete only on `customers`** (archive). Invoices are voided and payments are voided (`voided_at`, `void_reason`); nothing
  that carries money is ever deleted.
- **Known limit:** the `invoices.customer_id` FK references `customers.id` alone, so the database does not forbid a customer of a
  different tenant; the application prevents it (tenant-scoped `exists` rule plus the tenant scope on every lookup). A composite
  `(tenant_id, id)` FK would close that gap at the cost of extra unique indexes.
