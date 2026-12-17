# Setup plan — Cafe POS backend

Work top to bottom. Each phase ends with its done-when checks, `php artisan test`, Pint, and a commit.

---

## Phase 0 — Preflight

- [ ] Report `php -v`, `php artisan --version`, `composer -V`, MySQL version, Redis availability, OS.
- [ ] `git init` if needed; `.gitignore` covers `.env`, `/vendor`, `/node_modules`, `/storage/*.key`.
- [ ] Create MySQL database `cafe_pos` and `cafe_pos_test`; set `.env` and `.env.testing`.
- [ ] Set `APP_TIMEZONE=UTC`, `APP_LOCALE=en`.

**Done when:** `php artisan migrate:status` connects to MySQL; versions are written in the progress log.

## Phase 1 — Packages and config

- [ ] `php artisan install:api` (Sanctum + `routes/api.php`).
- [ ] Install: `laravel/horizon`, `predis/predis` (or phpredis), `filament/filament`, `barryvdh/laravel-dompdf`, `maatwebsite/excel`.
- [ ] Dev: `laravel/telescope`, `larastan/larastan`, Pint (already present).
- [ ] Queues `sync`, `whatsapp`, `ai`, `reports` in Horizon config with priorities in that order.
- [ ] `AppServiceProvider`: prevent lazy loading (non-prod), strict mode, `Model::shouldBeStrict()` in local.
- [ ] Rate limiters: `api` (120/min per tenant), `sync` (30/min), `otp` (5/min per phone).
- [ ] JSON error rendering per CLAUDE.md format.

**Done when:** `php artisan horizon` (or `queue:work`) starts; a test route returns the JSON error format; Larastan runs.

## Phase 2 — Migrations and seeders

- [ ] One migration per table from `docs/cafe-pos-architecture-and-schema.md` section 10, in dependency order.
- [ ] Add `activity_logs` (functional spec section 0).
- [ ] Seeders: plans (free, pro, business), features (all keys used in the spec), plan_features, expense categories, demo tenant (`DemoCafeSeeder`).

Feature keys: `loyalty`, `stock`, `qr_ordering`, `monthly_tabs`, `theft_alerts`, `supplier_dues`, `monthly_pnl`, `multi_outlet`, `gst_summary`, `ca_access`, `ca_export`, `ai_menu_scan` (limit), `staff_users` (limit), `whatsapp_msgs` (limit).

**Done when:** `php artisan migrate:fresh --seed` runs clean; `SHOW INDEX` on `bills` matches the schema doc.

## Phase 3 — Models, enums, tenancy

- [ ] Models for every table with casts, relations, `$fillable`.
- [ ] `BelongsToTenant` trait (global scope + creating hook) on all tenant models.
- [ ] Enums for every ENUM column.
- [ ] Factories for tenant, outlet, user, device, item, customer, bill.
- [ ] `Support\Money`, `Support\BillNumber`.

**Done when:** a test proves tenant A can't read tenant B's items, bills or customers through any model query.

## Phase 4 — Auth and devices

- [ ] `POST /auth/otp`, `POST /auth/verify` (SMS via interface; `log` driver locally).
- [ ] Sign-up creates tenant + outlet A1 + owner user + subscription (Free).
- [ ] `POST /devices/register` → Sanctum token bound to device → tenant + outlet.
- [ ] `POST /auth/pin` staff PIN login on a device; 5 wrong → 5-min lock.
- [ ] Staff CRUD (owner only); `ResolveTenant`, `EnsureRole` middleware.
- [ ] `ActivityLogger` service + `auth.*`, `tenant.created`, `device.*`, `staff.*` events.

**Done when:** feature tests cover sign-up, device token, PIN lock, role denial; no OTP or PIN appears in any log.

## Phase 5 — Plans, entitlements, subscriptions

- [ ] `Entitlements` service (resolution order from schema doc section 5) + Redis cache + invalidation.
- [ ] `feature:{key}` middleware → 402 `feature_locked`.
- [ ] `feature_usage` counting for limit features.
- [ ] `GET /entitlements`, `GET /subscription`, `POST /subscription/trial`, `POST /subscription/autopay` (gateway interface + fake).
- [ ] Subscription state machine: trial → active → past_due → expired / cancelled; webhook endpoint for gateway.
- [ ] `feature_change_logs` written by an observer on plan_features, overrides, add-ons.

**Done when:** tests cover kill switch, override beats plan, expired add-on ignored, billing works on expired plan, cache clears on change.

## Phase 6 — Menu and menu scan

- [ ] CRUD: categories, items, variants, add-on groups, add-ons, combos, tax rates, dining tables.
- [ ] `GET /sync/pull?since=` returns menu, settings, customers, entitlements deltas + tombstones.
- [ ] Menu scan: upload images → `menu_scans` row → `ScanMenuWithAI` job (Gemini interface + fake) → `review` status → `POST /menu/scans/{id}/confirm` creates items in one transaction.
- [ ] Price change > 20% → `menu.price_changed` + alert hook.

**Done when:** pull returns only changed rows; scan confirm is atomic; `ai_menu_scan` limit enforced.

## Phase 7 — Billing sync (core)

- [ ] `POST /sync/push` with bills, bill_items, addons, payments, bill_events, expenses, cash_days (max 50 per type).
- [ ] Idempotent upsert on `client_uuid`; per-record result in response.
- [ ] Server recomputes totals; mismatch logged to `sync_logs.errors`.
- [ ] After commit dispatch: `UpdateDailySummaries`, `UpdateItemDailySales`, `EvaluateLeakageRules`, `DeductStock` (queue `sync`).
- [ ] Tab payments update `customer_ledger` and cached balance.

**Done when:** pushing the same batch twice gives identical DB state; 50-bill batch < 500 ms locally; summaries match raw bills in a test.

## Phase 8 — Customers, expenses, suppliers, stock, day close

- [ ] Customers CRUD, tabs (Pro), loyalty rules + ledger (Pro).
- [ ] Expenses CRUD + voice/photo parse jobs (AI interface + fake).
- [ ] Suppliers, supplier bills, payments, due reminders.
- [ ] Ingredients, recipes, outlet stock, stock movements, low-stock check.
- [ ] `POST /cash-days/close` with expected vs counted; reopen (owner only).
- [ ] All log events from functional spec sections 8–12.

**Done when:** each module has feature tests incl. locked-feature 402 and cross-tenant isolation.

## Phase 9 — Alerts, notifications, scheduler

- [x] `AlertEngine` with rules from functional spec section 14; per-tenant thresholds in `alert_rules`.
- [x] `WhatsAppChannel` (log driver + provider interface) writing `whatsapp_messages`; retry job.
- [x] Scheduler entries from functional spec section 19 (tenant timezone for nightly summary).
- [x] Nightly summary, tab statements (PDF via dompdf), trial reminders.

**Done when:** a cancelled-after-print bill raises a critical alert and a queued WhatsApp message; `schedule:list` matches the spec.

## Phase 10 — Reports API

- [ ] `GET /reports/daily`, `/reports/items`, `/reports/hourly`, `/reports/staff`, `/reports/pnl` (Pro), `/reports/gst` (Business).
- [ ] Read only summary tables; `RecalculateYesterday` job.

**Done when:** every report endpoint runs ≤ 5 queries (assert in tests).

## Phase 11 — Super-admin panel (Filament, `/admin`)

- [ ] Admin auth on `admin_users`.
- [ ] Resources: tenants (plan, usage, devices, last sync), plans, features, plan × feature toggle grid, overrides, add-ons, subscriptions, payments, change log, sync health.
- [ ] Actions: extend trial, suspend/reactivate, bulk grandfather, read-only impersonation (time-limited, logged).
- [ ] Theme from `docs/cafe-pos-color-palettes.md` (Ultraviolet light, Midnight neon dark).

**Done when:** every admin action writes `feature_change_logs` or `activity_logs`.

## Phase 12 — CA panel (Filament, `/ca`)

- [ ] CA login (`users.role = ca`), read-only views: GST summary, monthly P&L, expenses, sales.
- [ ] Export request → queued job → Excel/CSV/Tally XML in storage → download link.

**Done when:** CA can't see another tenant or write anything (tests).

## Phase 13 — Hardening

- [ ] Larastan level 6 clean; Pint clean.
- [ ] `EXPLAIN` every report and sync query; no full scans on tenant tables.
- [ ] Load test: 50 concurrent devices pushing 50-bill batches.
- [ ] API docs (Scribe or OpenAPI) for the Flutter developer.
- [ ] Production checklist: `config:cache`, `route:cache`, `event:cache`, OPcache, Octane decision, Sentry, backups, Horizon supervisor.

**Done when:** all checks pass and API docs are generated.

---

## Progress log

| Phase | Date | Notes / skipped |
|---|---|---|
| | | |
| 0 | 2026-12-17 | PHP 8.3.29, Laravel 13.48, Composer 2.4.1, MariaDB 10.4.32 (XAMPP, not MySQL; driver `mariadb`), Windows 11. No Redis installed. Enabled `intl` in php.ini. DBs `cafe_pos`, `cafe_pos_test` created. |
| 1 | 2026-12-17 | All packages installed (Horizon via --ignore-platform-req pcntl/posix; Windows). Horizon cannot run locally (no Redis/pcntl); use `queue:work` with database queue; switch to redis on Linux prod. JSON error format `{error:{code,message,details}}` chosen (none was specified). Rate limiters, strict mode, Larastan lvl 6 done. |
| 9 | 2026-12-17 | `AlertEngine` (rules + defaults: deleted_after_print critical, excess_cancellations 3/day per staff, excess_discount 20% or ₹200, price_override, payment_changed, cash_mismatch ₹100, supplier_due 2 days, tab_overdue 30 days, unsynced_device 24 h; per-tenant `alert_rules` config or off; bill-event rules need `theft_alerts`) run by `EvaluateLeakageRules` after sync push. `AlertService` logs `alert.raised`; critical alerts go to the owner (`tenants.phone`) on WhatsApp at once (`alert.sent`), warnings go in the nightly summary. New migration adds alert types price_override, payment_changed, unsynced_device. API (owner/manager, `theft_alerts`): `GET alerts` (from/to/type/open), `POST alerts/{id}/acknowledge`, `GET alert-rules`, `PUT alert-rules/{type}` (`alert.rule_changed`). WhatsApp: `WhatsAppProvider` + `LogWhatsAppProvider`, `WhatsAppChannel` writes `whatsapp_messages` and counts `whatsapp_msgs` (nothing queued past the limit, so Free sends none), `SendWhatsAppMessage` on queue `whatsapp`. Schedule (spec 19): WhatsApp retry every 5 min (max 5 attempts), unsynced check every 15 min, nightly summary hourly at each tenant's local 23:00, recalc yesterday 02:00, menu photo cleanup (> 30 days) 03:00, tab statements (dompdf PDF in `storage/app/statements`) on the 1st at 09:00, reminders (trial ending in 3 days, overrides expiring, tab overdue, supplier dues; replaces the 09:00 supplier job) 10:00; fixed-time jobs use Asia/Kolkata. Each run logs one `job.*` row with start, end, count, failures. Not done: real WhatsApp provider and delivery webhooks, reading the provider's real templates. |
| 8 | 2026-12-17 | `customers` CRUD (cashier can add/edit; phone unique per tenant; tab fields need `monthly_tabs`), `customers/{id}/ledger`, `tab-payments` (`monthly_tabs`), `customers/{id}/loyalty` + `loyalty/redeem` and `loyalty-rules` CRUD (`loyalty`; points_per_rupee, nth_visit_free, win_back). `expenses` CRUD (past or closed day = owner only, 403 `day_locked`; `mode: credit` needs `supplier_dues` + supplier and becomes a supplier bill), `expenses/parse` (voice/photo → `ParseExpenseWithAI` on `ai` via `FakeExpenseAiParser`). `suppliers` CRUD + `bills` + `payments` (oldest due first, 422 `overpayment`; delete blocked while dues remain) under `supplier_dues`; `SendSupplierDueReminders` daily 09:00 raises `supplier_due` alerts. `ingredients` CRUD, `GET stock` (low flag), `POST stock/movements` (purchase/wastage/adjustment/count), `GET/PUT menu/items/{id}/recipe` under `stock`; `DeductStock` deducts once per paid/tab bill and reverses once if the bill is later cancelled/refunded; low stock raises `low_stock`. `cash-days/{date}`, `open` (opening = last counted cash), `close` (recomputes, short > ₹100 raises `cash_mismatch`), owner-only `reopen` (reason). Sync push now earns loyalty and logs `tab.limit_exceeded`. Not done: `customers` push type / `customer_client_uuid` in bills (phone app still sends customer_id), real expense AI parser. |
| 7 | 2026-12-17 | `POST /api/v1/sync/push` (device-bound tokens only, `throttle:sync`, max 50 per type): bills with nested items/addons/payments, bill_events, expenses, cash_days. Per-record result `created/updated/duplicate/rejected` (+ errors/warnings); bad records rejected individually. Idempotent: keys locked `FOR UPDATE` inside a transaction (retried 3x on deadlock); paid bills immutable, a held `open` bill may be replaced once by its final version; expenses/cash days update only when values change. `BillTotals` recomputes lines/subtotal/tax/total/payments; mismatches kept as sent but returned as warnings and logged to `sync_logs.errors`. Events derive bill status (cancel/delete-after-print -> cancelled, full refund -> refunded) whichever arrives first; tab bills write `customer_ledger` charges (reversed on cancel/refund) and refresh `tab_balance`; visit_count/last_visit_at updated. Activity logs: bill.completed/cancelled/refunded/reprinted/payment_changed/price_overridden, tab.charged, expense.*. Jobs on queue `sync` after commit: `UpdateDailySummaries` (full rebuild per date, also fills cash_days expected/difference), `UpdateItemDailySales`, `DeductStock` (Pro, recipes, once per bill), `EvaluateLeakageRules` (no-op until Phase 9 AlertEngine). Bills validated by hand-written `BillPayload` (Laravel's wildcard validator took ~1 s per 50 bills). 50-bill push passes the < 500 ms test on this machine (about 200-450 ms; timing is environment-dependent, it failed at ~520 ms in the full suite before cutting a per-bill query). Fixed Phase 3 generator bug: model `Expens` -> `Expense`, and expense `category()` now points to `ExpenseCategory`. Not done: partial refunds (only full refunds change status), customers created offline (bills must use server customer ids), stock reversal on cancel, monthly_summaries. |
| 6 | 2026-12-17 | Menu CRUD under `/api/v1/menu/`: `categories`, `items` (+ `addon_group_ids`, `PATCH items/{id}/availability` for cashiers too), `variants`, `addon-groups`, `addons`, `combos`, `tax-rates`, `tables` (QR token only when `qr_ordering` is on). Reads: any token; writes: owner/manager. Logs `menu.{entity}_created/updated/deleted`; any price change logs `menu.price_changed`, and > 20% sets `alert: true` and fires `MenuPriceChanged` (alert engine listens in Phase 9). `GET sync/pull?since=` (inclusive `>=`, app upserts): tax rates, categories, items, variants, add-on groups, add-ons, tables, outlet prices, settings, customers, entitlements; soft-deleted rows as tombstones; `item_links` = combos + add-on groups to replace for each changed item (combo/link changes bump the item); outlet-scoped for devices; writes `sync_logs` (pull). Menu scan: `POST menu/scans` (1-5 images + optional phone OCR draft/confidence; ≥ 70 → review, else `ScanMenuWithAI` on queue `ai` via `MenuAiParser` + `FakeMenuAiParser`), `GET menu/scans/{id}`, `POST menu/scans/{id}/confirm` (edited draft or stored one; one transaction; reuses categories by name). Every scan counts against `ai_menu_scan`. Not done: real Gemini parser, pull pagination, scan photo cleanup job (Phase 9 scheduler). |
| 5 | 2026-12-17 | `Entitlements` service (kill switch → override → add-on → plan → off; cached at `t:{id}:ent`, TTL capped at the next override/add-on expiry; plan/feature changes bump a global version so every tenant refreshes). `feature:{key}` middleware → 402 `feature_locked` (+ `feature.locked_tapped` log). Limit features: `consume()` counts `feature_usage` atomically per month/day in tenant timezone, 402 `limit_reached`; `staff_users` counts active users, enforced on staff create/reactivate (Free = owner only). Endpoints: `GET entitlements`, `GET plans`, `GET subscription`, owner-only `POST subscription/trial`, `subscription/autopay` (`revoke: true` to revoke), `subscription/cancel`, signed `POST webhooks/gateway` (HMAC header `X-Gateway-Signature`). `PaymentGateway` interface + `FakeGateway`. `SubscriptionService` state machine, run hourly by `subscriptions:process`: trial end charges → active; failed charge retried every 24 h, 4 attempts → past_due (features stay on) → expired 7 days after last failure (features lock, billing never). Cancel keeps features to period end. Charge = plan + recurring add-ons + 18% GST. `feature_change_logs` + cache clear via observer on plans, features, plan_features, overrides, add-ons, subscriptions. Assumed: one trial per tenant ever; GST 18%; retry/grace in `config/cafe.php`. Not done: downgrade-at-period-end, real gateway. |
| 4 | 2026-12-17 | `/api/v1`: `POST auth/otp`, `auth/verify` (OTP via `SmsSender`; `LogSmsSender` logs masked phone only, never the code; set `CAFE_OTP_FIXED_CODE` locally to get a known code), `devices/register`, `devices` (list), `DELETE devices/{id}`, `devices/staff` (roster, device token), `auth/pin`, `auth/logout`, `staff` CRUD (owner only). Two token kinds: device token (abilities `device`, `device:ID`) and user token (`user`, `device:ID` after PIN login; OTP session has no device). `ResolveTenant` (runs before route binding) sets TenantContext; `EnsureRole`; `ApiException` -> error JSON. Casts moved from `casts()` to `$casts` so Larastan sees enum types. In tests, `TestCase::call` forgets auth guards between requests. |
| 3 | 2026-12-17 | 55 models (generated; fillable, casts, relations, SoftDeletes), 38 backed enums in `App\Enums` (named `{Model}{Column}`), `BelongsToTenant` + `TenantScope` + scoped `TenantContext` (context = explicit set/run, else authenticated user/device `tenant_id`; **no context = unscoped**, so Phase 4 `ResolveTenant` must set it; admin/CLI use withoutGlobalScopes). Unscoped on purpose: tenants, plans, features, plan_features, admin_users, activity_logs, feature_change_logs; ExpenseCategory sees own + system rows. Factories: tenant, outlet, user, device, category, item, customer, bill. `Support\Money` (integer paise), `Support\BillNumber` (`D1-261217-0007`, seq padded to 4). Tests use `RefreshDatabaseFast` (migrate, not migrate:fresh — fresh takes ~3 min on MariaDB); phpunit now uses `cafe_pos_test` on MariaDB. Isolation test sweeps every scoped model. |
| 2 | 2026-12-17 | 55 table migrations (one per table, names/indexes per schema doc; default users migration replaced, framework tables kept). NOT NULL timestamps use `dateTime` (MariaDB auto-ON UPDATE quirk). Added `activity_logs`. Seeders: plans, features, plan_features, expense categories, DemoCafeSeeder (admin@cafepos.test / password; owner PIN 1234, cashier PIN 1111). Assumed limits: ai_menu_scan 3/20/50 per month, staff_users 1/5/unlimited, whatsapp_msgs 0/500/2000; Business yearly price 4999 — adjust as needed. `bills` indexes verified. |
