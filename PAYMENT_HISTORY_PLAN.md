# Payment Transactions page: analysis and plan

Based on the code and a read-only check of the local database on 26 Dec 2026. Live figures may differ.

## 1. What exists today

| Page | URL | Does | Missing |
|---|---|---|---|
| Ledger | `/admin/ledger` | One list of money in and out | No pagination, search, method/source/staff filter, export or links to the booking |
| Payment Account detail | `/admin/payment-accounts/{id}` | One account's history | Tour/stay and vendor rows only |
| Payment & Cash Flow | `/admin/payment-analytics` | Totals and charts | Not a transaction list; tour/stay payments only |

There is no page built only for searching payment history.

## 2. Where money is recorded

| Source | Table | Rows | Date | Method | Account | Who | Delete |
|---|---|---|---|---|---|---|---|
| Tour/Stay | `booking_payments` | 277 | `payment_date` | `payment_method` | own column | `received_by` | soft, but one path force-deletes |
| Cab | `cab_booking_payments` | 66 | `payment_date` | `payment_method` | own column | `received_by` | permanent |
| Boat | `boat_booking_payments` | 146 | only `created_at` | JSON `payment_details.payment_mode` (empty on 91) | only on `boat_bookings` | only `boat_bookings.created_by` | soft |
| Vendor (out) | `vendor_payments` | 0 | `payment_date` | `payment_method` | own column | `recorded_by` | permanent |
| Lead (old) | `lead_payments` | 2 | text column | `payment_mode` | none | `added_by` | soft |
| Manual expenses (out) | `expenses` | 0 | `expense_date` | none | none | `created_by` | - |
| Refunds (out) | columns on the three booking tables | - | `cancelled_at` | none | none | none | - |

Stored totals match the payment rows: no tour/stay or cab booking has a `paid` figure that differs from the sum of its payments.

## 3. Problems found (they affect what the page can show)

1. **Account balances are incomplete.** `PaymentAccount::updateBalance()` adds only tour/stay payments. Cab payments (about ₹2.73 lakh into accounts) and boat payments are not counted. A vendor payment is deducted when saved, then overwritten by the next tour payment.
2. **Ledger misdates boat payments.** It uses the booking's creation date. 33 of 146 payments were entered on a different day.
3. **Ledger drops boat payments when filtering by account**, although every boat booking has an account.
4. **Ledger skips boat payments of deleted bookings** (7 rows) but keeps cab ones (2 rows), so the two are inconsistent.
5. **Staff can likely open the Ledger by URL.** The menu hides it, but the controller accepts `payment-view`, which the Staff role has. Not tested with a Staff login.
6. **Deleted payments are not always recoverable.** `BookingController::deletePayment` uses `forceDelete`; cab and vendor payments have no soft delete.
7. **Possible duplicates:** 3 groups with the same booking, amount and date. They may be genuine; review them.
8. **Refunds have no payment record.** One cancelled-booking total shows ₹4,000 refunded against ₹3,000 paid across 5 bookings; worth checking.
9. **All 7 accounts are typed `upi`**, so filtering by account type would be meaningless until corrected.

## 4. The new page

- **Menu:** Finance / Reports → **Payment Transactions**
- **URL:** `GET /admin/payment-transactions`
- **Scope of version 1:** read-only. Adding, editing and deleting stay on the booking screens.

### Layout

```
Payment Transactions                                   [Export Excel] [CSV] [PDF]
[Today] [Yesterday] [7 days] [This month] [Last month] [This FY] [Custom]
[Search...........] [Direction] [Source] [Method] [Account] [More filters]  [Apply] [Reset]
( chips of active filters  x )
[Received ₹ | n]  [Paid out ₹ | n]  [Net ₹]  [Cash ₹]  [Unassigned ₹ | n]
[By method] [By account]                                   (collapsible)
Date | Txn ID | Source | Booking | Customer/Vendor | Method | Account | Ref | By | Amount
...
Showing 1-25 of 489        Per page [25]        « 1 2 3 ... 20 »
```

### Filters (all in the query string, so a view can be bookmarked and shared)

| Param | Control | Values |
|---|---|---|
| `preset` | buttons | today, yesterday, 7d, month (default), last_month, fy (1 Apr-31 Mar), all, custom |
| `from`, `to` | date | `to` must not be before `from` |
| `q` | text | customer name, phone, booking number, reference/UTR, notes, `TR-12` style ID |
| `direction` | select | all, in, out |
| `source[]` | multi-select | tour, cab, boat, vendor |
| `method[]` | multi-select | cash, upi, bank_transfer, card, cheque, online, other, unknown |
| `account_id[]` | multi-select | accounts, including inactive, plus "Unassigned" |
| `received_by` | select | staff list |
| `cash_receiver` | text | who physically took the cash |
| `min`, `max` | number | amount range |
| `booking_status` | select | confirmed, in progress, completed, cancelled |
| `has_reference` | select | any, with, missing |
| `record` | select | active (default), deleted, all (needs `payment-delete`) |
| `sort`, `dir` | column headers | date (default desc), amount, customer |
| `per_page` | select | 25 (default), 50, 100, 200 |

Validate every parameter in a Form Request. Allow only whitelisted sort columns.

### Columns and row actions

- Txn ID is prefixed by source: `TR-`, `CB-`, `BT-`, `VN-`.
- Amount is green for in, red for out.
- Row click opens a side panel: all fields, notes, entry time, booking total/paid/pending, other payments on that booking, and the edit history from the activity log where it exists.
- Actions: view booking, copy reference.
- Badges: "Booking cancelled", "Booking deleted", "Deleted", "No account", "Possible duplicate".
- On small screens show date, customer, amount and method; the rest goes in the side panel.
- Empty state says which filters are active and offers Reset.

## 5. Data layer

Use one `UNION ALL` query and filter, sort, total and paginate it in the database. The Ledger loads every row into PHP, which will not scale.

Each branch returns the same columns:

```
source, source_id, direction, paid_on, paid_time, amount, method,
account_id, reference_no, booking_type, booking_id, booking_no,
party_name, party_phone, booking_status, received_by, cash_receiver,
notes, created_at, deleted_at, booking_deleted_at
```

| Source | Mapping notes |
|---|---|
| Tour | join `bookings` → `leads` for name and phone; reference = `reference_number` |
| Cab | join `cab_bookings`; no time or reference; `deleted_at` is NULL until Phase 0 |
| Boat | `paid_on` = `DATE(p.created_at)`; method = JSON `payment_mode`, else `boat_bookings.payment_method`; account = `boat_bookings.payment_account_id`; reference = JSON `transaction_id`. Guard with `JSON_VALID` |
| Vendor | `direction='out'`; party = `service_providers.name` |

Staff names: check which user table each `received_by` / `recorded_by` points to before joining. The models disagree (`User` for tour and vendor, `Admin` for cab) while the controllers all save the admin ID.

Sorting is always `paid_on`, then `source`, then `source_id`, so rows never repeat or vanish between pages. Summary cards use the same filtered query without the limit. Use `->paginate($perPage)->withQueryString()`; Bootstrap pagination is already enabled.

Lead payments are excluded by default: both rows belong to leads that have a booking, so they could be counted twice. Refunds and expenses are not payment rows and stay out of version 1.

At about 500 rows speed is not a concern. Add an index on `cab_booking_payments.payment_date`, and `payment_date` for boat once it exists.

## 6. Code structure

```
routes/web.php                                     index, show (panel), export
app/Http/Controllers/Admin/PaymentTransactionController.php
app/Http/Requests/PaymentTransactionFilterRequest.php
app/Services/PaymentTransactionQuery.php           union + filters + totals
app/Exports/PaymentTransactionsExport.php          FromQuery, same filters
resources/views/admin/payment-transactions/
    index.blade.php
    _filters.blade.php  _summary.blade.php  _table.blade.php  _detail.blade.php
    pdf.blade.php
resources/views/admin/layouts/sidebar.blade.php    menu item
tests/Feature/PaymentTransactionTest.php
```

## 7. Permissions

| Action | Rule |
|---|---|
| View page | `payment-view` |
| Admin, Manager, Super Admin | see everything |
| Staff | **decision needed**, see section 9 |
| Export | `analytics-export` |
| See deleted rows | `payment-delete` and not Staff |

Apply the Staff restriction inside the query service, so the list, totals, panel and export all follow it. Mask account numbers.

## 8. Phases

| Phase | Work | Done when |
|---|---|---|
| 0. Data fixes (optional but recommended) | Add `payment_date`, `payment_account_id`, `received_by` to boat payments and backfill from `created_at` and the parent booking; soft delete on cab and vendor payments; replace `forceDelete`; make `updateBalance()` count all sources | Balances equal the sum of the page's rows per account |
| 1. List | Query service, filters, pagination, table, menu, permissions | Totals match direct SQL for each source |
| 2. Detail | Summary breakdowns, side panel, badges | Every row opens its booking |
| 3. Export | Excel, CSV, PDF (cap PDF at about 1,000 rows) | Export row count equals on-screen total |
| 4. Later | Refund records, expenses, running balance per account, daily cash closing, UTR reconciliation | Separate plan |

Phase 0 changes stored balances and the live database: take a backup and compare balances before and after.

**Tests:** each filter alone and combined; page 2 has no overlap with page 1; totals unaffected by page; Staff cannot see others' rows by URL or export; boat rows with empty or malformed JSON; deleted booking; export matches filters.

## 9. Decisions for you

1. **What may Staff see?** Recommended: only payments on bookings they created.
2. **Do Phase 0 first?** Recommended: yes, otherwise the account figures will not agree with the page.
3. **What happens to the Ledger?** Recommended: keep it until the new page is checked, then redirect it.
4. **Include vendor payments?** Recommended: yes, with `direction` defaulting to all.
