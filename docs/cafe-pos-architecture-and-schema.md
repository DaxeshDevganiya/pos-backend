# Cafe POS — Architecture and Database Schema (Version 1)

Version 1 · 17 Dec 2026
Stack: Flutter (Android) · Laravel 11+ · MySQL 8 · Redis · Laravel Horizon

---

## 1. System overview

One Laravel backend serves the offline-first Android POS app and every web panel. MySQL on the server is the single source of truth. The phone keeps a local SQLite copy only so billing works without internet; it syncs to MySQL in batches.

```mermaid
flowchart TB
    subgraph Phone["Flutter POS app (Android)"]
        UI[Billing UI]
        LDB[(SQLite: local offline store)]
        OCR[ML Kit OCR on device]
        PRN[Bluetooth thermal printer]
        UI --> LDB
        UI --> PRN
        OCR --> UI
    end

    subgraph Web["Web panels (Blade / Livewire)"]
        SA[Super admin]
        CA[CA panel - read only]
        OW[Owner panel - v2]
    end

    subgraph Backend["Laravel backend"]
        API[REST API /api/v1 - Sanctum tokens]
        WEB[Web routes - session auth]
        ENT[Entitlement service]
        SYNC[Sync service]
        JOBS[Queue workers - Horizon]
    end

    subgraph Data["Data layer"]
        MY[(MySQL 8 - source of truth)]
        RD[(Redis - cache + queues)]
        S3[(Object storage - menu photos, PDFs)]
    end

    subgraph Ext["External services"]
        WA[WhatsApp Business API]
        AI[Gemini API - menu scan fallback]
        PAY[Payment gateway - UPI AutoPay]
    end

    LDB -- "batched sync when online" --> API
    SA --> WEB
    CA --> WEB
    OW --> WEB
    API --> ENT
    API --> SYNC
    WEB --> ENT
    SYNC --> MY
    API --> MY
    WEB --> MY
    ENT --> RD
    API -- "dispatch jobs" --> RD
    RD --> JOBS
    JOBS --> MY
    JOBS --> WA
    JOBS --> AI
    JOBS --> S3
    PAY -- "webhooks" --> API
```

### Component responsibilities

| Component | Responsibility |
| --- | --- |
| Flutter app | Billing, KOT, printing, day close, expense entry, menu scan (OCR + parser), local SQLite store, background sync |
| REST API (`/api/v1`) | Auth, entitlements, batched sync, menu, reports, subscription, settings |
| Web routes | Super-admin, CA and owner panels (session auth) |
| Entitlement service | Decides which features and limits a cafe has (plan → override → add-on) |
| Sync service | Idempotent upserts of bills, events, expenses; delta pulls of menu/settings |
| Queue workers | WhatsApp messages, AI calls, PDFs, daily summaries, alerts, loyalty |
| MySQL | All persistent data, multi-tenant by `tenant_id` |
| Redis | Cache (entitlements, menu, settings) and queue backend |
| Object storage | Menu photos (deleted after 30 days), bill PDFs, expense photos |

---

## 2. Core design principles

1. **Billing never waits for the server.** The app writes every bill to SQLite first, prints, and syncs in the background.
2. **Billing is never gated.** Expired subscriptions lock paid features only.
3. **Multi-tenant from day 1.** Every tenant-owned table has `tenant_id`; every index starts with it; a global Eloquent scope enforces it.
4. **Everything slow is queued.** No WhatsApp, AI, PDF or summary work inside an HTTP request.
5. **Reports read pre-aggregated tables**, never raw bills.
6. **Features are flags**, never `if ($tenant->id === 42)` code.
7. **Money is `DECIMAL(12,2)`**, never `FLOAT`.

---

## 3. Multi-tenancy

- Model: shared database, shared tables, `tenant_id` column (row-level isolation).
- `outlet_id` is included on operational tables so the Business plan's multi-outlet feature needs no migration later. Free and Pro cafes have exactly one outlet.
- Enforcement:
  - `BelongsToTenant` trait adds a global scope `where tenant_id = auth()->tenant_id` and sets `tenant_id` on create.
  - API tokens are bound to a `device`, which is bound to a `tenant` and `outlet`.
  - Super-admin queries use `withoutGlobalScope()` explicitly, only in the admin namespace.
- Index rule: equality columns first (`tenant_id`, `outlet_id`, `status`), range columns last (`created_at`, `date`).

---

## 4. Offline sync design

### 4.1 IDs

- Every record created on the phone gets a `client_uuid` (UUID v7, time-ordered) generated on the device.
- MySQL keeps its own `BIGINT` primary key; `UNIQUE (tenant_id, client_uuid)` makes every push idempotent.
- Bill numbers are generated on the device per outlet per day: `{device_code}-{yyMMdd}-{seq}` so two offline devices never clash.

### 4.2 Push (phone → server)

```
POST /api/v1/sync/push
{
  "device_id": "...",
  "bills":       [ ...max 50 ],
  "bill_events": [ ... ],
  "expenses":    [ ... ],
  "cash_days":   [ ... ]
}
```

- Server runs one DB transaction per entity batch, `INSERT ... ON DUPLICATE KEY UPDATE` keyed on `(tenant_id, client_uuid)`.
- Response returns `{ client_uuid → server_id, status }` for each record so the app marks them synced.
- After commit, dispatches `UpdateDailySummaries` and `EvaluateLeakageRules` jobs (queue `sync`).
- Bills are immutable once synced; corrections are new `bill_events` (cancel, refund, edit), never in-place updates. This keeps the audit trail and makes conflicts impossible.

### 4.3 Pull (server → phone)

```
GET /api/v1/sync/pull?since=2026-12-17T08:00:00Z
```

- Returns menu, variants, add-ons, tax rates, settings, customers, entitlements changed since `since` (`updated_at > since`, plus soft-deleted rows as tombstones).
- Gzip enabled. The app stores the response's `server_time` as its next `since`.

### 4.4 Conflict rules

| Data | Owner of truth | Rule |
| --- | --- | --- |
| Bills, bill items, payments | Phone (created there) | Immutable after sync; changes only via events |
| Menu, prices, settings | Server | Last write wins by `updated_at`; app edits are pushed immediately when online |
| Customer tab balances | Server | Recomputed server-side from bills and tab payments |
| Entitlements | Server | App cache is advisory; server re-checks every request |

### 4.5 `sync_logs`

Each push writes one row (device, counts, duration, errors) for support and debugging.

---

## 5. Entitlements (feature flags, plans, add-ons)

Resolution order, first match wins:

1. `features.is_active = 0` → disabled for everyone (global kill switch)
2. Active row in `tenant_feature_overrides` (not expired) → use it
3. Active row in `tenant_addons` → enabled with add-on limits
4. Tenant's current plan (trial counts as its trial plan) → `plan_features`
5. Otherwise → disabled

- Result cached in Redis at `t:{tenant_id}:ent` for 5 minutes; cleared on any plan, override, add-on or subscription change.
- Limit-type features (e.g. `whatsapp_msgs`, `staff_users`, `ai_menu_scan`) check `feature_usage` for the current period.
- Middleware `feature:{key}` protects routes; `Entitlements::allows($tenant, $key)` for code paths.
- Every change to plans, plan_features, overrides or add-ons writes `feature_change_logs`.

---

## 6. Queues, caching, scheduling

### Queues (Redis + Horizon), highest priority first

| Queue | Jobs |
| --- | --- |
| `sync` | UpdateDailySummaries, UpdateItemDailySales, EvaluateLeakageRules, DeductStock |
| `whatsapp` | SendBillOnWhatsApp, SendTheftAlert, SendNightlySummary, SendTabStatement, SendLoyaltyOffer |
| `ai` | ScanMenuWithAI (Gemini fallback), ParseExpenseVoice, ParseExpensePhoto |
| `reports` | GeneratePdf, GenerateCaExport, RecalculateYesterday |

### Cache (Redis, key prefix `t:{tenant_id}:`)

| Key | TTL | Invalidated when |
| --- | --- | --- |
| `ent` | 5 min | Plan, override, add-on, subscription change |
| `menu` | 1 h | Category, item, variant, add-on change |
| `settings` | 1 h | Settings saved |
| `summary:today` | 1 min | — |

### Scheduler

| Time (IST) | Task |
| --- | --- |
| Every 5 min | Retry failed WhatsApp messages |
| 23:00 | Send nightly profit summary (per tenant timezone) |
| 02:00 | Recalculate yesterday's summaries from raw bills |
| 03:00 | Delete menu-scan photos older than 30 days |
| 1st of month 09:00 | Generate customer tab statements |
| Daily 10:00 | Trial reminders (day 20, day 25), expiring overrides |

---

## 7. Security

- Auth: phone OTP → Sanctum token per device; staff log in on the device with a 4–6 digit PIN (hashed).
- Roles: `owner`, `manager`, `cashier`, `kitchen` (per tenant); `super_admin`, `support` (platform); `ca` (read-only, per tenant).
- Rate limits: `throttle:120,1` per tenant for API, `throttle:30,1` for sync push, `throttle:5,1` for OTP.
- Server never trusts the app for entitlements, prices or totals: totals are recomputed and mismatches logged.
- Phone numbers and GSTINs stored as given; no Aadhaar/PAN collected.
- Backups: daily MySQL dump + binlog for point-in-time recovery; tested restore monthly.

---

## 8. Deployment

| Stage | Setup |
| --- | --- |
| Pilot (≤ 50 cafes) | 1 VPS: Nginx + PHP-FPM/Octane, MySQL, Redis, Horizon (Supervisor) |
| Growth (≤ 300 cafes) | App server + separate managed MySQL + Redis |
| Scale (300+) | 2+ app servers behind a load balancer, MySQL primary + read replica for reports |

Production: `config:cache`, `route:cache`, `event:cache`, OPcache on, Octane (Swoole), Sentry, MySQL slow query log at 200 ms.

Targets: billing/sync API p95 < 150 ms (single) / < 500 ms (batch of 50); report screens < 300 ms; < 10 queries per request.

---

## 9. Entity relationship overview

```mermaid
erDiagram
    PLANS ||--o{ PLAN_FEATURES : has
    FEATURES ||--o{ PLAN_FEATURES : in
    TENANTS ||--o{ SUBSCRIPTIONS : has
    PLANS ||--o{ SUBSCRIPTIONS : on
    TENANTS ||--o{ TENANT_FEATURE_OVERRIDES : has
    TENANTS ||--o{ TENANT_ADDONS : has
    TENANTS ||--o{ OUTLETS : has
    TENANTS ||--o{ USERS : employs
    OUTLETS ||--o{ DEVICES : has
    TENANTS ||--o{ CATEGORIES : has
    CATEGORIES ||--o{ ITEMS : contains
    ITEMS ||--o{ ITEM_VARIANTS : has
    ITEMS ||--o{ ITEM_ADDON_GROUPS : uses
    ADDON_GROUPS ||--o{ ADDONS : contains
    OUTLETS ||--o{ BILLS : records
    BILLS ||--o{ BILL_ITEMS : contains
    BILL_ITEMS ||--o{ BILL_ITEM_ADDONS : has
    BILLS ||--o{ BILL_PAYMENTS : paid_by
    BILLS ||--o{ BILL_EVENTS : audited_by
    CUSTOMERS ||--o{ BILLS : places
    CUSTOMERS ||--o{ CUSTOMER_LEDGER : has
    SUPPLIERS ||--o{ SUPPLIER_BILLS : sends
    SUPPLIER_BILLS ||--o{ SUPPLIER_PAYMENTS : settled_by
    TENANTS ||--o{ EXPENSES : records
    INGREDIENTS ||--o{ RECIPE_ITEMS : used_in
    ITEMS ||--o{ RECIPE_ITEMS : made_of
    INGREDIENTS ||--o{ STOCK_MOVEMENTS : moves
    OUTLETS ||--o{ DAILY_SUMMARIES : summarised
    OUTLETS ||--o{ CASH_DAYS : closes
```

---

## 10. Database schema (MySQL 8)

Conventions:

- Engine InnoDB, charset `utf8mb4`, collation `utf8mb4_0900_ai_ci`.
- `id BIGINT UNSIGNED AUTO_INCREMENT` primary keys.
- Money `DECIMAL(12,2)`; quantities `DECIMAL(12,3)`; percentages `DECIMAL(5,2)`.
- `created_at`, `updated_at` `TIMESTAMP` on every table unless noted; `deleted_at` for soft deletes where the app needs tombstones.
- Foreign keys are declared for integrity on platform and master tables. High-volume transactional tables (`bills`, `bill_items`, `bill_events`, `stock_movements`) skip FK constraints for insert speed; integrity is enforced in the sync service.

### 10.1 Platform tables (no tenant scope)

```sql
CREATE TABLE plans (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code            VARCHAR(40)  NOT NULL,            -- free, pro, business
  name            VARCHAR(80)  NOT NULL,
  price_monthly   DECIMAL(12,2) NOT NULL DEFAULT 0,
  price_yearly    DECIMAL(12,2) NOT NULL DEFAULT 0,
  trial_days      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  sort            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_plans_code (code)
);

CREATE TABLE features (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key`           VARCHAR(60)  NOT NULL,            -- loyalty, stock, ai_menu_scan, staff_users ...
  name            VARCHAR(120) NOT NULL,
  description     VARCHAR(500) NULL,
  type            ENUM('boolean','limit') NOT NULL DEFAULT 'boolean',
  limit_period    ENUM('none','day','month') NOT NULL DEFAULT 'none',
  is_active       TINYINT(1) NOT NULL DEFAULT 1,   -- global kill switch
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_features_key (`key`)
);

CREATE TABLE plan_features (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  plan_id         BIGINT UNSIGNED NOT NULL,
  feature_id      BIGINT UNSIGNED NOT NULL,
  enabled         TINYINT(1) NOT NULL DEFAULT 0,
  limit_value     INT UNSIGNED NULL,               -- NULL = unlimited
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_plan_feature (plan_id, feature_id),
  KEY idx_pf_feature (feature_id),
  CONSTRAINT fk_pf_plan FOREIGN KEY (plan_id) REFERENCES plans(id),
  CONSTRAINT fk_pf_feature FOREIGN KEY (feature_id) REFERENCES features(id)
);

CREATE TABLE admin_users (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(120) NOT NULL,
  email           VARCHAR(190) NOT NULL,
  password        VARCHAR(255) NOT NULL,
  role            ENUM('super_admin','support') NOT NULL DEFAULT 'support',
  last_login_at   TIMESTAMP NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_admin_email (email)
);

CREATE TABLE tenants (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(150) NOT NULL,           -- business name
  owner_name      VARCHAR(120) NOT NULL,
  phone           VARCHAR(20)  NOT NULL,
  email           VARCHAR(190) NULL,
  gstin           VARCHAR(15)  NULL,
  city            VARCHAR(80)  NULL,
  state           VARCHAR(80)  NULL,
  timezone        VARCHAR(40)  NOT NULL DEFAULT 'Asia/Kolkata',
  language        ENUM('en','hi') NOT NULL DEFAULT 'en',
  status          ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
  referred_by     VARCHAR(60)  NULL,               -- CA code, referral code
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_tenants_phone (phone),
  KEY idx_tenants_status_created (status, created_at),
  KEY idx_tenants_city (city)
);

CREATE TABLE subscriptions (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id           BIGINT UNSIGNED NOT NULL,
  plan_id             BIGINT UNSIGNED NOT NULL,
  billing_cycle       ENUM('monthly','yearly') NOT NULL DEFAULT 'monthly',
  status              ENUM('trial','active','past_due','expired','cancelled') NOT NULL,
  trial_ends_at       TIMESTAMP NULL,
  current_period_start TIMESTAMP NULL,
  current_period_end  TIMESTAMP NULL,
  autopay_mandate_id  VARCHAR(120) NULL,           -- gateway mandate / subscription id
  autopay_status      ENUM('none','pending','active','revoked') NOT NULL DEFAULT 'none',
  cancelled_at        TIMESTAMP NULL,
  created_at          TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_sub_tenant_status (tenant_id, status),
  KEY idx_sub_status_period_end (status, current_period_end),
  KEY idx_sub_status_trial_end (status, trial_ends_at),
  CONSTRAINT fk_sub_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_sub_plan FOREIGN KEY (plan_id) REFERENCES plans(id)
);

CREATE TABLE subscription_payments (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id           BIGINT UNSIGNED NOT NULL,
  subscription_id     BIGINT UNSIGNED NOT NULL,
  amount              DECIMAL(12,2) NOT NULL,      -- plan + add-ons
  tax_amount          DECIMAL(12,2) NOT NULL DEFAULT 0,
  status              ENUM('created','paid','failed','refunded') NOT NULL,
  gateway             VARCHAR(30)  NOT NULL,
  gateway_payment_id  VARCHAR(120) NULL,
  period_start        DATE NOT NULL,
  period_end          DATE NOT NULL,
  paid_at             TIMESTAMP NULL,
  failure_reason      VARCHAR(255) NULL,
  created_at          TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_subpay_gateway (gateway, gateway_payment_id),
  KEY idx_subpay_tenant_created (tenant_id, created_at),
  KEY idx_subpay_status_created (status, created_at)
);

CREATE TABLE tenant_feature_overrides (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  feature_id      BIGINT UNSIGNED NOT NULL,
  enabled         TINYINT(1) NOT NULL,
  limit_value     INT UNSIGNED NULL,
  reason          ENUM('grandfathered','promo','support','requested','other') NOT NULL,
  note            VARCHAR(255) NULL,
  expires_at      TIMESTAMP NULL,
  created_by      BIGINT UNSIGNED NULL,            -- admin_users.id
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_override_tenant_feature (tenant_id, feature_id),
  KEY idx_override_expires (expires_at),
  CONSTRAINT fk_ovr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_ovr_feature FOREIGN KEY (feature_id) REFERENCES features(id)
);

CREATE TABLE tenant_addons (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  feature_id      BIGINT UNSIGNED NOT NULL,
  price           DECIMAL(12,2) NOT NULL DEFAULT 0,
  billing         ENUM('monthly','yearly','one_time','free') NOT NULL,
  limit_value     INT UNSIGNED NULL,
  status          ENUM('trial','active','cancelled') NOT NULL DEFAULT 'active',
  starts_at       TIMESTAMP NOT NULL,
  ends_at         TIMESTAMP NULL,
  created_by      BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_addon_tenant_feature (tenant_id, feature_id),
  KEY idx_addon_status_ends (status, ends_at),
  CONSTRAINT fk_addon_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_addon_feature FOREIGN KEY (feature_id) REFERENCES features(id)
);

CREATE TABLE feature_usage (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  feature_id      BIGINT UNSIGNED NOT NULL,
  period          CHAR(10) NOT NULL,               -- '2026-12' or '2026-12-17'
  used_count      INT UNSIGNED NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_usage (tenant_id, feature_id, period)
);

CREATE TABLE feature_change_logs (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_user_id   BIGINT UNSIGNED NULL,
  tenant_id       BIGINT UNSIGNED NULL,            -- NULL = global/plan change
  entity          ENUM('plan','plan_feature','feature','override','addon','subscription') NOT NULL,
  entity_id       BIGINT UNSIGNED NOT NULL,
  action          ENUM('create','update','delete') NOT NULL,
  before_json     JSON NULL,
  after_json      JSON NULL,
  created_at      TIMESTAMP NULL,
  KEY idx_fcl_tenant_created (tenant_id, created_at),
  KEY idx_fcl_entity (entity, entity_id)
);
```

### 10.2 Tenant setup: outlets, users, devices, settings

```sql
CREATE TABLE outlets (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  name            VARCHAR(150) NOT NULL,
  code            VARCHAR(10)  NOT NULL,           -- used in bill numbers
  address         VARCHAR(500) NULL,
  gstin           VARCHAR(15)  NULL,               -- overrides tenant gstin if set
  fssai_no        VARCHAR(20)  NULL,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_outlet_code (tenant_id, code),
  CONSTRAINT fk_outlet_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
);

CREATE TABLE users (                               -- cafe staff, owner, CA
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NULL,            -- NULL = all outlets
  name            VARCHAR(120) NOT NULL,
  phone           VARCHAR(20)  NULL,
  email           VARCHAR(190) NULL,
  role            ENUM('owner','manager','cashier','kitchen','ca') NOT NULL,
  pin_hash        VARCHAR(255) NULL,               -- device login PIN
  password        VARCHAR(255) NULL,               -- web login (owner, ca)
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at   TIMESTAMP NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_users_tenant_phone (tenant_id, phone),
  KEY idx_users_tenant_role (tenant_id, role),
  CONSTRAINT fk_users_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
);

CREATE TABLE devices (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  device_code     VARCHAR(10)  NOT NULL,           -- used in bill numbers
  device_uuid     CHAR(36)     NOT NULL,
  model           VARCHAR(120) NULL,
  app_version     VARCHAR(20)  NULL,
  fcm_token       VARCHAR(255) NULL,               -- push notifications
  last_sync_at    TIMESTAMP NULL,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_device_uuid (device_uuid),
  UNIQUE KEY uq_device_code (tenant_id, device_code),
  KEY idx_device_outlet (tenant_id, outlet_id),
  CONSTRAINT fk_device_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_device_outlet FOREIGN KEY (outlet_id) REFERENCES outlets(id)
);
-- Laravel Sanctum's personal_access_tokens table is used as-is; tokenable = devices or users.

CREATE TABLE tenant_settings (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL DEFAULT 0, -- 0 = tenant-wide default (NULL would break the unique key)
  `key`           VARCHAR(80) NOT NULL,            -- bill_footer, printer_width, round_off ...
  value           JSON NOT NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_setting (tenant_id, outlet_id, `key`),
  KEY idx_setting_updated (tenant_id, updated_at)
);

CREATE TABLE tax_rates (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  name            VARCHAR(60) NOT NULL,            -- 'GST 5%'
  rate            DECIMAL(5,2) NOT NULL,           -- total rate; split CGST/SGST at bill time
  is_inclusive    TINYINT(1) NOT NULL DEFAULT 0,
  is_default      TINYINT(1) NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  KEY idx_tax_tenant_updated (tenant_id, updated_at)
);
```

### 10.3 Menu

```sql
CREATE TABLE categories (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  name            VARCHAR(120) NOT NULL,
  sort            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  tax_rate_id     BIGINT UNSIGNED NULL,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_cat_uuid (tenant_id, client_uuid),
  KEY idx_cat_tenant_sort (tenant_id, sort),
  KEY idx_cat_tenant_updated (tenant_id, updated_at)
);

CREATE TABLE items (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  category_id     BIGINT UNSIGNED NOT NULL,
  name            VARCHAR(150) NOT NULL,
  short_code      VARCHAR(20)  NULL,               -- quick search / voice billing alias
  price           DECIMAL(12,2) NOT NULL,          -- base price when no variants
  tax_rate_id     BIGINT UNSIGNED NULL,            -- overrides category tax
  hsn_sac         VARCHAR(10)  NULL,
  is_veg          TINYINT(1) NULL,
  has_variants    TINYINT(1) NOT NULL DEFAULT 0,
  track_stock     TINYINT(1) NOT NULL DEFAULT 0,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  sort            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_item_uuid (tenant_id, client_uuid),
  KEY idx_item_tenant_cat (tenant_id, category_id, sort),
  KEY idx_item_tenant_updated (tenant_id, updated_at),
  FULLTEXT KEY ft_item_name (name, short_code)
);

CREATE TABLE outlet_item_prices (                  -- Business plan: per-outlet price/availability
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  item_id         BIGINT UNSIGNED NOT NULL,
  price           DECIMAL(12,2) NULL,
  is_available    TINYINT(1) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_oip (tenant_id, outlet_id, item_id)
);

CREATE TABLE item_variants (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  item_id         BIGINT UNSIGNED NOT NULL,
  label           VARCHAR(60) NOT NULL,            -- Half, Full, Regular, Large
  price           DECIMAL(12,2) NOT NULL,
  sort            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_var_uuid (tenant_id, client_uuid),
  KEY idx_var_item (item_id),
  KEY idx_var_tenant_updated (tenant_id, updated_at)
);

CREATE TABLE addon_groups (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  name            VARCHAR(80) NOT NULL,            -- 'Extras', 'Sugar level'
  min_select      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  max_select      TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_ag_uuid (tenant_id, client_uuid),
  KEY idx_ag_tenant_updated (tenant_id, updated_at)
);

CREATE TABLE addons (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  addon_group_id  BIGINT UNSIGNED NOT NULL,
  name            VARCHAR(80) NOT NULL,
  price           DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_addon_uuid (tenant_id, client_uuid),
  KEY idx_addon_group (addon_group_id),
  KEY idx_addon_tenant_updated (tenant_id, updated_at)
);

CREATE TABLE item_addon_groups (
  item_id         BIGINT UNSIGNED NOT NULL,
  addon_group_id  BIGINT UNSIGNED NOT NULL,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (item_id, addon_group_id),
  KEY idx_iag_tenant (tenant_id)
);

CREATE TABLE combos (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  item_id         BIGINT UNSIGNED NOT NULL,        -- the combo is sold as an item
  component_item_id BIGINT UNSIGNED NOT NULL,
  component_variant_id BIGINT UNSIGNED NULL,
  qty             DECIMAL(12,3) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_combo_item (tenant_id, item_id)
);

CREATE TABLE dining_tables (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  label           VARCHAR(20) NOT NULL,            -- T1, T2, Counter
  seats           TINYINT UNSIGNED NULL,
  qr_token        CHAR(32) NULL,                   -- QR table ordering (Pro)
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_table_label (tenant_id, outlet_id, label),
  UNIQUE KEY uq_table_qr (qr_token)
);

CREATE TABLE menu_scans (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  user_id         BIGINT UNSIGNED NULL,
  source          ENUM('ocr','ai') NOT NULL,       -- ML Kit parser or Gemini fallback
  status          ENUM('uploaded','processing','review','confirmed','failed') NOT NULL,
  image_paths     JSON NOT NULL,
  ocr_confidence  DECIMAL(5,2) NULL,
  draft           JSON NULL,                       -- categories/items/variants proposal
  items_created   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  error           VARCHAR(255) NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_scan_tenant_created (tenant_id, created_at),
  KEY idx_scan_status_created (status, created_at)  -- photo cleanup job
);
```

### 10.4 Customers, tabs, loyalty

```sql
CREATE TABLE customers (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  name            VARCHAR(120) NULL,
  phone           VARCHAR(20)  NOT NULL,
  type            ENUM('walk_in','regular','office','hostel','other') NOT NULL DEFAULT 'walk_in',
  gstin           VARCHAR(15)  NULL,
  tab_enabled     TINYINT(1) NOT NULL DEFAULT 0,   -- monthly tab customer
  credit_limit    DECIMAL(12,2) NULL,
  tab_balance     DECIMAL(12,2) NOT NULL DEFAULT 0, -- server-computed cache of ledger
  loyalty_points  INT NOT NULL DEFAULT 0,
  visit_count     INT UNSIGNED NOT NULL DEFAULT 0,
  last_visit_at   TIMESTAMP NULL,
  whatsapp_opt_in TINYINT(1) NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_cust_phone (tenant_id, phone),
  UNIQUE KEY uq_cust_uuid (tenant_id, client_uuid),
  KEY idx_cust_tab (tenant_id, tab_enabled, tab_balance),
  KEY idx_cust_last_visit (tenant_id, last_visit_at),   -- "we miss you" campaigns
  KEY idx_cust_updated (tenant_id, updated_at)
);

CREATE TABLE customer_ledger (                      -- tab charges and payments
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  customer_id     BIGINT UNSIGNED NOT NULL,
  bill_id         BIGINT UNSIGNED NULL,
  type            ENUM('charge','payment','adjustment') NOT NULL,
  amount          DECIMAL(12,2) NOT NULL,          -- + charge, − payment
  mode            ENUM('cash','upi','card','bank','other') NULL,
  reference       VARCHAR(120) NULL,
  entry_date      DATE NOT NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_cl_customer_date (tenant_id, customer_id, entry_date),
  KEY idx_cl_tenant_date (tenant_id, entry_date)
);

CREATE TABLE tab_statements (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  customer_id     BIGINT UNSIGNED NOT NULL,
  period_start    DATE NOT NULL,
  period_end      DATE NOT NULL,
  opening         DECIMAL(12,2) NOT NULL,
  charges         DECIMAL(12,2) NOT NULL,
  payments        DECIMAL(12,2) NOT NULL,
  closing         DECIMAL(12,2) NOT NULL,
  pdf_path        VARCHAR(255) NULL,
  payment_link    VARCHAR(255) NULL,
  sent_at         TIMESTAMP NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_tab_period (tenant_id, customer_id, period_start)
);

CREATE TABLE loyalty_rules (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  type            ENUM('nth_visit_free','points_per_rupee','win_back') NOT NULL,
  config          JSON NOT NULL,                   -- {"n":5,"item_id":12} or {"days":21,"discount_pct":10}
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_lr_tenant_active (tenant_id, is_active)
);

CREATE TABLE loyalty_ledger (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  customer_id     BIGINT UNSIGNED NOT NULL,
  bill_id         BIGINT UNSIGNED NULL,
  rule_id         BIGINT UNSIGNED NULL,
  points          INT NOT NULL,                    -- + earn, − redeem
  reason          VARCHAR(120) NULL,
  created_at      TIMESTAMP NULL,
  KEY idx_ll_customer (tenant_id, customer_id, created_at)
);
```

### 10.5 Billing (high volume)

```sql
CREATE TABLE bills (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  device_id       BIGINT UNSIGNED NOT NULL,
  user_id         BIGINT UNSIGNED NOT NULL,        -- cashier
  bill_no         VARCHAR(30) NOT NULL,            -- {device_code}-{yyMMdd}-{seq}
  order_type      ENUM('dine_in','takeaway','parcel','qr_order') NOT NULL,
  table_id        BIGINT UNSIGNED NULL,
  customer_id     BIGINT UNSIGNED NULL,
  status          ENUM('open','paid','tab','cancelled','refunded') NOT NULL,
  subtotal        DECIMAL(12,2) NOT NULL,
  discount        DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount_reason VARCHAR(120) NULL,
  tax_total       DECIMAL(12,2) NOT NULL DEFAULT 0,
  cgst            DECIMAL(12,2) NOT NULL DEFAULT 0,
  sgst            DECIMAL(12,2) NOT NULL DEFAULT 0,
  igst            DECIMAL(12,2) NOT NULL DEFAULT 0,
  round_off       DECIMAL(6,2)  NOT NULL DEFAULT 0,
  total           DECIMAL(12,2) NOT NULL,
  is_gst_bill     TINYINT(1) NOT NULL DEFAULT 0,
  print_count     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  billed_at       TIMESTAMP NOT NULL,              -- device time of bill
  business_date   DATE NOT NULL,                   -- cafe's trading day (handles after-midnight)
  synced_at       TIMESTAMP NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_bill_uuid (tenant_id, client_uuid),
  UNIQUE KEY uq_bill_no (tenant_id, outlet_id, bill_no),
  KEY idx_bill_outlet_date (tenant_id, outlet_id, business_date),
  KEY idx_bill_status_date (tenant_id, status, business_date),
  KEY idx_bill_customer (tenant_id, customer_id, billed_at),
  KEY idx_bill_user_date (tenant_id, user_id, business_date)   -- staff leakage reports
);

CREATE TABLE bill_items (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  bill_id         BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  item_id         BIGINT UNSIGNED NOT NULL,
  variant_id      BIGINT UNSIGNED NULL,
  name_snapshot   VARCHAR(150) NOT NULL,           -- name at time of sale
  qty             DECIMAL(12,3) NOT NULL,
  unit_price      DECIMAL(12,2) NOT NULL,          -- incl. variant + add-ons
  discount        DECIMAL(12,2) NOT NULL DEFAULT 0,
  tax_rate        DECIMAL(5,2)  NOT NULL DEFAULT 0,
  tax_amount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  line_total      DECIMAL(12,2) NOT NULL,
  kot_no          SMALLINT UNSIGNED NULL,
  note            VARCHAR(255) NULL,               -- 'less sugar'
  business_date   DATE NOT NULL,                   -- denormalised for item reports
  created_at      TIMESTAMP NULL,
  UNIQUE KEY uq_bi_uuid (tenant_id, client_uuid),
  KEY idx_bi_bill (bill_id),
  KEY idx_bi_item_date (tenant_id, item_id, business_date)
);

CREATE TABLE bill_item_addons (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  bill_item_id    BIGINT UNSIGNED NOT NULL,
  addon_id        BIGINT UNSIGNED NOT NULL,
  name_snapshot   VARCHAR(80) NOT NULL,
  price           DECIMAL(12,2) NOT NULL,
  KEY idx_bia_item (bill_item_id)
);

CREATE TABLE bill_payments (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  bill_id         BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  mode            ENUM('cash','upi','card','tab','other') NOT NULL,
  amount          DECIMAL(12,2) NOT NULL,
  reference       VARCHAR(120) NULL,               -- UPI ref if captured
  business_date   DATE NOT NULL,
  created_at      TIMESTAMP NULL,
  UNIQUE KEY uq_bp_uuid (tenant_id, client_uuid),
  KEY idx_bp_bill (bill_id),
  KEY idx_bp_mode_date (tenant_id, mode, business_date)
);

CREATE TABLE bill_events (                          -- audit trail + leakage detection
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  bill_id         BIGINT UNSIGNED NULL,
  bill_client_uuid CHAR(36) NOT NULL,              -- resolves even if bill syncs later
  user_id         BIGINT UNSIGNED NOT NULL,
  action          ENUM('item_removed','cancelled','deleted_after_print','discount',
                       'price_override','reprint','refund','payment_changed') NOT NULL,
  amount          DECIMAL(12,2) NULL,
  reason          VARCHAR(255) NULL,
  meta            JSON NULL,
  occurred_at     TIMESTAMP NOT NULL,
  business_date   DATE NOT NULL,
  created_at      TIMESTAMP NULL,
  UNIQUE KEY uq_be_uuid (tenant_id, client_uuid),
  KEY idx_be_bill_uuid (tenant_id, bill_client_uuid),
  KEY idx_be_action_date (tenant_id, action, business_date),
  KEY idx_be_user_date (tenant_id, user_id, business_date)
);
```

### 10.6 Stock (Pro)

```sql
CREATE TABLE ingredients (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  name            VARCHAR(120) NOT NULL,
  unit            ENUM('g','kg','ml','l','pcs') NOT NULL,
  cost_per_unit   DECIMAL(12,4) NULL,
  reorder_level   DECIMAL(12,3) NULL,
  supplier_id     BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_ing_name (tenant_id, name)
);

CREATE TABLE recipe_items (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  item_id         BIGINT UNSIGNED NOT NULL,
  variant_id      BIGINT UNSIGNED NULL,
  ingredient_id   BIGINT UNSIGNED NOT NULL,
  qty             DECIMAL(12,3) NOT NULL,          -- per 1 unit sold
  UNIQUE KEY uq_recipe (tenant_id, item_id, variant_id, ingredient_id),
  KEY idx_recipe_ing (tenant_id, ingredient_id)
);

CREATE TABLE outlet_stock (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  ingredient_id   BIGINT UNSIGNED NOT NULL,
  qty_on_hand     DECIMAL(12,3) NOT NULL DEFAULT 0,
  updated_at      TIMESTAMP NULL,
  UNIQUE KEY uq_stock (tenant_id, outlet_id, ingredient_id)
);

CREATE TABLE stock_movements (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  ingredient_id   BIGINT UNSIGNED NOT NULL,
  type            ENUM('purchase','sale','wastage','adjustment','transfer') NOT NULL,
  qty             DECIMAL(12,3) NOT NULL,          -- + in, − out
  ref_type        VARCHAR(30) NULL,                -- bill, supplier_bill
  ref_id          BIGINT UNSIGNED NULL,
  business_date   DATE NOT NULL,
  created_at      TIMESTAMP NULL,
  KEY idx_sm_ing_date (tenant_id, outlet_id, ingredient_id, business_date),
  KEY idx_sm_ref (ref_type, ref_id)
);
```

### 10.7 Bookkeeping

```sql
CREATE TABLE expense_categories (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NULL,            -- NULL = system default
  name            VARCHAR(80) NOT NULL,            -- Raw material, Gas, Rent, Salary, Repairs
  code            VARCHAR(30) NOT NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_expcat (tenant_id, code)
);

CREATE TABLE expenses (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  user_id         BIGINT UNSIGNED NOT NULL,
  category_id     BIGINT UNSIGNED NOT NULL,
  supplier_id     BIGINT UNSIGNED NULL,
  amount          DECIMAL(12,2) NOT NULL,
  mode            ENUM('cash','upi','card','bank','credit') NOT NULL DEFAULT 'cash',
  note            VARCHAR(255) NULL,
  source          ENUM('manual','voice','photo') NOT NULL DEFAULT 'manual',
  photo_path      VARCHAR(255) NULL,
  gst_amount      DECIMAL(12,2) NULL,              -- for input credit (v2)
  business_date   DATE NOT NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  UNIQUE KEY uq_exp_uuid (tenant_id, client_uuid),
  KEY idx_exp_outlet_date (tenant_id, outlet_id, business_date),
  KEY idx_exp_cat_date (tenant_id, category_id, business_date)
);

CREATE TABLE suppliers (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  name            VARCHAR(150) NOT NULL,
  phone           VARCHAR(20) NULL,
  gstin           VARCHAR(15) NULL,
  payment_terms_days SMALLINT UNSIGNED NULL,
  balance_due     DECIMAL(12,2) NOT NULL DEFAULT 0, -- server-computed cache
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL, deleted_at TIMESTAMP NULL,
  KEY idx_sup_tenant_name (tenant_id, name)
);

CREATE TABLE supplier_bills (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  supplier_id     BIGINT UNSIGNED NOT NULL,
  bill_ref        VARCHAR(60) NULL,
  bill_date       DATE NOT NULL,
  due_date        DATE NULL,
  amount          DECIMAL(12,2) NOT NULL,
  gst_amount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  paid_amount     DECIMAL(12,2) NOT NULL DEFAULT 0,
  status          ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  photo_path      VARCHAR(255) NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_sb_status_due (tenant_id, status, due_date),   -- due reminders
  KEY idx_sb_supplier (tenant_id, supplier_id, bill_date)
);

CREATE TABLE supplier_payments (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  supplier_id     BIGINT UNSIGNED NOT NULL,
  supplier_bill_id BIGINT UNSIGNED NULL,
  amount          DECIMAL(12,2) NOT NULL,
  mode            ENUM('cash','upi','bank','other') NOT NULL,
  reference       VARCHAR(120) NULL,
  paid_on         DATE NOT NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_spay_supplier (tenant_id, supplier_id, paid_on)
);

CREATE TABLE cash_days (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  client_uuid     CHAR(36) NOT NULL,
  business_date   DATE NOT NULL,
  opening_cash    DECIMAL(12,2) NOT NULL DEFAULT 0,
  cash_sales      DECIMAL(12,2) NOT NULL DEFAULT 0,
  cash_expenses   DECIMAL(12,2) NOT NULL DEFAULT 0,
  expected_cash   DECIMAL(12,2) NOT NULL DEFAULT 0,
  counted_cash    DECIMAL(12,2) NULL,
  difference      DECIMAL(12,2) NULL,              -- counted − expected
  closed_by       BIGINT UNSIGNED NULL,
  closed_at       TIMESTAMP NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_cash_day (tenant_id, outlet_id, business_date),
  UNIQUE KEY uq_cash_uuid (tenant_id, client_uuid)
);

CREATE TABLE ca_exports (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  period_start    DATE NOT NULL,
  period_end      DATE NOT NULL,
  format          ENUM('xlsx','tally_xml','csv') NOT NULL,
  file_path       VARCHAR(255) NULL,
  status          ENUM('queued','ready','failed') NOT NULL,
  requested_by    BIGINT UNSIGNED NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_cae_tenant_period (tenant_id, period_start)
);
```

### 10.8 Pre-aggregated reporting tables

```sql
CREATE TABLE daily_summaries (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  business_date   DATE NOT NULL,
  bills_count     INT UNSIGNED NOT NULL DEFAULT 0,
  gross_sales     DECIMAL(14,2) NOT NULL DEFAULT 0,
  discounts       DECIMAL(14,2) NOT NULL DEFAULT 0,
  tax_total       DECIMAL(14,2) NOT NULL DEFAULT 0,
  net_sales       DECIMAL(14,2) NOT NULL DEFAULT 0,
  cash_sales      DECIMAL(14,2) NOT NULL DEFAULT 0,
  upi_sales       DECIMAL(14,2) NOT NULL DEFAULT 0,
  card_sales      DECIMAL(14,2) NOT NULL DEFAULT 0,
  tab_sales       DECIMAL(14,2) NOT NULL DEFAULT 0,
  expenses        DECIMAL(14,2) NOT NULL DEFAULT 0,
  est_profit      DECIMAL(14,2) NOT NULL DEFAULT 0, -- net_sales − expenses
  cancelled_count INT UNSIGNED NOT NULL DEFAULT 0,
  cancelled_value DECIMAL(14,2) NOT NULL DEFAULT 0,
  avg_bill_value  DECIMAL(12,2) NOT NULL DEFAULT 0,
  hourly_sales    JSON NULL,                       -- {"08":1200,"09":3400,...}
  top_items       JSON NULL,                       -- [{"item_id":12,"qty":40,"rev":800},...]
  recalculated_at TIMESTAMP NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_ds (tenant_id, outlet_id, business_date)
);

CREATE TABLE item_daily_sales (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  business_date   DATE NOT NULL,
  item_id         BIGINT UNSIGNED NOT NULL,
  variant_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,  -- 0 = no variant (keeps unique key simple)
  qty             DECIMAL(12,3) NOT NULL DEFAULT 0,
  revenue         DECIMAL(14,2) NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_ids (tenant_id, outlet_id, business_date, item_id, variant_id),
  KEY idx_ids_item (tenant_id, item_id, business_date)
);

CREATE TABLE monthly_summaries (                    -- monthly P&L, GST summary
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NOT NULL,
  month           CHAR(7) NOT NULL,                -- '2026-12'
  net_sales       DECIMAL(14,2) NOT NULL DEFAULT 0,
  expenses        DECIMAL(14,2) NOT NULL DEFAULT 0,
  expenses_by_cat JSON NULL,
  est_profit      DECIMAL(14,2) NOT NULL DEFAULT 0,
  output_gst      JSON NULL,                       -- by rate
  input_gst       DECIMAL(14,2) NOT NULL DEFAULT 0,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_ms (tenant_id, outlet_id, month)
);
```

### 10.9 Alerts, messaging, sync logs

```sql
CREATE TABLE alerts (                               -- theft / leakage / low stock / dues
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  outlet_id       BIGINT UNSIGNED NULL,
  type            ENUM('deleted_after_print','excess_cancellations','excess_discount',
                       'cash_mismatch','low_stock','supplier_due','tab_overdue') NOT NULL,
  severity        ENUM('info','warning','critical') NOT NULL DEFAULT 'warning',
  user_id         BIGINT UNSIGNED NULL,            -- staff member involved
  ref_type        VARCHAR(30) NULL,
  ref_id          BIGINT UNSIGNED NULL,
  message         VARCHAR(500) NOT NULL,
  data            JSON NULL,
  sent_whatsapp   TINYINT(1) NOT NULL DEFAULT 0,
  acknowledged_at TIMESTAMP NULL,
  business_date   DATE NOT NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  KEY idx_alert_tenant_date (tenant_id, business_date),
  KEY idx_alert_type_date (tenant_id, type, business_date),
  KEY idx_alert_user (tenant_id, user_id, business_date)
);

CREATE TABLE alert_rules (                          -- per-tenant thresholds
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  type            VARCHAR(40) NOT NULL,
  config          JSON NOT NULL,                   -- {"max_cancellations_per_day":3}
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_alert_rule (tenant_id, type)
);

CREATE TABLE whatsapp_messages (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  to_phone        VARCHAR(20) NOT NULL,
  template        VARCHAR(80) NOT NULL,            -- bill, nightly_summary, alert, tab_statement, offer
  payload         JSON NOT NULL,
  ref_type        VARCHAR(30) NULL,
  ref_id          BIGINT UNSIGNED NULL,
  status          ENUM('queued','sent','delivered','read','failed') NOT NULL DEFAULT 'queued',
  provider_msg_id VARCHAR(120) NULL,
  attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  error           VARCHAR(255) NULL,
  cost            DECIMAL(8,4) NULL,
  sent_at         TIMESTAMP NULL,
  created_at      TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_wa_provider (provider_msg_id),
  KEY idx_wa_tenant_created (tenant_id, created_at),
  KEY idx_wa_status_created (status, created_at)   -- retry job
);

CREATE TABLE sync_logs (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id       BIGINT UNSIGNED NOT NULL,
  device_id       BIGINT UNSIGNED NOT NULL,
  direction       ENUM('push','pull') NOT NULL,
  records_in      INT UNSIGNED NOT NULL DEFAULT 0,
  records_ok      INT UNSIGNED NOT NULL DEFAULT 0,
  records_failed  INT UNSIGNED NOT NULL DEFAULT 0,
  duration_ms     INT UNSIGNED NOT NULL DEFAULT 0,
  errors          JSON NULL,
  app_version     VARCHAR(20) NULL,
  created_at      TIMESTAMP NULL,
  KEY idx_sl_tenant_created (tenant_id, created_at),
  KEY idx_sl_device_created (device_id, created_at)
);
```

Laravel's standard tables are also used unchanged: `jobs`, `failed_jobs`, `job_batches`, `cache`, `sessions`, `password_reset_tokens`, `personal_access_tokens`.

---

## 11. Local SQLite schema on the phone (offline store)

Mirrors only what the device needs; no platform or reporting tables.

| Table | Purpose | Sync |
| --- | --- | --- |
| categories, items, item_variants, addon_groups, addons, item_addon_groups, combos, tax_rates, dining_tables | Menu for billing | Pulled (delta) |
| customers | Phone lookup, tabs, loyalty | Pulled + new ones pushed |
| settings, entitlements | Printer, bill format, feature flags | Pulled |
| bills, bill_items, bill_item_addons, bill_payments | Sales | Pushed; `sync_status` pending / synced / failed |
| bill_events | Audit trail | Pushed |
| expenses, cash_days | Bookkeeping | Pushed |
| outbox | Ordered queue of records waiting to sync | Local only |
| sync_state | Last `since` timestamp, last success | Local only |

Rules: every local row has `client_uuid`; nothing is deleted locally until the server confirms it; synced bills older than 30 days are pruned from the phone.

---

## 12. Index and query checklist

- Every tenant table: index starts with `tenant_id`; date ranges use `business_date` last in the index.
- Unique `(tenant_id, client_uuid)` on every table the phone writes.
- Reports read `daily_summaries`, `item_daily_sales`, `monthly_summaries` only.
- Use `whereBetween('business_date', …)`, never `whereDate()`.
- `Model::preventLazyLoading()` in non-production; Telescope to keep < 10 queries per request.
- Run `EXPLAIN` on every report query before release; no `type: ALL` on tenant tables.
- Partition `bills`, `bill_items`, `bill_events` by `business_date` (yearly RANGE) only after they pass ~50M rows; not needed for Version 1.

---

## 13. Open decisions

- Payment gateway for UPI AutoPay (Razorpay, Cashfree, PhonePe PG) and its webhook format.
- WhatsApp Business API provider (direct Meta Cloud API or a BSP) and per-message cost.
- Object storage provider (S3-compatible) and region.
- Final plan prices and trial length after the first 20 pilot cafes.
