<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\PaymentAccount;
use App\Models\ServiceType;
use App\Models\ServiceTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Barryvdh\DomPDF\Facade\Pdf;

class TourBookingController extends Controller
{
    public function __construct()
    {
        // publicVoucher is reachable via a signed URL (no admin login) —
        // that route's own `signed` middleware is what guards it instead.
        $this->middleware('permission:booking-create')->except(['publicVoucher']);
    }

    /**
     * Cross-field checks the basic rules can't express: date order and amounts.
     * Dates are only compared when both are filled, since blank hotel rows are allowed.
     * Pass $checkAdvance=false on update, where the advance comes from payment records.
     */
    private function validateTourConsistency(Request $request, bool $checkAdvance = true): void
    {
        $errors = [];
        $start  = $request->tour_start;
        $end    = $request->tour_end;
        if ($start && $end && strtotime($end) < strtotime($start)) {
            $errors['tour_end'] = 'Tour end date cannot be before the start date.';
        }

        foreach ((array) $request->hotels as $i => $h) {
            if (!empty($h['checkin']) && !empty($h['checkout']) && strtotime($h['checkout']) < strtotime($h['checkin'])) {
                $errors["hotels.$i.checkout"] = 'Hotel ' . ($i + 1) . ': check-out cannot be before check-in.';
            }
        }

        $amount   = (float) $request->booking_amount;
        $discount = (float) ($request->discount ?? 0);
        if ($discount > $amount) {
            $errors['discount'] = 'Discount cannot be more than the booking amount.';
        }
        if ($checkAdvance && (float) ($request->advance_paid ?? 0) > max(0, $amount - $discount)) {
            $errors['advance_paid'] = 'Advance paid cannot be more than the booking amount after discount.';
        }

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    /**
     * Map the tour booking form's status options (confirm/pending/inquiry/cancelled)
     * to the bookings.booking_status enum (confirmed/in_progress/completed/cancelled).
     */
    private function mapBookingStatus(?string $formStatus): string
    {
        return match ($formStatus) {
            'pending', 'inquiry' => 'in_progress',
            'cancelled' => 'cancelled',
            default => 'confirmed',
        };
    }

    public function create()
    {
        $leadSources     = LeadSource::orderBy('name')->get();
        $paymentAccounts = PaymentAccount::where('is_active', 1)->orderBy('account_name')->get();

        // Load stay/hotel templates from DB grouped by city keyword
        $stayType = ServiceType::whereRaw("LOWER(name) LIKE '%stay%' OR LOWER(name) LIKE '%hotel%'")->first();
        $allStayTemplates = $stayType
            ? ServiceTemplate::where('service_type_id', $stayType->id)->where('is_active', 1)->orderBy('name')->pluck('name')->toArray()
            : [];

        $cities = ['Varanasi', 'Prayagraj', 'Ayodhya', 'Chitrakoot', 'Bodhgaya', 'Lucknow', 'Naimisharanya'];
        $cityKeywords = [
            'Varanasi'     => ['varanasi', 'kashi', 'banaras', 'benares', 'saket nagar', 'assi', 'dashashwamedh', 'ganga'],
            'Prayagraj'    => ['prayagraj', 'allahabad'],
            'Ayodhya'      => ['ayodhya', 'ayodh', 'ram ghat', 'ram mandir'],
            'Chitrakoot'   => ['chitrakoot'],
            'Bodhgaya'     => ['bodhgaya', 'bodh gaya', 'bodh'],
            'Lucknow'      => ['lucknow'],
            'Naimisharanya'=> ['naimisharanya', 'nimsar', 'naimisha'],
        ];

        $hotelsByCity = [];
        foreach ($cities as $city) {
            $keywords = $cityKeywords[$city];
            $matched = array_filter($allStayTemplates, function($name) use ($keywords) {
                $lower = strtolower($name);
                foreach ($keywords as $kw) {
                    if (str_contains($lower, $kw)) return true;
                }
                return false;
            });
            $hotelsByCity[$city] = array_values($matched);
        }

        // Hotels that didn't match any city go into every city's list
        $unmatched = array_filter($allStayTemplates, function($name) use ($cityKeywords) {
            $lower = strtolower($name);
            foreach ($cityKeywords as $kws) {
                foreach ($kws as $kw) {
                    if (str_contains($lower, $kw)) return false;
                }
            }
            return true;
        });
        foreach ($cities as $city) {
            $hotelsByCity[$city] = array_merge($hotelsByCity[$city], array_values($unmatched));
        }

        return view('admin.bookings.tour-booking', compact('leadSources', 'paymentAccounts', 'hotelsByCity'), [
            'page_title' => 'New Tour Package Booking',
        ]);
    }

    /** Payment methods offered on the tour booking payment forms */
    private const PAYMENT_METHODS = ['cash', 'upi', 'bank_transfer', 'cheque', 'online', 'card'];

    /**
     * Validate a payment entry. Non-cash payments must name the account the money
     * went into; cash must name who received it, so every rupee is traceable.
     */
    private function validatePaymentInput(Request $request, bool $needReason = false): array
    {
        $isCash = $request->input('payment_method') === 'cash';

        return $request->validate([
            'payment_date'       => 'required|date|before_or_equal:today',
            'payment_time'       => 'nullable|date_format:H:i',
            'amount'             => 'required|numeric|min:1',
            'payment_method'     => 'required|in:' . implode(',', self::PAYMENT_METHODS),
            'payment_account_id' => $isCash ? 'nullable|exists:payment_accounts,id' : 'required|exists:payment_accounts,id',
            'cash_receiver_name' => $isCash ? 'required|string|max:150' : 'nullable|string|max:150',
            'reference_number'   => 'nullable|string|max:100',
            'notes'              => 'nullable|string|max:255',
            'reason'             => $needReason ? 'required|string|max:255' : 'nullable',
        ], [
            'payment_account_id.required' => 'Choose the account this payment was received in.',
            'cash_receiver_name.required' => 'Enter who received the cash.',
            'payment_date.before_or_equal' => 'Payment date cannot be in the future.',
            'reason.required'             => 'Please give a reason for this change.',
        ]);
    }

    /** Record who changed money on a booking, visible in Activity Logs. */
    private function logPaymentActivity(Booking $booking, string $action, array $props): void
    {
        activity('payments')
            ->performedOn($booking)
            ->causedBy(auth('admin')->user())
            ->withProperties($props + ['booking_number' => $booking->booking_number])
            ->log($action);
    }

    /** Add a payment entry to a tour booking */
    public function addPayment(Request $request, $id)
    {
        $booking = Booking::findOrFail($id);
        if (!auth('admin')->user()->can('payment-create')) abort(403);

        $data = $this->validatePaymentInput($request);

        // Block overpayment: money above the balance is almost always a typo or a duplicate entry
        $paid = (float) BookingPayment::where('booking_id', $booking->id)->sum('amount');
        $due  = max(0, (float) $booking->total_amount - $paid);
        if ((float) $data['amount'] > $due) {
            return back()->withInput()->with('error',
                $due > 0
                    ? 'Amount ₹' . number_format($data['amount']) . ' is more than the balance due of ₹' . number_format($due) . '.'
                    : 'This booking is already fully paid.');
        }

        $payment = BookingPayment::create([
            'booking_id'         => $booking->id,
            'payment_account_id' => $data['payment_account_id'] ?? null,
            'payment_date'       => $data['payment_date'],
            'payment_time'       => $data['payment_time'] ?? null,
            'amount'             => $data['amount'],
            'payment_method'     => $data['payment_method'],
            'cash_receiver_name' => $data['payment_method'] === 'cash' ? $data['cash_receiver_name'] : null,
            'reference_number'   => $data['reference_number'] ?? null,
            'notes'              => $data['notes'] ?? null,
            'received_by'        => auth('admin')->id(),
        ]);
        $this->syncPaidAmounts($booking);
        $this->logPaymentActivity($booking, 'Payment added', ['payment_id' => $payment->id, 'amount' => (float) $data['amount'], 'method' => $data['payment_method']]);

        return redirect()->route('tour-booking.show', $id)
            ->with('success', '✅ Payment of ₹' . number_format($data['amount']) . ' recorded on ' . \Carbon\Carbon::parse($data['payment_date'])->format('d M Y'));
    }

    /** Correct a recorded payment (amount, date, method, account…). Requires a reason. */
    public function updatePayment(Request $request, $id, $paymentId)
    {
        $booking = Booking::findOrFail($id);
        $payment = BookingPayment::where('booking_id', $booking->id)->findOrFail($paymentId);
        if (!auth('admin')->user()->can('payment-edit')) abort(403);

        $data = $this->validatePaymentInput($request, true);

        // The edited amount may use this payment's own share of the total plus whatever is still due
        $paidOthers = (float) BookingPayment::where('booking_id', $booking->id)->where('id', '!=', $payment->id)->sum('amount');
        $maxAllowed = max(0, (float) $booking->total_amount - $paidOthers);
        if ((float) $data['amount'] > $maxAllowed) {
            return back()->withInput()->with('error', 'Amount can be at most ₹' . number_format($maxAllowed) . ' (booking total minus other payments).');
        }

        $before = $payment->only(['amount', 'payment_date', 'payment_method', 'payment_account_id', 'reference_number']);
        $payment->update([
            'payment_account_id' => $data['payment_account_id'] ?? null,
            'payment_date'       => $data['payment_date'],
            'payment_time'       => $data['payment_time'] ?? $payment->payment_time,
            'amount'             => $data['amount'],
            'payment_method'     => $data['payment_method'],
            'cash_receiver_name' => $data['payment_method'] === 'cash' ? $data['cash_receiver_name'] : null,
            'reference_number'   => $data['reference_number'] ?? null,
            'notes'              => $data['notes'] ?? $payment->notes,
        ]);
        $this->syncPaidAmounts($booking);
        $this->logPaymentActivity($booking, 'Payment edited', [
            'payment_id' => $payment->id, 'reason' => $data['reason'],
            'before' => $before, 'after' => $payment->only(array_keys($before)),
        ]);

        return redirect()->route('tour-booking.show', $id)->with('success', '✅ Payment updated.');
    }

    /** Remove a wrong payment. Soft-deleted (recoverable) and logged with a reason. */
    public function deletePayment(Request $request, $id, $paymentId)
    {
        $booking = Booking::findOrFail($id);
        $payment = BookingPayment::where('booking_id', $booking->id)->findOrFail($paymentId);
        if (!auth('admin')->user()->can('payment-delete')) abort(403);

        $request->validate(['reason' => 'required|string|max:255'], ['reason.required' => 'Please give a reason for deleting this payment.']);

        $snapshot = $payment->only(['id', 'amount', 'payment_date', 'payment_method', 'payment_account_id', 'reference_number', 'cash_receiver_name']);
        $payment->delete(); // soft delete: excluded from totals, still restorable from the database
        $this->syncPaidAmounts($booking);
        $this->logPaymentActivity($booking, 'Payment deleted', ['reason' => $request->reason, 'payment' => $snapshot]);

        return redirect()->route('tour-booking.show', $id)
            ->with('success', '🗑 Payment of ₹' . number_format($snapshot['amount']) . ' removed.');
    }

    /** Read-only view of tour booking */
    public function view($id)
    {
        $booking = Booking::with(['lead', 'quotation.items', 'payments'])
            ->withSum('payments', 'amount')
            ->findOrFail($id);

        $serviceData   = $this->parseServiceData($booking);
        $expenses      = [
            'hotel' => (float)($serviceData['hotel']['b2b'] ?? 0),
            'cab'   => (float)($serviceData['cab']['b2b']   ?? 0),
            'boat'  => (float)($serviceData['boat']['b2b']  ?? 0),
            'guide' => (float)($serviceData['guide']['b2b'] ?? 0),
        ];
        $internalNotes = $serviceData['internal'] ?? ($booking->lead->notes ?? '');

        return view('admin.bookings.tour-booking-view',
            compact('booking','expenses','internalNotes','serviceData'), [
            'page_title' => 'Tour Booking — ' . $booking->booking_number,
        ]);
    }

    /** Parse booking notes into structured service data */
    private function parseServiceData(Booking $booking): array
    {
        // Prefer quotation.notes (where we now store JSON); fall back to booking.notes (old)
        $raw = $booking->quotation?->notes ?? $booking->notes ?? '';
        $data = null;

        // Try JSON first (new format)
        if ($raw && substr(trim($raw), 0, 1) === '{') {
            $data = json_decode($raw, true);
        }

        // Fallback: parse old "B2B: Hotel ₹X | Cab ₹X ..." text format
        if (!$data) {
            $expenses = ['hotel' => 0, 'cab' => 0, 'boat' => 0, 'guide' => 0];
            if (str_contains($raw, 'B2B:')) {
                preg_match('/Hotel ₹([\d,]+)/', $raw, $m); $expenses['hotel'] = (int)str_replace(',','',$m[1]??0);
                preg_match('/Cab ₹([\d,]+)/',   $raw, $m); $expenses['cab']   = (int)str_replace(',','',$m[1]??0);
                preg_match('/Boat ₹([\d,]+)/',  $raw, $m); $expenses['boat']  = (int)str_replace(',','',$m[1]??0);
                preg_match('/Guide ₹([\d,]+)/', $raw, $m); $expenses['guide'] = (int)str_replace(',','',$m[1]??0);
            }
            $data = [
                'hotel' => ['b2b' => $expenses['hotel']],
                'cab'   => ['b2b' => $expenses['cab']],
                'boat'  => ['b2b' => $expenses['boat']],
                'guide' => ['b2b' => $expenses['guide']],
                'internal' => trim(preg_replace('/B2B:.*$/m', '', $raw)),
            ];
        }

        return $data;
    }

    /** Show tour booking detail (same layout as create) */
    public function show($id)
    {
        $booking = Booking::with(['lead', 'quotation.items', 'payments.paymentAccount'])
            ->withSum('payments', 'amount')
            ->findOrFail($id);

        $leadSources     = LeadSource::orderBy('name')->get();
        $paymentAccounts = PaymentAccount::where('is_active', 1)->orderBy('account_name')->get();
        // received_by holds an admin id (BookingPayment::receivedBy() points at users, which is wrong here)
        $adminNames      = \App\Models\Admin\Admin::whereIn('id', $booking->payments->pluck('received_by')->filter())->pluck('name', 'id');
        $serviceData     = $this->parseServiceData($booking);
        $expenses      = [
            'hotel' => (float)($serviceData['hotel']['b2b'] ?? 0),
            'cab'   => (float)($serviceData['cab']['b2b']   ?? 0),
            'boat'  => (float)($serviceData['boat']['b2b']  ?? 0),
            'guide' => (float)($serviceData['guide']['b2b'] ?? 0),
        ];
        $internalNotes = $serviceData['internal'] ?? ($booking->lead->notes ?? '');

        return view('admin.bookings.tour-booking-detail',
            compact('booking','leadSources','expenses','internalNotes','serviceData','paymentAccounts','adminNames'), [
            'page_title' => 'Tour Booking — ' . $booking->booking_number,
        ]);
    }

    /**
     * Validation rules shared by create (store) and edit (update), so the two
     * forms can't drift apart. Payment-entry rules are store-only: on edit,
     * money is recorded through Payment History, not this form.
     */
    private function tourRules(): array
    {
        return [
            'guest_name'      => 'required|string|max:255',
            'phone'           => 'required|string|max:20|regex:/^\+?(?:[\s\-()]*[0-9]){10,15}[\s\-()]*$/',
            'alt_phone'       => 'nullable|string|max:20|regex:/^\+?(?:[\s\-()]*[0-9]){10,15}[\s\-()]*$/',
            'email'           => 'nullable|email|max:255',
            'country'         => 'nullable|string|max:100',
            'state'           => 'nullable|string|max:100',
            'city'            => 'nullable|string|max:100',
            'lead_source_id'  => 'required|exists:lead_sources,id',
            'package_name'    => 'required|string|max:255',
            'tour_start'      => 'required|date',
            'tour_end'        => 'nullable|date',
            'adults'          => 'nullable|integer|min:1',
            'children'        => 'nullable|integer|min:0',
            'infants'         => 'nullable|integer|min:0',
            'pickup_point'    => 'nullable|string|max:255',
            'drop_point'      => 'nullable|string|max:255',
            'booking_amount'  => 'required|numeric|min:0',
            'discount'        => 'nullable|numeric|min:0',
            'is_gst_invoice'  => 'nullable|boolean',
            'gst_rate'        => 'nullable|numeric|min:0|max:28',
            'gst_amount'      => 'nullable|numeric|min:0',
            'customer_gstin'  => 'nullable|string|max:20',
            'booking_status'  => 'nullable|string|in:confirm,pending,inquiry,cancelled',
            'inclusions'      => 'nullable|string|max:1000',
            'trip_summary'    => 'nullable|string',
            'itinerary'       => 'nullable|string',
            'internal_notes'  => 'nullable|string',
            // Shown only on the guest confirmation
            'conf_title'      => 'nullable|string|max:120',
            'conf_included'   => 'nullable|string|max:500',
            'boat_seating'    => 'nullable|string|max:100',
            'boat_ghat'       => 'nullable|string|max:150',
            'boat_coverage'   => 'nullable|string|max:150',
            // Expenses
            'hotels'             => 'nullable|array',
            'hotels.*.city'      => 'nullable|string|max:100',
            'hotels.*.name'      => 'nullable|string|max:255',
            'hotels.*.room_type' => 'nullable|string|max:100',
            'hotels.*.flat_name' => 'nullable|string|max:255',
            'hotels.*.rooms'     => 'nullable|string|max:150',
            'hotels.*.checkin'   => 'nullable|date',
            'hotels.*.checkout'  => 'nullable|date',
            'hotels.*.b2b'       => 'nullable|numeric|min:0',
            'exp_hotel'          => 'nullable|numeric|min:0',
            'exp_cab'            => 'nullable|numeric|min:0',
            'exp_boat'           => 'nullable|numeric|min:0',
            'exp_guide'          => 'nullable|numeric|min:0',
            // Cab / driver
            'driver_name'        => 'nullable|string|max:255',
            'cab_pickup_time'    => 'nullable|string|max:10',
        ];
    }

    /**
     * The cab and boat type dropdowns always submit a value, so a booking with no cab used to be
     * saved as "Sedan / Swift Dzire" and printed on the voucher. Treat a service as booked only
     * when it has a cost or a real detail; otherwise store it empty.
     */
    private function dropUnusedServices(array $cab, array $boat, array $guide): array
    {
        $used = fn (array $svc, array $keys) => collect($keys)->contains(fn ($k) => !empty($svc[$k]));
        if (!$used($cab, ['b2b', 'cab_route', 'cab_from', 'cab_to', 'driver_name', 'pickup_time'])) {
            $cab = array_map(fn () => null, $cab); $cab['b2b'] = 0;
        }
        if (!$used($boat, ['b2b', 'boat_date', 'boat_time', 'boat_ghat', 'boat_seating', 'boat_coverage'])) {
            $boat = array_map(fn () => null, $boat); $boat['b2b'] = 0;
        }
        if (!$used($guide, ['b2b', 'guide_name', 'guide_from', 'guide_to'])) {
            $guide = array_map(fn () => null, $guide); $guide['b2b'] = 0;
        }
        return [$cab, $boat, $guide];
    }

    /** Recalculate a booking's paid/pending totals from its (non-deleted) payment records. */
    private function syncPaidAmounts(Booking $booking): void
    {
        $paid = (float) BookingPayment::where('booking_id', $booking->id)->sum('amount');
        $booking->update([
            'paid_amount'    => $paid,
            'pending_amount' => max(0, (float) $booking->total_amount - $paid),
        ]);
    }

    /** Update existing tour booking */
    public function update(Request $request, $id)
    {
        $booking = Booking::with(['lead','quotation.items','payments'])->findOrFail($id);
        $lead    = $booking->lead;

        $request->validate($this->tourRules() + [
            'cancel_reason' => 'nullable|required_if:booking_status,cancelled|string|max:1000',
            'refund_amount' => 'nullable|numeric|min:0',
        ], [
            'cancel_reason.required_if' => 'Please enter a reason when cancelling the booking.',
        ]);
        $this->validateTourConsistency($request, false);

        // Paid always comes from payment records, never from this form
        $paid = (float) $booking->payments->sum('amount');

        $newStatus = $request->input('booking_status', $lead->booking_status);
        if ($request->filled('booking_status') && $newStatus !== $lead->booking_status
            && !auth('admin')->user()->can('booking-status-change')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'booking_status' => "You don't have permission to change the booking status.",
            ]);
        }
        $refund = (float) ($request->refund_amount ?? 0);
        if ($newStatus === 'cancelled' && $refund > $paid) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'refund_amount' => 'Refund cannot be more than the ₹' . number_format($paid) . ' paid so far.',
            ]);
        }

        // Merge-safe input: use the submitted value when the form sent the field,
        // otherwise keep what is saved. A field missing from the form can then
        // never blank out stored data (this used to wipe country, pickup/drop, driver…).
        $existing = $this->parseServiceData($booking);
        $in = fn (string $key, $fallback = null) => $request->exists($key) ? $request->input($key) : $fallback;

        DB::beginTransaction();
        try {
            $bookingAmount = (float) $request->booking_amount;
            $discount      = (float) ($request->discount ?? 0);
            $net           = max(0, $bookingAmount - $discount);
            $balance       = max(0, $net - $paid);

            // ── Hotels ──
            $existingHotels = $existing['hotels'] ?? [];
            $hotelRows = [];
            $hotelB2b  = 0;
            // svc_<key>=0 means the service was removed on the form: clear it.
            // (Its fields are disabled, so they are absent from the request and the merge-safe
            // fallbacks below would otherwise keep the old values.)
            $svcOff = fn (string $k) => $request->exists("svc_$k") && !$request->boolean("svc_$k");
            if ($svcOff('hotel')) {
                // no stay in this booking
            } elseif ($request->exists('hotels') || $request->exists('svc_hotel')) {
                foreach ((array) $request->input('hotels', []) as $h) {
                    if (empty($h['name']) && empty($h['city'])) continue;
                    $nights = 0;
                    if (!empty($h['checkin']) && !empty($h['checkout'])) {
                        $nights = max(0, (int) \Carbon\Carbon::parse($h['checkin'])->diffInDays(\Carbon\Carbon::parse($h['checkout'])));
                    }
                    // Keep a saved flat name if this row didn't send one (matched by hotel name)
                    $flat = array_key_exists('flat_name', $h)
                        ? ($h['flat_name'] ?? '')
                        : (collect($existingHotels)->firstWhere('name', $h['name'] ?? null)['flat_name'] ?? '');
                    $rooms = array_key_exists('rooms', $h)
                        ? trim((string) ($h['rooms'] ?? ''))
                        : (collect($existingHotels)->firstWhere('name', $h['name'] ?? null)['rooms'] ?? '');
                    $b2b = (float) ($h['b2b'] ?? 0);
                    $hotelB2b += $b2b;
                    $hotelRows[] = [
                        'city'      => $h['city']      ?? '',
                        'name'      => $h['name']      ?? '',
                        'room_type' => $h['room_type'] ?? '',
                        'flat_name' => $flat,
                        'rooms'     => $rooms,
                        'checkin'   => $h['checkin']   ?? '',
                        'checkout'  => $h['checkout']  ?? '',
                        'nights'    => $nights,
                        'b2b'       => $b2b,
                    ];
                }
            } else {
                $hotelRows = $existingHotels;
                $hotelB2b  = (float) collect($existingHotels)->sum('b2b');
            }
            if (empty($hotelRows) && !$svcOff('hotel')) {
                $hotelB2b = (float) $in('exp_hotel', $existing['hotel']['b2b'] ?? 0);
            }

            // ── Cab / boat / guide ──
            $exC = $existing['cab'] ?? []; $exB = $existing['boat'] ?? []; $exG = $existing['guide'] ?? [];
            $cab = [
                'cab_type'    => $in('cab_type',        $exC['cab_type']    ?? null),
                'cab_route'   => $in('cab_route',       $exC['cab_route']   ?? null),
                'cab_from'    => $in('cab_from',        $exC['cab_from']    ?? null),
                'cab_to'      => $in('cab_to',          $exC['cab_to']      ?? null),
                'driver_name' => $in('driver_name',     $exC['driver_name'] ?? null),
                'pickup_time' => $in('cab_pickup_time', $exC['pickup_time'] ?? null),
                'b2b'         => (float) $in('exp_cab', $exC['b2b'] ?? 0),
            ];
            $boat = [
                'boat_type' => $in('boat_type', $exB['boat_type'] ?? null),
                'boat_ride' => $in('boat_ride', $exB['boat_ride'] ?? null),
                'boat_date' => $in('boat_date', $exB['boat_date'] ?? null),
                'boat_time' => $in('boat_time', $exB['boat_time'] ?? null),
                'boat_seating'  => $in('boat_seating',  $exB['boat_seating']  ?? null),
                'boat_ghat'     => $in('boat_ghat',     $exB['boat_ghat']     ?? null),
                'boat_coverage' => $in('boat_coverage', $exB['boat_coverage'] ?? null),
                'b2b'       => (float) $in('exp_boat', $exB['b2b'] ?? 0),
            ];
            $guide = [
                'guide_name' => $in('guide_name', $exG['guide_name'] ?? null),
                'guide_from' => $in('guide_from', $exG['guide_from'] ?? null),
                'guide_to'   => $in('guide_to',   $exG['guide_to']   ?? null),
                'guide_lang' => $in('guide_lang', $exG['guide_lang'] ?? null),
                'b2b'        => (float) $in('exp_guide', $exG['b2b'] ?? 0),
            ];
            foreach (['cab' => &$cab, 'boat' => &$boat, 'guide' => &$guide] as $k => &$svc) {
                if ($svcOff($k)) $svc = array_map(fn ($v) => null, $svc) + ['b2b' => 0];
                $svc['b2b'] = (float) ($svc['b2b'] ?? 0);
            }
            unset($svc);
            [$cab, $boat, $guide] = $this->dropUnusedServices($cab, $boat, $guide);
            $totalExpense = $hotelB2b + $cab['b2b'] + $boat['b2b'] + $guide['b2b'];

            $children = max(0, (int) $in('children', $existing['children'] ?? 0));
            $adults   = max(1, (int) $in('adults', $existing['adults'] ?? max(1, ($lead->pax ?? 1) - $children)));

            // array_merge keeps any keys older bookings stored that this form doesn't know about
            $serviceData = json_encode(array_merge($existing, [
                'hotels' => $hotelRows,
                'hotel'  => [
                    'hotel_name'     => $hotelRows[0]['name']     ?? '',
                    'hotel_checkin'  => $hotelRows[0]['checkin']  ?? '',
                    'hotel_checkout' => $hotelRows[0]['checkout'] ?? '',
                    'hotel_nights'   => $hotelRows[0]['nights']   ?? 1,
                    'b2b'            => $hotelB2b,
                ],
                'cab'          => $cab,
                'boat'         => $boat,
                'guide'        => $guide,
                'inclusions'   => $in('inclusions', $existing['inclusions'] ?? ''),
                'conf_title'   => $in('conf_title', $existing['conf_title'] ?? null),
                'conf_included'=> $in('conf_included', $existing['conf_included'] ?? null),
                'internal'     => $in('internal_notes', $existing['internal'] ?? null),
                'b2b_total'    => $totalExpense,
                'profit'       => $net - $totalExpense,
                'package_name' => $request->package_name,
                'pickup_point' => $in('pickup_point', $existing['pickup_point'] ?? null),
                'drop_point'   => $in('drop_point',   $existing['drop_point']   ?? null),
                'adults'       => $adults,
                'children'     => $children,
                'infants'      => (int) $in('infants', $existing['infants'] ?? 0),
            ]), JSON_UNESCAPED_UNICODE);

            // ── Lead ──
            $lead->update([
                'guest_name'         => $request->guest_name,
                'contact'            => $request->phone,
                'alt_phone'          => $in('alt_phone', $lead->alt_phone),
                'email'              => $in('email',     $lead->email),
                'country'            => $in('country',   $lead->country),
                'state'              => $in('state',     $lead->state),
                'city'               => $in('city',      $lead->city),
                'pax'                => $adults + $children,
                'short_plan'         => $request->trip_summary ?: $request->package_name,
                'lead_source_id'     => $request->lead_source_id,
                'booking_start_date' => $request->tour_start,
                'booking_end_date'   => $in('tour_end',  $lead->booking_end_date),
                'booking_status'     => $newStatus,
                'plan_detail'        => $in('itinerary', $lead->plan_detail),
                'total_amount'       => $net,
                'notes'              => $in('internal_notes', $lead->notes),
            ]);
            // Profit Analytics reads leads.total_expense for tours (not in Lead::$fillable)
            $lead->total_expense = $totalExpense;
            $lead->save();

            // ── Booking ──
            $bookingUpdate = [
                'total_amount'    => $net,
                'discount_amount' => $discount,
                'paid_amount'     => $paid,
                'pending_amount'  => $balance,
                'vendor_cost'     => $totalExpense,
                'booking_status'  => $this->mapBookingStatus($newStatus),
            ];
            if ($request->exists('is_gst_invoice')) {
                $isGst    = $request->boolean('is_gst_invoice');
                $gstRate  = $isGst ? (float) ($request->gst_rate ?? 0) : 0;
                $bookingUpdate += [
                    'is_gst_invoice' => $isGst ? 1 : 0,
                    'gst_rate'       => $gstRate,
                    'gst_amount'     => $isGst ? round($net * $gstRate / 100) : 0, // recomputed: never trust the readonly field
                    'taxable_amount' => $isGst ? $net : 0,
                    'customer_gstin' => $in('customer_gstin', $booking->customer_gstin),
                ];
            }
            if ($newStatus === 'cancelled') {
                $bookingUpdate += [
                    'cancel_reason'     => $request->cancel_reason,
                    'refund_amount'     => $refund,
                    'non_refund_amount' => max(0, $paid - $refund),
                    'cancelled_at'      => $booking->cancelled_at ?? now(),
                ];
            } elseif ($booking->booking_status === 'cancelled') {
                // Re-activated: clear cancellation so reports don't treat it as cancelled
                $bookingUpdate += ['cancel_reason' => null, 'refund_amount' => null, 'non_refund_amount' => null, 'cancelled_at' => null];
            }
            $booking->update($bookingUpdate);

            // Store service JSON in quotation.notes (bookings table has no notes column)
            if ($booking->quotation) {
                $booking->quotation->update(['notes' => $serviceData, 'total_amount' => $net, 'subtotal' => $bookingAmount]);
            }

            // Update quotation item price
            $item = $booking->quotation?->items?->first();
            if ($item) {
                $item->update(['unit_price' => $bookingAmount, 'total_price' => $bookingAmount]);
            }

            DB::commit();

            return redirect()->route('tour-booking.show', $id)
                ->with('success', '✅ Booking updated — ' . $booking->booking_number);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Tour booking update failed', ['booking_id' => $id, 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
            return back()->withInput()->with('error', 'Could not save the booking. Please try again; if it keeps failing, contact the admin.');
        }
    }

    /** Show printable Tour Booking Voucher */
    public function voucher($id)
    {
        $booking = Booking::with([
            'lead',
            'quotation.items.serviceTemplate.serviceType',
            'quotation.items.serviceType',
            'payments',
        ])->withSum('payments', 'amount')->findOrFail($id);

        return view('admin.bookings.tour-voucher', compact('booking'), [
            'page_title' => 'Tour Booking Voucher',
        ]);
    }

    /**
     * Same voucher, reachable without admin login via a signed URL — for
     * sharing with the guest on WhatsApp.
     */
    public function publicVoucher($id)
    {
        return $this->voucher($id);
    }

    /**
     * Same voucher as a real PDF file (not an HTML page) — lets the admin's
     * browser hand the actual file to the OS share sheet (navigator.share),
     * so "Share on WhatsApp" attaches the PDF itself instead of a text link.
     */
    public function voucherPdf($id)
    {
        $booking = Booking::with([
            'lead',
            'quotation.items.serviceTemplate.serviceType',
            'quotation.items.serviceType',
            'payments',
        ])->withSum('payments', 'amount')->findOrFail($id);

        $pdf = Pdf::loadView('admin.bookings.tour-voucher', compact('booking'))
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled'      => true,
                'defaultFont'          => 'sans-serif',
                'dpi'                  => 150,
            ]);

        return $pdf->download('Voucher-' . $booking->booking_number . '.pdf');
    }

    /** Show printable confirmation page */
    public function confirmation($id)
    {
        $booking = Booking::with(['lead.leadSource', 'quotation.items', 'payments'])
            ->withSum('payments', 'amount')
            ->findOrFail($id);
        $doc = \App\Support\TourConfirmation::build($booking);

        return view('admin.bookings.tour-confirmation', compact('booking', 'doc'), [
            'page_title' => 'Tour Booking Confirmation',
        ]);
    }

    /** Download PDF confirmation */
    public function downloadPdf($id)
    {
        $booking = Booking::with(['lead.leadSource', 'quotation.items', 'payments'])
            ->withSum('payments', 'amount')
            ->findOrFail($id);
        $doc = \App\Support\TourConfirmation::build($booking);

        $pdf = \PDF::loadView('admin.bookings.tour-confirmation-pdf', compact('booking', 'doc'));
        $pdf->getDomPDF()->getOptions()->setIsRemoteEnabled(true);

        $filename = 'Tour-Booking-' . ($booking->booking_number ?? $id) . '.pdf';
        return $pdf->download($filename);
    }

    public function store(Request $request)
    {
        $request->validate($this->tourRules() + [
            // Payment taken at creation time (edits use Payment History instead)
            'advance_paid'       => 'nullable|numeric|min:0',
            'payment_status'     => 'nullable|string',
            'payment_method'     => 'nullable|string',
            'payment_account_id' => 'nullable|exists:payment_accounts,id',
            'reference_number'   => 'nullable|string|max:100',
        ]);
        $this->validateTourConsistency($request);

        DB::beginTransaction();
        try {
            $bookingAmount = (float) $request->booking_amount;
            $discount      = (float) ($request->discount ?? 0);
            $advance       = (float) ($request->advance_paid ?? 0);
            $net           = max(0, $bookingAmount - $discount);
            $balance       = max(0, $net - $advance);

            // Build short plan
            $inclusions = trim($request->inclusions ?? '');
            $adults     = max(1, (int)($request->adults   ?? 1));
            $children   = max(0, (int)($request->children ?? 0));
            if ($request->trip_summary) {
                $shortPlan = $request->trip_summary;
            } else {
                $parts = [$request->package_name];
                $parts[] = 'Adults: ' . $adults . ($children ? ', Children: ' . $children : '');
                if ($inclusions) $parts[] = 'Incl: ' . $inclusions;
                $shortPlan = implode(' | ', $parts);
            }

            // Build hotel entries from multi-row array
            $hotelsArr = $request->hotels ?? [];
            $hotelB2b  = 0;
            $hotelRows = [];
            foreach ($hotelsArr as $h) {
                if (empty($h['name']) && empty($h['city'])) continue;
                $nights = 0;
                if (!empty($h['checkin']) && !empty($h['checkout'])) {
                    $nights = max(0, (int)\Carbon\Carbon::parse($h['checkin'])->diffInDays(\Carbon\Carbon::parse($h['checkout'])));
                }
                $b2b = (float)($h['b2b'] ?? 0);
                $hotelB2b += $b2b;
                $hotelRows[] = [
                    'city'      => $h['city']      ?? '',
                    'name'      => $h['name']      ?? '',
                    'room_type' => $h['room_type'] ?? '',
                    'flat_name' => $h['flat_name'] ?? '',
                    'rooms'     => trim((string) ($h['rooms'] ?? '')),
                    'checkin'   => $h['checkin']   ?? '',
                    'checkout'  => $h['checkout']  ?? '',
                    'nights'    => $nights,
                    'b2b'       => $b2b,
                ];
            }
            // Fallback: use flat exp_hotel if no array rows
            if (empty($hotelRows)) {
                $hotelB2b = (float)($request->exp_hotel ?? 0);
            }
            $totalExpense = $hotelB2b
                          + (float)($request->exp_cab   ?? 0)
                          + (float)($request->exp_boat  ?? 0)
                          + (float)($request->exp_guide ?? 0);

            [$cab, $boat, $guide] = $this->dropUnusedServices(
                ['cab_type' => $request->cab_type, 'cab_route' => $request->cab_route, 'cab_from' => $request->cab_from, 'cab_to' => $request->cab_to, 'driver_name' => $request->driver_name, 'pickup_time' => $request->cab_pickup_time, 'b2b' => (float)($request->exp_cab ?? 0)],
                ['boat_type' => $request->boat_type, 'boat_ride' => $request->boat_ride, 'boat_date' => $request->boat_date, 'boat_time' => $request->boat_time, 'boat_seating' => $request->boat_seating, 'boat_ghat' => $request->boat_ghat, 'boat_coverage' => $request->boat_coverage, 'b2b' => (float)($request->exp_boat ?? 0)],
                ['guide_name' => $request->guide_name, 'guide_from' => $request->guide_from, 'guide_to' => $request->guide_to, 'guide_lang' => $request->guide_lang, 'b2b' => (float)($request->exp_guide ?? 0)]
            );

            // Build full service details JSON
            $serviceJson = json_encode([
                'hotels' => $hotelRows,
                'hotel' => ['hotel_name' => $hotelRows[0]['name'] ?? '', 'hotel_checkin' => $hotelRows[0]['checkin'] ?? '', 'hotel_checkout' => $hotelRows[0]['checkout'] ?? '', 'hotel_nights' => $hotelRows[0]['nights'] ?? 1, 'b2b' => $hotelB2b],
                'cab'   => $cab,
                'boat'  => $boat,
                'guide' => $guide,
                'inclusions'    => $inclusions,
                'conf_title'    => $request->conf_title,
                'conf_included' => $request->conf_included,
                'internal'      => $request->internal_notes,
                'b2b_total'     => $totalExpense,
                'profit'        => $net - $totalExpense,
                'package_name'  => $request->package_name,
                'pickup_point'  => $request->pickup_point,
                'drop_point'    => $request->drop_point,
                'adults'        => $adults,
                'children'      => $children,
                'infants'       => (int)($request->infants ?? 0),
            ], JSON_UNESCAPED_UNICODE);

            // 1. Lead
            $lead = Lead::create([
                'guest_name'         => $request->guest_name,
                'contact'            => $request->phone,
                'alt_phone'          => $request->alt_phone,
                'email'              => $request->email,
                'country'            => $request->country,
                'state'              => $request->state,
                'city'               => $request->city,
                'pax'                => $adults + $children,
                'short_plan'         => $shortPlan,
                'lead_source_id'     => $request->lead_source_id,
                'booking_start_date' => $request->tour_start,
                'booking_end_date'   => $request->tour_end,
                'booking_status'     => $request->booking_status ?? 'confirm',
                'total_amount'       => $net,
                'plan_detail'        => $request->itinerary,
                'notes'              => $request->internal_notes,
                'added_by'           => auth('admin')->id(),
            ]);

            // 2. Quotation
            $quotation = Quotation::create([
                'lead_id'          => $lead->id,
                'quotation_number' => 'QT-' . time() . '-' . $lead->id,
                'quotation_date'   => now()->format('Y-m-d'),
                'valid_until'      => now()->addDays(7),
                'total_amount'     => $net,
                'subtotal'         => $bookingAmount,
                'status'           => 'accepted',
                'notes'            => 'Tour Package — ' . $request->package_name,
                'itinerary_html'   => $request->itinerary,
                'created_by'       => auth('admin')->id(),
            ]);

            // 3. Quotation item — always use Tour Package service type (id=13)
            // Find the Tour Package service type by name (robust, not hardcoded ID)
            $tourServiceType = \App\Models\ServiceType::where('name', 'like', '%Tour%')->first();
            $tourTemplate    = $tourServiceType
                ? \App\Models\ServiceTemplate::where('service_type_id', $tourServiceType->id)->first()
                : \App\Models\ServiceTemplate::find(65);

            QuotationItem::create([
                'quotation_id'        => $quotation->id,
                'service_type_id'     => $tourServiceType?->id ?? 13,
                'service_template_id' => $tourTemplate?->id,
                'quantity'            => 1,
                'unit_price'          => $bookingAmount,
                'total_price'         => $bookingAmount,
                'service_date'        => $request->tour_start,
                'notes'               => $request->package_name,
            ]);

            // 4. Booking
            $isGst       = $request->boolean('is_gst_invoice');
            $gstRate     = $isGst ? (float)($request->gst_rate ?? 0) : 0;
            $gstAmount   = $isGst ? (float)($request->gst_amount ?? round($net * $gstRate / 100)) : 0;
            $taxableAmt  = $isGst ? $net : 0;

            $booking = Booking::create([
                'quotation_id'       => $quotation->id,
                'lead_id'            => $lead->id,
                'booking_number'     => 'BK-' . date('Ymd') . '-' . str_pad($lead->id, 4, '0', STR_PAD_LEFT),
                'booking_date'       => now()->format('Y-m-d'),
                'booking_status'     => $this->mapBookingStatus($request->booking_status),
                'total_amount'       => $net,
                'paid_amount'        => $advance,
                'pending_amount'     => $balance,
                'discount_amount'    => $discount,
                'vendor_cost'        => $totalExpense,
                'is_gst_invoice'     => $isGst ? 1 : 0,
                'gst_rate'           => $gstRate,
                'gst_amount'         => $gstAmount,
                'taxable_amount'     => $taxableAmt,
                'customer_gstin'     => $request->customer_gstin,
                'tax_amount'         => $gstAmount,
                'notes'              => $serviceJson,
                'created_by'         => auth('admin')->id(),
            ]);

            // Profit Analytics reads leads.total_expense for tours (not in Lead::$fillable)
            $lead->total_expense = $totalExpense;
            $lead->save();

            // Store service JSON in quotation.notes (bookings table has no notes column)
            $quotation->update(['is_converted' => true, 'booking_id' => $booking->id, 'notes' => $serviceJson]);

            // 5. Payment record
            if ($advance > 0) {
                BookingPayment::create([
                    'booking_id'         => $booking->id,
                    'payment_account_id' => $request->payment_account_id ?? PaymentAccount::first()?->id,
                    'payment_date'       => now()->format('Y-m-d'),
                    'amount'             => $advance,
                    'payment_method'     => $request->payment_method ?? 'cash',
                    'reference_number'   => $request->reference_number,
                    'received_by'        => auth('admin')->id(),
                ]);
            }

            DB::commit();

            return redirect()
                ->route('bookings.index', ['service_type' => 'tour', 'status' => 'confirmed'])
                ->with('success', '✅ Tour booking confirmed! ' . $booking->booking_number . ' — Use the 📄 or ⬇ buttons to print/download confirmation.');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Tour booking failed: ' . $e->getMessage());
            return back()->withInput()->with('error', 'Failed: ' . $e->getMessage());
        }
    }
}
