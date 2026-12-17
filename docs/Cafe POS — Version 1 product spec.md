# Cafe POS — Version 1 product spec

Dec 14, 2026 · @meldify

## Overview

Version 1 is a phone-first POS for small cafes, tea stalls and snack outlets in India that shows owners their real daily profit and catches leakage, not just sales.

- **Target customer:** single-outlet cafes with 1–3 staff that use no POS today or abandoned one as too complex. Not chains, and not Petpooja's existing customers.
- **Positioning:** "Other POS apps show your sales. Ours shows your profit and catches staff theft, on WhatsApp."
- **Platforms:** Android app (Flutter) for billing; Laravel backend with web panels for super admin, CA and (later) owner.
- **Languages:** English and Hindi for Version 1. Others only on demand, behind feature flags.
- **Hardware:** the owner's Android phone plus an optional Bluetooth thermal printer (about ₹1,500). No proprietary hardware.
- **Non-negotiable:** billing works offline and is never locked, even when a subscription expires.

## Plans, pricing and trial

Billing is free forever; revenue comes from paid features, with a 30-day trial of the paid tier. All prices below are starting guesses to test with the first 20 cafes.

| Plan | Price | Includes |
| --- | --- | --- |
| Free | ₹0 | Billing, KOT, offline sync, daily sales report, expense entry, cash book, nightly profit summary, 3 menu scans |
| Pro | ₹299/month or ₹2,999/year | Free + loyalty and WhatsApp offers, stock tracking, QR table ordering, monthly tabs, supplier dues, monthly P&L, staff logins, theft alerts |
| Business | ₹499/month | Pro + multi-outlet, GST summary, CA export and CA login, priority support |
| Add-ons | Custom per cafe | Any feature sold to one cafe at a set price (see Feature flags) |

**Trial rules**

1. Trial unlocks paid features only; billing stays free.
2. Set up UPI AutoPay on day 1, first charge on day 31.
3. On day 25, send a WhatsApp message with the trial's result in rupees (for example, customers brought back by loyalty).
4. Call or visit on day 20.
5. Offer the annual plan at trial end.
6. Count cafes that billed 50+ orders during the trial as qualified; don't chase the rest.
7. Test a 14-day trial against 30 days with the first 20 cafes.

## Core features (free)

The free tier covers everything a cafe needs to bill and close the day, so the app is useful from the first hour.

**Setup**

- Menu from a photo of the menu card (see Menu scan), plus quick manual entry and CSV import
- Categories, items, variants (size, sugar level), add-ons, combos
- Tax settings per category; GST and non-GST billing
- English and Hindi interface

**Billing**

- Item grid with search and quick quantity buttons
- Order types: dine-in by table, takeaway, parcel; hold and resume orders
- Kitchen order slip (KOT) to the kitchen printer
- Discounts, split payment (cash + UPI), UPI QR with the exact bill amount
- Bill printed on a Bluetooth thermal printer or sent on WhatsApp
- Works offline; bills sync when the internet returns

**Control and day close**

- Owner and cashier roles; every cancelled or deleted bill is logged
- Day close: cash count, cash vs UPI split, shortfall flagged
- Daily sales report by item and by hour
- Expense entry and cash book (see Bookkeeping)
- Nightly WhatsApp summary with sales, expenses and estimated profit

## Paid features

Paid features are the ones that bring a cafe more money or stop it losing money, which is what owners will pay for.

| Feature | Plan | What the owner gets |
| --- | --- | --- |
| WhatsApp loyalty and offers | Pro | Repeat-visit rewards and "we miss you" offers sent automatically |
| Stock tracking | Pro | Recipe-linked stock deduction, low-stock alerts |
| QR table ordering | Pro | Customers order from their phones; fewer staff needed at rush hour |
| Monthly tabs | Pro | Offices and regulars billed monthly with a UPI link |
| Theft and leakage alerts | Pro | Instant WhatsApp alerts on deleted bills, unusual discounts, cash mismatch |
| Staff logins | Pro (free: 2) | Separate logins per staff member with an action log |
| Supplier dues and monthly P&L | Pro | What you owe, what you earned, in plain language |
| Multi-outlet | Business | One owner account, several outlets, side-by-side reports |
| GST summary and CA export | Business | Return-ready figures and a monthly export for the accountant |

## Advanced features by version

Version 1 launches with three features that set the product apart; the rest follow once cafes are paying. Check each claim against free trials of Petpooja, SlickPOS, Zoho POS and DineOpen before using it in marketing.

| Version | Feature | What it does |
| --- | --- | --- |
| 1 | Nightly profit on WhatsApp | Owner logs expenses by voice or photo; gets revenue minus costs every night |
| 1 | Theft and leakage alerts | Flags deleted bills, unusual cancellations or discounts, cash mismatch, by staff member |
| 1 | Monthly tabs for regulars | Orders added to an office's or regular's tab; month-end bill with UPI link |
| 2 | Voice billing | "2 cutting, 1 maska bun" becomes a bill during rush hour |
| 2 | Prep forecasts | Suggests how much to prepare from day of week, weather and events |
| 2 | Menu advice | Flags low-margin best-sellers and suggests prices and combos |
| 2 | Google review booster | Happy customers are asked for a review after the WhatsApp bill; complaints go privately to the owner |
| 3 | Staff attendance and advances | Selfie check-in, salary advances, monthly payroll |
| 3 | Supplier reorders | Low stock drafts a WhatsApp order to the vendor |
| 3 | Festival posters | Auto-made offer posters for WhatsApp Status |

## Bookkeeping module

Bookkeeping fills itself from daily POS activity; the owner never does accounting, and the CA gets clean data.

**Version 1 (free)**

- Expenses by voice or bill photo, auto-categorised (raw material, gas, rent, salary, repairs)
- Cash book: opening cash + sales − expenses = expected closing cash, shortfall flagged

**Version 1 (Pro)**

- Supplier dues with due-date reminders
- Customer dues, filled automatically from monthly tabs
- Monthly P&L in plain language, with notable cost changes called out

**Version 2 (Business)**

- GST summary: sales by tax rate, purchase input credit
- One-tap monthly export for the CA (Excel and Tally format)
- Read-only CA login
- Bank and UPI statement matching against bills

**Out of scope:** journal entries, balance sheet, depreciation, audit reports. Those stay in Tally with the CA.

**Sales channel:** CAs who handle 20–50 small businesses each can recommend the app because the export saves them work.

## Feature flags, plans and per-cafe add-ons

Every feature is a flag that can be moved between plans, switched off globally, or enabled for one cafe, without code changes.

**Tables**

- `features`: key, name, type (`boolean` or `limit`), `is_active` (global kill switch)
- `plans`: name, monthly and yearly price, active
- `plan_features`: plan × feature, `enabled`, `limit_value` (null = unlimited)
- `subscriptions`: tenant, plan, status (trial, active, expired, cancelled), `trial_ends_at`, `current_period_end`
- `tenant_feature_overrides`: tenant, feature, enabled, limit, reason (grandfathered, promo, support, requested), `expires_at`
- `tenant_addons`: tenant, feature, custom price, billing (monthly, yearly, one-time, free), start and end
- `feature_usage`: tenant, feature, period, used count

**Resolution order (first match wins)**

1. Global kill switch off → disabled for everyone
2. Active per-cafe override or add-on → use it
3. Cafe's current plan (trial counts as its trial plan) → `plan_features`
4. Otherwise → disabled

**Rules**

- Billing is never gated.
- Moving a feature to a paid plan uses bulk grandfathering: existing users keep it until a set date.
- No custom code per cafe. A one-cafe request is built as a normal feature, off in all plans, enabled by override.
- Every override records a reason. Track request counts; 5+ requests means the feature belongs in a plan.
- Entitlements cached in Redis for 5 minutes, cleared on any plan, override or subscription change.
- The app caches entitlements offline and shows locked features with an Upgrade button. The server re-checks every request.

**Super-admin screens**

1. Feature × plan toggle grid with limits
2. Global kill switch per feature
3. Cafe detail: plan, usage, overrides, add-ons, monthly total
4. Bulk grandfathering action
5. Change log for every pricing and flag change

## Menu scan from photo

Menu scan uses free on-device OCR first and a free AI tier only as a fallback, and the owner always confirms before anything is saved.

1. Owner takes 1–5 photos; the app compresses them to about 1600 px.
2. Google ML Kit Text Recognition v2 runs on the phone (free, offline). It reads Latin and Devanagari scripts, so English and Hindi.
3. A rule-based parser in Flutter turns OCR lines into categories, items, prices and variants:
   1. Line ending in a price → item and price
   2. Two prices on a line → variants, labelled from the header row (Half/Full)
   3. Short, uppercase or larger line with no price → category
   4. Name and price on separate lines → joined by position
   5. Confidence = share of lines matched
4. Confidence 70% or higher → review screen.
5. Below 70%, handwritten or unusual layout → photos sent to the Gemini API free tier through a Laravel queue job, with retry and backoff.
6. Review screen: low-confidence items highlighted, editable, compare with photo, then save in one transaction.

**Limits and safety**

- Feature key `ai_menu_scan`, with a scan limit per plan (Free: 3).
- Model name in config; extractor behind an interface so the provider can change.
- Menu photos deleted after 30 days.
- Move to a paid AI tier once cafes are paying; the free tier has different data handling.
- Test on 20 real menu photos before launch.

## System architecture

*Diagram: One Laravel backend serves the offline POS app and every web panel (System architecture · app, backend, data, external services)*

The app bills from local SQLite and syncs to the Laravel API in batches; anything slow (WhatsApp, AI, summaries) runs in queue workers, never inside a request.

## Database schema and indexes

Every table carries `tenant_id`, and every index starts with it. Money is `DECIMAL(10,2)`, never `FLOAT`.

| Table | Key columns | Indexes |
| --- | --- | --- |
| tenants | name, owner, phone, plan, timezone | unique(phone) |
| users | tenant\_id, name, role, pin | (tenant\_id, role) |
| categories | tenant\_id, name, sort | (tenant\_id, sort) |
| items | tenant\_id, category\_id, name, price, tax\_rate, active, updated\_at | (tenant\_id, category\_id), (tenant\_id, updated\_at) |
| item\_variants | item\_id, label, price | (item\_id) |
| bills | tenant\_id, client\_uuid, user\_id, table\_no, order\_type, total, tax, discount, payment\_mode, status, customer\_id, created\_at | unique(tenant\_id, client\_uuid), (tenant\_id, created\_at), (tenant\_id, status, created\_at), (tenant\_id, customer\_id) |
| bill\_items | bill\_id, tenant\_id, item\_id, qty, price | (bill\_id), (tenant\_id, item\_id, created\_at) |
| bill\_events | tenant\_id, bill\_id, user\_id, action (cancel, delete, discount, reprint), created\_at | (tenant\_id, created\_at), (tenant\_id, user\_id, created\_at) |
| customers | tenant\_id, name, phone, tab\_enabled, balance | unique(tenant\_id, phone) |
| expenses | tenant\_id, date, category, amount, note, photo | (tenant\_id, date) |
| suppliers / supplier\_dues | tenant\_id, supplier\_id, amount, due\_date, status | (tenant\_id, status, due\_date) |
| cash\_days | tenant\_id, date, opening, expected, counted | unique(tenant\_id, date) |
| daily\_summaries | tenant\_id, date, total\_sales, cash, upi, bills\_count, expenses, profit, top\_items (JSON) | unique(tenant\_id, date) |
| item\_daily\_sales | tenant\_id, date, item\_id, qty, revenue | unique(tenant\_id, date, item\_id) |
| menu\_scans | tenant\_id, status, draft (JSON), images, created\_at | (tenant\_id, created\_at) |
| Entitlement tables | See Feature flags | unique(tenant\_id, feature\_id) on overrides and add-ons |

**Rules**

- Equality columns first in a composite index, range columns (dates) last.
- Don't index every column; billing is mostly inserts.
- Run `EXPLAIN` on every report query; a full scan means a missing index.
- A global Eloquent scope applies `tenant_id` to every query.

## API endpoints

The Flutter app talks to one versioned REST API (`/api/v1`) with token auth per device; sync endpoints are batched and idempotent.

| Area | Method and path | Notes |
| --- | --- | --- |
| Auth | POST /auth/otp, POST /auth/verify | Phone OTP login; device token |
| Entitlements | GET /entitlements | Cached in app for offline use |
| Menu | GET /sync/menu?since= | Delta changes only |
| Menu | POST /menu/items, PATCH /menu/items/{id} | Owner edits |
| Menu scan | POST /menu/scans, GET /menu/scans/{id}, POST /menu/scans/{id}/confirm | Upload, poll status, save confirmed draft |
| Bills | POST /sync/bills | Batch of up to 50; upsert on client\_uuid |
| Bill events | POST /sync/bill-events | Cancels, deletes, discounts, reprints |
| Expenses | POST /sync/expenses | Batch; voice or photo entry parsed in a queue |
| Cash day | POST /cash-days/close | Counted cash; returns shortfall |
| Customers and tabs | GET/POST /customers, POST /customers/{id}/tab-bill | Monthly bill with UPI link |
| Reports | GET /reports/daily, GET /reports/items, GET /reports/pnl | Read from summary tables only |
| Subscription | GET /subscription, POST /subscription/autopay | Plan, trial, AutoPay mandate |
| Settings | GET/PATCH /settings | Tax, printer, language |

Web panels (super admin, CA, owner) use Laravel's session-authenticated web routes on the same backend.

## Performance rules

Billing on the phone never waits for the server; the app saves locally first and syncs in the background.

**Targets:** billing API under 150 ms, sync batch under 500 ms, report screens under 300 ms, under 10 queries per API call.

**Queries**

- `Model::preventLazyLoading()` in development to catch N+1 queries
- Eager load only needed columns; never `SELECT *`
- `whereBetween` on dates, never `whereDate()` (it skips the index)
- Cursor pagination for long lists; `chunkById()` in jobs

**Pre-aggregation**

- Reports, dashboards and the nightly summary read only `daily_summaries` and `item_daily_sales`
- A queued job upserts summaries after each sync; a nightly job recalculates yesterday from raw bills

**Sync**

- Batches of 50; idempotent upsert on `(tenant_id, client_uuid)`
- Delta pulls with `since`; gzip on JSON responses

**Caching (Redis, keys prefixed per cafe)**

- Entitlements 5 min, menu 1 hr, settings 1 hr, today's summary 1 min; cleared on change

**Queues (Horizon)**

- Priority order: `sync`, `whatsapp`, `ai`, `reports`
- WhatsApp, PDFs, AI calls, summaries, loyalty and alerts never run inside a request

**Server**

- Rate limit per cafe (`throttle:120,1`), looser for sync
- Octane, OPcache, `config:cache`, `route:cache` in production
- Separate database server past roughly 300 cafes; read replica for reports later

**Monitoring**

- Telescope or Debugbar in development; MySQL slow query log (over 200 ms) and Sentry in production

## Build order

Build the money path first: offline billing, then the admin that runs subscriptions, then the WhatsApp features that sell Pro.

1. Field check: talk to 10 small cafes without a POS before writing code
2. Laravel foundation: multi-tenant schema, indexes, auth, entitlement service
3. Flutter POS: menu, billing, KOT, Bluetooth printing, offline SQLite and sync
4. Menu scan: ML Kit OCR and parser, Gemini fallback, review screen
5. Day close, expenses, cash book, daily summaries
6. Super-admin panel: cafes, plans, feature grid, overrides, add-ons, change log
7. Subscriptions: trial, UPI AutoPay, plan changes
8. WhatsApp features: nightly profit summary, theft alerts, monthly tabs
9. Pilot with 10–20 cafes; fix what breaks
10. Version 2: owner and CA web panels, GST summary, CA export, voice billing

## Risks and open questions

The biggest risk is a crowded market where free basic billing already exists; the product wins only if profit and leakage features prove their value in rupees.

**Risks**

- Competition: Petpooja, SlickPOS (free tier), Zoho POS (free for small cafes), DineOpen
- Support load: cafes need help at dinner rush; one billing bug can lose a customer for good
- Sales effort: small cafes are won by visits, not ads
- Offline sync errors that duplicate or lose bills
- OCR misreads that put wrong prices on the menu
- Zomato and Swiggy integration access is hard for a new company; not planned for Version 1

**Open questions**

- [ ] Which pricing converts best: ₹299/month or ₹2,999/year, and 14 or 30-day trial?
- [ ] Which WhatsApp Business API provider, and what does each message cost?
- [ ] Which free AI model gives the best menu-scan accuracy on 20 test photos?
- [ ] Which printers to certify for Version 1?
- [ ] Product name and brand
