# Admin Panel Audit — visitkashi.in

**Date:** 2026-12-11 · **Data:** live database imported locally · **Scope:** `/admin/*` (308 routes, 51 admin controllers)

## How this was tested

- Every admin `GET` route (168) was requested in-process as the Super Admin, with status, exception and timing recorded. Mail, notifications and outgoing HTTP were faked so nothing reached customers.
- 16 routes that change data or send mail over `GET` were **skipped** on purpose (see S1).
- Detail pages were re-tested with real IDs and booking codes from the live data.
- Static checks: `route('…')` names with no matching route, controller methods missing for registered routes, logging calls, scheduler, exception handler, query counts per page.
- Public site: probed with bot-style URLs (`/wp-login.php`, `/.env`, random slugs). All returned clean 404s and **nothing was logged**, so the public site is not the log source.

Result: **105 pages OK**. **10 real errors (500s)**, 2 of them on pages linked from the UI. The other 404s were slug-based routes probed with numeric IDs and are not bugs.

---

## 1. Why the server log is so large

**Root cause:** every uncaught exception is written with its full stack trace plus Blade view context. Measured locally, **each error entry averages about 160 lines** (some over 10 KB). One broken page clicked 50 times a day is about 8,000 log lines a day. With `LOG_CHANNEL=daily` and 14 days of retention, that is about 110k lines on disk.

Where those entries come from, most likely first:

| # | Source | Why it repeats | Fix |
|---|--------|----------------|-----|
| L1 | **Lead invoice 500** (`/admin/lead-invoice/{id}`) | Linked from every lead details page. Fails for **all 189 leads** (see E1). | Fix E1 |
| L2 | **Boat booking edit/update with a missing booking** | `->first()` instead of `->firstOrFail()`. A stale link, double submit or deleted booking gives a 500 plus a full trace instead of a quiet 404. | Use `firstOrFail()` (E2) |
| L3 | `Log::error('Direct booking validation failed', ['input' => $request->except('_token')])` (`DirectBookingController.php:186`) | Logs at **error** level on every form validation mistake, with the **whole form input** (customer name, phone, email = PII) | Remove it. Validation failures are not errors, and Laravel already shows them to the user |
| L4 | `Log::error(... 'trace' => $e->getTraceAsString())` in `BoatBookingController.php:549`, `DirectBookingController.php:339`, `LeadController.php:511-512` | Manually logs a second full trace (Leads Calendar logs **two** entries per failure) | Use `report($e)` once. Leave out `getTraceAsString()` |
| L5 | `Log::info('Direct booking created')` (`DirectBookingController.php:325`) | Logged on every booking **if the server's `LOG_LEVEL` is `debug`/`info`** | Remove. `activity_log` already records this |
| L6 | Enquiry polling: every open admin tab calls `/admin/enquiries/latest-check` **every 25 s** (`navbar.blade.php:129`) | Not a Laravel log problem (the endpoint is clean), but 1 tab = **3,456 requests/day** in the **Apache/LiteSpeed access log**, plus a session file write each time. 6 admins × 2 tabs ≈ 40k lines/day. | Raise to 60–120 s, pause when the tab is hidden (`document.visibilityState`), skip session writes |

> ⚠️ **Check the server `.env`.** The local `.env` had an empty `APP_KEY`, so it is **not** the live server's file. Make sure production has `APP_DEBUG=false`, `LOG_LEVEL=error`, `LOG_CHANNEL=daily`, `LOG_DEPRECATIONS_CHANNEL=null`. If `LOG_LEVEL=debug` on the server, L5 and every deprecation notice get logged too, and with PHP 8.4 Laravel 8 produces a lot of those.

**To confirm against the real server**, run this on the server and share the output:

```bash
cd ~/path/to/visitkashi && grep -hE '^\[' storage/logs/laravel-*.log | sed -E 's/^\[[^]]+\] //' | cut -c1-150 | sort | uniq -c | sort -rn | head -30
```

---

## 2. What's wrong (bugs)

### 🔴 High — linked from the UI, users hit them

**E1. Lead invoice crashes for every lead.**
`resources/views/admin/lead/invoice.blade.php:176`
```php
Category::whereIn('id', $lead_data->tm_category_ids)
```
`tm_category_ids` is `NULL` for **189 / 189** leads in live data. → `TypeError: cleanBindings(): Argument #1 must be of type array, null given`. The "Invoice" button on `lead/details.blade.php:333` always gives a 500.
*Fix:* `whereIn('id', (array) ($lead_data->tm_category_ids ?? []))`, or hide the block when empty. It is also a query inside a Blade view; move it to the controller.

**E2. Boat booking edit/update crash when the booking isn't found.**
`BoatBookingController.php:283` (`edit`) and `:293` (`update`) use `->first()`, then the view reads `$booking->final_amount` → `Attempt to read property "final_amount" on null`.
*Fix:* `->firstOrFail()` (as `show()` already does at line 270).

**E3. Lead Source edit page crashes.**
`resources/views/admin/lead_source/index.blade.php:97` → `route('vendor.index')`, a route that is **commented out** (`routes/web.php:117`). Any click on "Edit" for a lead source gives a 500.
*Fix:* point Cancel to `route('lead-source.index')`.

### 🟠 Medium — not linked today but reachable, or latent

| # | Problem | Where |
|---|---------|-------|
| E4 | Routes registered but controller method missing → 500: `reports/revenue`, `reports/bookings`, `reports/export` | `routes/web.php:172-174`, `ReportsController` only has `index()` |
| E5 | `Route::resource()` exposes `show`/`create`, which don't exist → 500: `service-templates/{id}`, `service-providers/{id}`, `service-items/{id}`, `lead-source/create` | `routes/web.php:121, 266, 298, 303`. Add `->except([...])` |
| E6 | Boat booking requests list links to undefined `boat-booking-request.destroy`. It will 500 **as soon as there is one request row** (table currently empty) | `admin/boat_booking/booking_request.blade.php` |
| E7 | Quick Quotation redirects to `quotations.show` **after `DB::commit()`**, but the quotations module is disabled (redirect stub at `web.php:124`). Data is saved, then the user sees a 500. Not linked from the UI right now. | `QuickBookingController.php:150`, `:213` |
| E8 | Leftover views referencing removed routes: whole `admin/quotations/*`, `admin/crm/vendor/*`, `auth/*`, `layouts/app.blade.php` (`login`, `register`, `password.*`, `verification.resend`) | 27 undefined route names in total. Delete the dead views or restore the routes |
| E9 | Duplicate route definition `boat-booking-requests` | `routes/web.php:286-287` |
| E10 | Admin password reset uses `$request->route('token')` but no route is named `token`. Verify the reset email link works end-to-end | `Admin/Auth/ResetPasswordController.php:26` |
| E11 | Global PHP functions declared inside Blade views with no `function_exists()` guard (`numberToWordsIndian`, `…Tour`, `…Gst`). A fatal "Cannot redeclare" error the moment an invoice is rendered twice in one request (bulk PDF, email + view, queue worker) | `admin/bookings/invoice-hotel.blade.php:183`, `tour-voucher.blade.php:187`, `gst-invoice.blade.php:183`. Move to `app/helpers.php` |

### 🟠 Access control and security

| # | Problem | Impact |
|---|---------|--------|
| S1 | **Mail sent over GET:** `GET admin/send-booking-mail/{booking_id}` | Any link preview, prefetch, browser history reopen or crawler re-sends the customer email. Should be `POST` + CSRF |
| S2 | **State changes over GET:** `package-status-update/{id}`, `product-status-update/{id}`, `product-on-home-status-update/{id}`, `update-on-home-status/{categoryId}`, `update-show-price-status/{categoryId}` | No CSRF protection. A link opened by a logged-in admin flips the status. Use `POST`/`PATCH` |
| S3 | **Super Admin detected by hard-coded `id == 1`** in 8 files (e.g. `Lead.php:121`, `LeadController.php:61, 438`, `CustomerAnalyticsController.php:60…`) | Live admin **#6 has the "Admin" role ("full access") but only sees their own leads/analytics**, while other modules (`BoatBookingController`) use role checks. Inconsistent. Replace with `hasRole(['Super Admin','Admin'])` or a permission |
| S4 | `barryvdh/laravel-debugbar` and `facade/ignition` are in `require`, not `require-dev` | Shipped to production. Safe only while `APP_DEBUG=false`. Move to `require-dev` |
| S5 | `TrustProxies::$proxies` is empty, while the app forces HTTPS in `HttpsProtocolMiddleware` | Behind Cloudflare or the hosting proxy, `$request->secure()` can be false → redirect loops or wrong `http://` URLs. Set the proxies if a CDN is in front |

---

## 3. Performance

Fine at current data size (all pages < 200 ms), but query counts grow with data:

| Page | Queries | Issue |
|------|---------|-------|
| `admin/dashboard` | **242** | Same `sum(amount) … date(payment_date) = ?` run **30×** (one per day in a loop). Use one `GROUP BY DATE(payment_date)` query |
| `admin/profit-analytics` | **160** | `select * from admins where id = ?` run **65×**: N+1, add `->with('createdBy')` (or similar) |
| `admin/bookings` | 62 | `quotation_items` loaded per row: eager load |
| `admin/lead` | 43 | `bookings` per lead (25×): eager load / `withCount` |

Also: `whereDate()` / `DATE(col)` / `MONTH(col)` in WHERE clauses can't use indexes. Use range conditions (`>= start AND < end`).

---

## 4. Pending / unfinished work

- **Quotations module:** disabled with a catch-all redirect, but its controller, views and the QuickBooking quotation path still exist. Decide: remove or finish.
- **Vendor module (`admin/crm/vendor/*`):** route commented out, views still present and still referenced from Lead Source.
- **Reports:** `revenue`, `bookings`, `export` declared but never built.
- **Service templates / providers / items:** no detail (`show`) pages. The live tables `service_providers`, `service_items`, `agents`, `vendor_services`, `booking_services`, `vendor_payments` are **empty**, so this module isn't in use yet.
- **Agents / Agent services:** pages exist, zero data.
- **Boat booking requests:** zero data, and the page has a broken delete link (E6).
- **Laravel 8 is end-of-life** (security fixes ended Jan 2023). The server likely runs PHP 8.2+, which triggers deprecation notices. Plan an upgrade to Laravel 10/11.

---

## 5. Recommended order of work

1. **Stop the log flood (≈1 hour):** E1, E2, E3, L3, L4, L5, check server `.env` log settings.
2. **Security (≈half a day):** S1, S2 to POST, S3 role checks.
3. **Cleanup:** E4–E11 (`->except()` on resources, delete dead views and routes).
4. **Polling:** L6 (60–120 s plus pause on hidden tab).
5. **Performance:** dashboard and profit analytics queries.
6. **Plan:** Laravel upgrade.
