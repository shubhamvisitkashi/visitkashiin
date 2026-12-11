# Admin Panel — Form Validation, Alerts & Confirmations Audit

Date: 11 Dec 2026 · Scope: `/admin` panel (51 controllers, ~150 save/delete actions, 66 pages with forms)
Method: code scan of every controller action that writes to the database and every admin page with a form, a check of the imported live data, and browser tests on the local copy.

> **Update 11 Dec 2026:** all 9 items of section 7 are done on the local copy (see the two *Fix log* sections at the end).

---

## 1. Summary

| Area | Status | Main problem |
|---|---|---|
| Server-side validation | 🟡 Mostly present | About 140 of 150 save actions validate. A few important ones don't (lead payments, promo banner edit, Instagram thumbnail), and the rules are shallow: no phone format, no "end date after start date", no "payment ≤ total". |
| Showing validation errors | 🔴 Broken on 21 pages | The shared layout never shows validation errors. On 21 pages a rejected form just reloads, with no message and with the typed data lost. |
| Success / error messages | 🟡 Works, inconsistent | Global toast works, but 10 successful deletes show as a red error, `info` / `warning` messages are never shown, errors vanish after 3 seconds, and 35 pages show the same message twice. |
| Delete confirmations | 🟢 Present everywhere | Every delete asks first, but there are 4 different styles (browser `confirm()` on 38, styled pop-ups elsewhere) and odd wording. |
| Other irreversible actions | 🟡 Partial | Status toggles, password reset and balance reset happen with no confirmation, and toggles show "success" even when they fail. |
| Data already damaged | 🔴 Yes | 5 bookings paid more than their total (negative balance), 6 leads have an end date before the start date, 1 cab returns before pickup. |

---

## 2. Validation errors are not shown on 21 pages (highest impact)

**How it works today:** when Laravel rejects a form it sends the user back with `$errors`. The admin layout (`resources/views/admin/layouts/footer.blade.php`) only pops up `session('success')` and `session('error')`. It never reads `$errors`. So each page must print errors itself, and these don't:

| Module | Page(s) |
|---|---|
| Catalogue | `package/create`, `product/create`, `category/index`, `sub_category/index` |
| Website | `hero_slides/index`, `promo_banners/index`, `instagram-reels/index`, `youtube-videos/index` |
| Services | `service-types/index` |
| Boats | `boatmen/index`, `boat_booking/show`, `boat_booking/payment` |
| Bookings | `bookings/show` (payment / service modals), `cab-bookings/show`, `lead/view`, `lead/quick-booking` |
| Staff / admin | `staff/index`, `targets/index`, `roles/index` |
| Vendors | `vendor-settlements/index`, `vendor-settlements/show` |

**Tested:** on *Package Create* I bypassed the browser's "required" check and submitted. The server rejected it, the page reloaded blank, there was no message, and the typed title was gone. The user can't tell what went wrong.

Also:
- **Typed data is lost.** None of these pages use `old()`, so after any failure everything has to be retyped.
- **Modal forms close on reload.** Most of these pages are list pages with an add/edit modal, so the modal is closed when the page comes back and even a page-level error would be easy to miss.
- **Technical field names.** Where errors *are* shown, messages use the raw field name, e.g. *"The service type ids field is required."* (Service Providers). `resources/lang/en/validation.php` has no `attributes` names set.

**Fix (one change covers all 21):**
1. In the shared layout, when `$errors->any()`, show an error toast or alert listing the messages ("Please fix: Title is required, Image must be a JPG/PNG…").
2. Re-open the modal that was submitted, by sending its id back with the errors.
3. Add readable names in `validation.php → attributes` (e.g. `service_type_ids` → "service types", `customer_phone` → "phone number").
4. Add `old()` to the inputs on the main create forms (Package, Product).

---

## 3. Server-side validation gaps

### 3a. Actions that save without validating
| Action | Risk |
|---|---|
| `LeadController@paymentStatus` | Saves booking status, payment status, total, expense and **adds/edits/deletes lead payments** with no checks. An empty payment list crashes the page (`foreach` on null). Payment rows missing from the request are **silently deleted**. Amounts can be blank or negative. |
| `PromoBannerController@update` | Image replacement has no file-type or size check (the *create* action does). Any file type can be uploaded into `public/`. **Security issue.** |
| `InstagramReelController@store / update` | Thumbnail is stored with no `image` / size rule. **Security issue** (same as above). |
| `PaymentAccountController@resetBalance` | Changes an account balance to 0 or the initial value, with no reason recorded, no confirmation, and any `reset_to` value accepted. |
| Status toggles (`Category`, `Product`, `Package`, `HeroSlide`, `PromoBanner`, `YoutubeVideo`, `InstagramReel`, `Boatman`, `PaymentAccount`, `ServiceType`) | Many change data through a **GET** link (`package-status-update/{id}` etc.), which has no CSRF protection, and record nothing. |

### 3b. Rules that exist but are too loose
| Rule | Where | Result |
|---|---|---|
| Phone = `string|max:20` | Cab, Boat, Tour, Direct booking, Boatman, Lead source | "abc" or "123" is accepted. Should be 10 digits (optional +91 / country code). |
| End date only `nullable|date` | `booking_end_date` (Booking, DirectBooking), `return_date` (Cab ×2) | End before start is accepted. **The live data has 6 leads and 1 cab like this** (e.g. lead 88: 15 Sep → 17 Jul). Should be `after_or_equal:<start>`. |
| Advance / paid not capped at total | Cab, Direct, Boat, Quick booking | Payment greater than the total is accepted. **The live data has 5 bookings with a negative balance**: BK-20260701-0059 (−₹2,000), BK-20260709-0068 (−₹10,000), BK-20260729-0087 (−₹60), BK-20261028-0161 (−₹12,600), BK-20261122-0179 (−₹500). Only the tour booking payment screen blocks this today. |
| Pickup / travel date in the past | All booking forms | Accepted with no warning. A soft warning is better than a block, because back-dated entries are sometimes real. |
| Duplicate booking | All booking forms | The same phone + same date can be booked twice with no warning. |

### 3c. What is done well
- Most create/update actions use `$request->validate()` with sensible types (`numeric|min:0`, `exists:`, `in:`).
- The tour booking payment flow (add/edit/delete) validates, blocks overpayment, requires a reason for edits and logs every change. It's a good model for the other modules.
- Staff, profile and website-setup image uploads check `image|mimes|max`.
- Login, reset-password and change-password show errors and disable the button while submitting.

---

## 4. Success / error messages

| Issue | Detail | Fix |
|---|---|---|
| `info` / `warning` messages never appear | 3 actions use `->with('info', …)`, but the layout only reads `success` and `error`. | Add `info` and `warning` to the layout toast. |
| Errors disappear in 3 seconds | Error toasts use the same 3-second timer as success messages, so a long error can't be read. | Keep error toasts until the user closes them (or ~8 s). |
| Messages shown twice | 35 pages print their own `session('success')` alert **and** the layout shows a toast. | Remove the per-page alerts and keep the single global toast. |
| Message wording is inconsistent | "Updated.", "Expense recorded.", "Payment Status Updated Successfully!", "✅ Payment updated." | Use one style: *"<Thing> <action>."* e.g. "Promo banner updated." / "Payment of ₹5,000 recorded." |
| Successful deletes show a **red error** toast | 10 delete actions send their success text under the `error` key, so the user sees a red ❌ toast saying *"Category deleted successfully !!"*. Affected: Agent, Agent service, Boat type, Category, Lead source, Package, Product, Sub-category (*"delete successfully"*, a typo), Vendor, Vendor service. | Change to `->with('success', '<Thing> deleted.')`. |
| AJAX actions fail silently | 9 pages call the server with no error handling (`bookings/show`, `cab-bookings/show`, `boat_booking/show`, `service-types/index`, `agent` and `vendor` create/edit, `service-items/_form`). If the call fails, nothing tells the user. | Add an error handler that shows the error toast. |
| Toggles say "success" on failure | Status switches flip on screen before the server answers and never flip back on error (only Boats handles failure). | Revert the switch and show an error if the call fails. |

---

## 5. Confirmations before destructive actions

**Deletes:** every delete button asks for confirmation (checked 80+ delete / cancel / force-delete actions). But the confirmations are inconsistent:

| Style | Used on | Problem |
|---|---|---|
| Browser `confirm()` box | 38 places (enquiries, bulk delete, many modules) | Looks unprofessional, can't show the item's name nicely, and browsers let users mute it. |
| Global `.deleteBtn` pop-up (`<x-delete-btn>`) | Agent service, Lead source, Package, Vendor service | Wording: *"Are you sure to delete this data."* / *"All related data to this will be deleted."* / buttons *"Yes Delete"* / *"No Cancel"*. Pressing cancel shows a red ❌ "Cancelled – Data is safe" pop-up, which looks like an error. |
| Page-specific styled pop-ups | Leads, Staff, Service types, Payments, Quotations, Cab, Boat… | Good. Names the item, e.g. *"Delete Service Type? This affects all related providers & items!"* |
| Full modal with typed details | Booking trash → permanent delete | Good. Says "This action CANNOT be undone". |

**Actions with no confirmation that should have one:**
- **Staff password reset** (`change_password` page): one click overwrites the password.
- **Payment account balance reset**: changes money totals.
- **Status toggles** (publish/unpublish on the website, activate/deactivate): instant, and can take a package or banner off the live site.
- **Lead "payment status" save**: can silently delete payment rows (see 3a).

**Fix:** one shared helper, e.g. `confirmAction({title, text, confirmText, danger:true})`, built on SweetAlert, which is already loaded. Use it everywhere instead of `confirm()`, with the item's name in the text ("Delete enquiry from **Rahul Verma**? This cannot be undone."). Close silently on cancel.

---

## 6. Client-side (in-browser) checks

- **Basic browser checks only.** Most forms rely on the HTML `required` attribute alone. That catches empty fields but not wrong formats (phone, amount, date order).
- **jQuery Validate is barely used.** It is loaded globally but only applies to forms with `id="valid_form"`, which only 7 pages use.
- **Double-submit protection is patchy.** Only ~10 forms disable the button while saving. Booking create (stay, tour, cab, boat), payment and quotation-to-booking forms can be double-clicked into **duplicate bookings or payments**.
- **Outdated editor warning.** The CKEditor 4.20.2 build shows a red "version is not secure" banner on Package/Product create. Upgrade or switch editors.

---

## 7. Recommended order of work

| # | Task | Effort | Impact |
|---|---|---|---|
| 1 | Show `$errors` globally in the layout + readable field names | S | Fixes silent failures on 21 pages at once |
| 2 | Add image validation to Promo banner update and Instagram thumbnails | XS | Closes the file-upload security hole |
| 3 | Validate `LeadController@paymentStatus` (amounts, dates, require at least one row, confirm deletions) | S | Stops silent payment deletion and crashes |
| 4 | Block payment > total in Cab / Direct / Boat / Quick booking; end date ≥ start date; 10-digit phone rule | S | Stops the bad data found in the database |
| 5 | Disable submit buttons after the first click on all booking and payment forms | S | Prevents duplicate bookings and payments |
| 6 | One shared confirmation helper; replace 38 `confirm()` calls; add confirmations to password reset, balance reset and publish toggles | M | Consistent, professional confirmations |
| 7 | Fix 10 delete messages sent as red errors; error toasts stay visible; show `info` / `warning`; remove duplicate page alerts; consistent wording | S | Clear feedback everywhere |
| 8 | Move status toggles from GET to POST with CSRF and an error fallback | S | Security + honest feedback |
| 9 | Clean up existing bad data (5 negative balances, 6 + 1 reversed dates) | XS | Correct reports |

XS < 1 h · S ≈ half a day · M ≈ 1 day

---

## Fix log: items 1–5 (11 Dec 2026, local copy, not deployed)

| # | What changed | Files |
|---|---|---|
| 1 | The shared layout now shows validation errors on **every** admin page. A pop-up lists the problems and stays until closed, each field gets a red message, the pop-up form that was submitted reopens, and what the user typed is put back. Readable field names were added (e.g. *customer_phone* → "phone number"). Server error toasts now stay 8 s with a close button. | `layouts/footer.blade.php`, `lang/en/validation.php` |
| 2 | Promo banner update and Instagram reel thumbnails only accept JPG/PNG/WebP(/GIF) images up to 4 MB. A `.php` upload is rejected. | `PromoBannerController`, `InstagramReelController` |
| 3 | Lead *Payment Status* save is validated: statuses, amounts and dates are checked, blank rows are ignored, half-filled rows are rejected, payments can't exceed the total, an empty list no longer crashes, and everything saves in one transaction. The message says how many payments were saved or removed. | `LeadController@paymentStatus` |
| 4 | **Payments:** stay booking add/edit payment and cab add payment are capped at the balance due (minimum ₹1). Cab and direct-booking advance can't exceed the total, and a cab total can't be edited below what's already been paid. **Dates:** end date must be on or after the start date (stay, direct booking) and cab return on or after pickup. **Phones:** 10–13 digits with an optional + and spaces/dashes, on booking, tour, cab (incl. driver), boat, lead, lead source and boatman forms. | `BookingController`, `CabBookingController`, `DirectBookingController`, `BoatBookingController`, `TourBookingController`, `LeadController`, `LeadSourceController`, `BoatmanController` |
| 5 | Every POST form disables its submit button and shows "Saving…" after the first valid submit. It is skipped when a confirmation or in-browser check cancels the submit, and the button is re-enabled after 15 s or when the user navigates back. | `layouts/footer.blade.php` |

**Tested locally (all database changes rolled back):**
- overpayment, ₹0 payment and an already fully-paid booking
- cab payment cap
- lead payments: half-filled row, over the total, empty list, valid rows
- short and invalid phone numbers
- reversed cab dates and a cab advance over the total
- `.php` uploads to banners and reels
- Package Create error pop-up, with the typed value restored
- YouTube edit pop-up: the right row reopens and keeps what was typed
- the "Saving…" button lock

**Still open (items 6–9):**
- one shared confirmation pop-up
- message clean-up, including the 10 deletes shown as red errors
- moving status toggles off GET links
- cleaning up the existing bad data

---

## Fix log: items 6–9 (11 Dec 2026, local copy, not deployed)

| # | What changed | Files |
|---|---|---|
| 6 | **One shared confirmation pop-up** (`vkConfirm`) replaces all 25 browser `confirm()` boxes and the old delete pop-up. Risky actions get a red "Yes, delete / remove / cancel" button; cancelling closes quietly, with no red "Cancelled" pop-up. Pages can opt in with `data-confirm="…"` on a form or link. **New confirmations:** staff password reset, switching a category / sub-category / product / package / boat / boat type off the website, and agent active/inactive. Payment account balance reset only accepts `initial` or `zero`. It has no button in the admin today. | `layouts/footer.blade.php`, 19 page views, `PaymentAccountController` |
| 7 | **Messages:** the 10 successful deletes now show a green "<Thing> deleted." toast instead of a red error. `info` and `warning` messages now appear. Per-page success/error boxes were removed from 38 pages, so each message shows once, as a toast. Error toasts stay 8 s with a close button. | 10 controllers, `layouts/footer.blade.php`, 38 page views |
| 8 | **Status switches** (category, category on-home / show-price, sub-category, product, product on-home, package, boat, boat type, agent service, vendor service, lead source, agent) now use POST with the CSRF token; GET returns 405. One shared handler (`vkToggle`) shows the result, and if the save fails it flips the switch back and shows an error. | `routes/web.php`, 8 controllers, 9 page views, `agent/table.blade.php` |
| 9 | **Bad-data check:** `php artisan vk:data-check` lists, with a link to the page to fix each one: bookings paid above their total, bookings whose stored "paid" differs from their payment records, trips that end before they start, cabs returning before pickup, cabs paid above their total, and invalid phone numbers. It is **read-only**: which number is wrong (the total or a payment, the start or the end date) needs a person to decide. Current result: 5 overpaid bookings, 6 reversed enquiry dates, 1 reversed cab. | `app/Console/Commands/DataCheck.php` |

**Phone rule loosened:** the check showed that real numbers such as "+1 (479) 715-2591" and "+91  7003815562" failed the rule added in fix 4. It now accepts 10–15 digits with an optional +, spaces, dashes or brackets. Every phone number in the current data passes.

**Tested in the browser:**
- switch-off confirmation (warning style); cancelling keeps the switch on
- on-home switch saves by POST and was switched back afterwards
- GET to a toggle URL returns 405
- delete confirmations on category, lead source, hero slide, enquiry and bulk enquiry; cancel leaves the data untouched
- a full delete of a throwaway lead source shows the green "Lead source deleted." toast
- 30 admin pages load with the shared scripts

**Bulk Confirm / Cancel on All Bookings (fixed after the log above):** both buttons posted to `/admin/bookings`, which has no POST route, so they errored.
- **Cancel** now posts to a new route, `bookings.bulk-status` (BookingController@bulkStatus), which uses the same permission as a single status change (`booking-status-change`).
- The pop-up requires a reason. Completed or already-cancelled bookings are skipped.
- Staff can only cancel their own bookings, the same rule as the list.
- Refunds are not set in bulk. If any cancelled booking had payments, the message lists them so refunds can be recorded on each one.
- **Confirm was removed.** The status column only allows confirmed / in progress / completed / cancelled, and every booking is created confirmed, so there is nothing for it to confirm. The "Not started" filter and badge styles in the bookings code refer to a status the database cannot store.
- **Tested** inside a rolled-back transaction: missing reason, nothing selected, the old "confirm" value, and a mix of open, cancelled and unknown IDs. The browser pop-up was checked with its submission blocked.
