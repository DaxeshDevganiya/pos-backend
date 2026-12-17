# Cafe POS — Functional spec, workflows and logs (v1)

## 0. Logging rules

Every action writes one row to `activity_logs` (new table, add to schema):

| Column | Note |
|---|---|
| tenant_id, outlet_id | Scope |
| actor_type, actor_id | user / device / admin / system |
| event | `module.action`, e.g. `bill.cancelled` |
| entity, entity_id | What changed |
| data | JSON: before/after or key values |
| device_id, ip, app_version | Source |
| created_at | Server time; `occurred_at` = device time for offline actions |

Index: `(tenant_id, created_at)`, `(tenant_id, event, created_at)`, `(tenant_id, actor_id, created_at)`.

Specialised logs (already in schema) are written in addition: `bill_events` (bill audit), `sync_logs`, `feature_change_logs`, `whatsapp_messages`, `alerts`, `stock_movements`, `customer_ledger`.

Never log: OTP codes, PINs, tokens, full card or bank numbers.

---

## 1. Onboarding and login

**Sign up**
1. Enter phone → OTP sent (5/min limit).
2. Verify OTP → new tenant created on Free plan.
3. Enter cafe name, city, GST (optional) → default outlet `A1` created.
4. Add menu (scan, manual or skip).
5. Add staff (name, role, 4-digit PIN).
6. Device registered → token issued.

**Daily login**: open app → pick staff → PIN → billing. 5 wrong PINs → 5-min lock.

| Event | Data |
|---|---|
| `auth.otp_sent` | phone (masked) |
| `auth.otp_verified` / `auth.otp_failed` | attempts |
| `tenant.created` | name, city, plan |
| `outlet.created` | code |
| `device.registered` / `device.revoked` | model, app_version |
| `staff.created` / `staff.updated` / `staff.deactivated` | name, role |
| `staff.pin_changed` | by whom |
| `auth.pin_login` / `auth.pin_failed` / `auth.pin_locked` | staff_id |
| `auth.logout` | staff_id |

---

## 2. Plans, trial, subscription

1. New cafe → Free plan.
2. Tap a locked feature or Plans → Start trial → UPI AutoPay mandate set → 30-day Pro trial.
3. Day 20: call reminder (support task). Day 25: WhatsApp with trial results in ₹.
4. Day 31: AutoPay charge → Active. Fail → retry 3 times over 3 days → `past_due` (paid features still on, 7-day grace) → `expired` (paid features lock, billing never locks).
5. Upgrade / downgrade / yearly switch any time; downgrade applies at period end.

| Event | Data |
|---|---|
| `plan.trial_started` | plan, ends_at |
| `plan.autopay_mandate_created` / `_revoked` | gateway id |
| `plan.payment_succeeded` / `plan.payment_failed` | amount, reason |
| `plan.activated` / `plan.past_due` / `plan.expired` / `plan.cancelled` | plan |
| `plan.changed` | from, to, cycle |
| `feature.locked_tapped` | feature key (conversion tracking) |

---

## 3. Feature flags (super admin)

1. Toggle feature per plan, set limits.
2. Kill switch disables a feature for all.
3. Per-cafe override or paid add-on (price, expiry, reason).
4. Bulk grandfathering when moving a feature to a paid plan.
5. Any change clears entitlement cache.

| Event | Data |
|---|---|
| `flag.plan_feature_changed` | plan, feature, before, after |
| `flag.kill_switch` | feature, on/off |
| `flag.override_set` / `_removed` | tenant, feature, reason, expiry |
| `flag.addon_added` / `_cancelled` | tenant, feature, price |
| `flag.grandfathered` | feature, tenant count |
| `feature.limit_reached` | tenant, feature, limit |

---

## 4. Menu

**Manual**: add/edit category, item (name, price, tax, veg, short code), variants, add-on groups, combos. Toggle available/out of stock.

**Menu scan**
1. Take 1–5 photos.
2. On-device OCR → parser → confidence score.
3. ≥ 70% → review. < 70% → Gemini fallback (queued) → review.
4. Review: low-confidence rows highlighted; edit, untick, add price.
5. Save → items created in one transaction.

| Event | Data |
|---|---|
| `menu.category_created/updated/deleted` | name |
| `menu.item_created/updated/deleted` | name, price before/after |
| `menu.price_changed` | item, old, new (alert if > 20%) |
| `menu.item_availability` | item, on/off |
| `menu.scan_started` | images |
| `menu.scan_ocr_done` | confidence, items found |
| `menu.scan_ai_fallback` | reason |
| `menu.scan_confirmed` / `menu.scan_failed` | items created / error |

---

## 5. Billing

**Order**
1. Pick type: dine-in (table), takeaway, parcel, QR order.
2. Tap items; items with sizes/add-ons open a sheet.
3. Edit qty, add notes, attach customer, apply discount (reason required above 10%).
4. KOT → kitchen printer (only new lines since last KOT).
5. Hold (table stays busy) or Pay.

**Payment**
1. Mode: cash (change shown), UPI (dynamic QR, amount filled), split, tab (Pro, tab customer only).
2. Complete → bill saved locally first → print → optional WhatsApp bill.
3. Bill number `{device}-{yyMMdd}-{seq}`.

**After payment** (never edit a bill in place):
- Reprint → logged.
- Cancel / refund → reason required → owner alert.
- Change payment mode → event + alert.

| Event | Data |
|---|---|
| `order.started` | type, table |
| `order.item_added` / `_removed` | item, qty (removal after KOT → bill_event `item_removed`) |
| `order.discount_applied` | %, amount, reason |
| `order.customer_attached` | customer_id |
| `order.held` / `order.resumed` | table, total |
| `kot.printed` | kot_no, lines |
| `bill.completed` | bill_no, total, modes, items count |
| `bill.printed` / `bill.reprinted` | count |
| `bill.whatsapp_sent` | phone (masked) |
| `bill.cancelled` / `bill.refunded` | reason, amount |
| `bill.payment_changed` | from, to |
| `bill.price_overridden` | item, list price, charged |

`bill_events` rows are written for cancel, delete-after-print, discount, price override, reprint, refund, payment change.

---

## 6. Offline and sync

1. Every write goes to SQLite + outbox.
2. Online → push batches of 50 → server upserts on `client_uuid` → app marks synced.
3. Pull deltas (menu, settings, customers, entitlements) with `since`.
4. Failures retried with backoff; after 24 h unsynced → owner warning.

| Event | Data |
|---|---|
| `sync.push` / `sync.pull` (sync_logs) | counts, duration, errors |
| `sync.conflict` | entity, resolution |
| `sync.stale_warning` | pending count, oldest |
| `device.offline` / `device.online` | duration offline |

---

## 7. Tables

Grid shows free / busy (amount). Tap free → new dine-in order. Tap busy → resume. Move or merge tables.

| Event | Data |
|---|---|
| `table.created/updated` | label |
| `table.moved` / `table.merged` | from, to |

---

## 8. Customers, tabs, loyalty (Pro for tabs and loyalty)

**Tab**: mark customer as tab → bills added via Tab mode → balance and ledger update → 1st of month: statement PDF + UPI link on WhatsApp → payment recorded (cash/UPI) or auto-matched.

**Loyalty**: rule (e.g. 5th visit free, points per ₹, win-back after N days). Earn on bill, redeem at checkout.

| Event | Data |
|---|---|
| `customer.created/updated` | name, phone (masked) |
| `tab.enabled` / `tab.limit_set` | limit |
| `tab.charged` | bill_no, amount |
| `tab.payment_recorded` | amount, mode |
| `tab.statement_sent` | period, closing |
| `tab.limit_exceeded` | balance, limit |
| `loyalty.earned` / `loyalty.redeemed` | points, rule |
| `loyalty.offer_sent` | rule, count |

---

## 9. Expenses

1. Add by amount + category, by voice ("2000 milk"), or bill photo (OCR/AI).
2. Confirm category, mode (cash/UPI/credit), note → save.
3. Credit expenses create supplier dues.
4. Edit/delete allowed same day; after day close → owner only.

| Event | Data |
|---|---|
| `expense.created` | amount, category, mode, source |
| `expense.updated` / `expense.deleted` | before/after |
| `expense.voice_parsed` / `expense.photo_parsed` | parsed values, confidence |

---

## 10. Suppliers and dues (Pro)

Add supplier → add supplier bill (photo optional, due date) → reminders 2 days before due → record payment (partial allowed).

| Event | Data |
|---|---|
| `supplier.created/updated` | name |
| `supplier_bill.created` | amount, due |
| `supplier.payment_recorded` | amount, mode |
| `supplier.due_reminder` | bill, days left |

---

## 11. Stock (Pro)

1. Set ingredients and recipes (qty per item/variant).
2. Each bill → stock deducted (queued).
3. Purchase, wastage, manual count adjustments.
4. Below reorder level → alert → reorder message drafted to supplier.

| Event | Data |
|---|---|
| `stock.recipe_set` | item, ingredients |
| `stock.deducted` (stock_movements) | bill, qty |
| `stock.purchased` / `stock.wasted` / `stock.adjusted` | qty, reason |
| `stock.low` | ingredient, qty, level |
| `stock.reorder_sent` | supplier, items |

---

## 12. Day close

1. Opening cash (carried from yesterday's counted cash).
2. App shows expected = opening + cash sales − cash expenses.
3. Staff counts and enters cash → difference shown.
4. Close → summary to owner. Short > ₹100 (configurable) → alert.
5. Reopen: owner only, logged.

| Event | Data |
|---|---|
| `day.opened` | opening cash |
| `day.closed` | expected, counted, diff, by whom |
| `day.reopened` | by whom, reason |

---

## 13. Reports and nightly summary

Reports read summary tables only: sales, net, profit, bills, avg bill, cancellations, payment split, hourly sales, top items, staff-wise, expenses by category, monthly P&L, GST summary (Business).

Nightly 11 pm WhatsApp: sales, expenses, profit, UPI/cash, best seller, busiest hour, alert count.

| Event | Data |
|---|---|
| `report.viewed` | report, range |
| `report.exported` | format |
| `summary.nightly_sent` | date, profit |

---

## 14. Alerts (Pro)

Rules (thresholds per tenant): deleted after print, cancellations > N/day, discount > X% or ₹, price override, cash short, payment mode changed, low stock, supplier due, tab overdue, unsynced > 24 h.

Flow: event → rule check (queue) → alert row → WhatsApp to owner (critical: instantly; warning: in nightly summary) → owner marks checked.

| Event | Data |
|---|---|
| `alert.raised` | type, severity, staff, ref |
| `alert.sent` | channel |
| `alert.acknowledged` | by whom |
| `alert.rule_changed` | type, before, after |

---

## 15. Settings

GST on/off and rates, printer pair/test, bill header/footer, language, round-off, staff permissions, alert thresholds, nightly summary time, invite CA.

| Event | Data |
|---|---|
| `settings.updated` | key, before, after |
| `printer.paired` / `printer.failed` | model, error |

---

## 16. CA access and exports (Business)

Owner invites CA by phone → CA logs in on web (read-only) → views GST summary, P&L, expenses → requests export (Excel/Tally/CSV, queued) → download.

| Event | Data |
|---|---|
| `ca.invited` / `ca.removed` | phone (masked) |
| `ca.login` | — |
| `ca.export_requested` / `ca.export_ready` | period, format |

---

## 17. Super admin

Search cafe → view plan, usage, devices, sync health → set override/add-on → extend trial → suspend/reactivate → impersonate (read-only, time-limited).

| Event | Data |
|---|---|
| `admin.login` | admin_id |
| `admin.tenant_viewed` | tenant |
| `admin.trial_extended` | days |
| `admin.tenant_suspended` / `_reactivated` | reason |
| `admin.impersonation_started` / `_ended` | tenant, duration |

---

## 18. Notifications

All WhatsApp/SMS/push go through queues and `whatsapp_messages` (status: queued → sent → delivered → read / failed, retried 3×).

Templates: bill, nightly summary, alert, tab statement, loyalty offer, supplier reorder, trial reminder, payment failed.

---

## 19. Scheduled jobs

| Time | Job | Log |
|---|---|---|
| Every 5 min | Retry failed WhatsApp | `job.whatsapp_retry` |
| Every 15 min | Evaluate unsynced devices | `job.sync_check` |
| 11 pm (tenant tz) | Nightly summary | `summary.nightly_sent` |
| 2 am | Recalculate yesterday's summaries | `job.recalc_summaries` |
| 3 am | Delete menu photos > 30 days | `job.photo_cleanup` |
| 1st, 9 am | Tab statements | `tab.statement_sent` |
| Daily 10 am | Trial reminders, expiring overrides, supplier dues | `job.reminders` |

Every job logs start, end, count, failures.

---

## 20. Log retention

| Log | Keep |
|---|---|
| activity_logs | 12 months, then archive |
| bill_events, customer_ledger, stock_movements | Forever (financial audit) |
| sync_logs | 90 days |
| whatsapp_messages | 12 months |
| feature_change_logs, admin events | Forever |
