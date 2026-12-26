<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only view over every payment table, combined with UNION ALL so that
 * filtering, sorting, totals and pagination all happen in the database.
 *
 * Lead payments are left out: they belong to leads that already have a booking
 * and would be counted twice.
 */
class PaymentTransactionQuery
{
    public const SOURCES = [
        'stay' => 'Stay / Hotel', 'tour' => 'Tour', 'cab' => 'Cab', 'boat' => 'Boat',
        'other' => 'Other booking', 'vendor' => 'Vendor',
    ];

    // Stay, tour and other all come from booking_payments, so they share "TR"
    public const PREFIXES = ['stay' => 'TR', 'tour' => 'TR', 'other' => 'TR', 'cab' => 'CB', 'boat' => 'BT', 'vendor' => 'VN'];

    public const METHODS = [
        'cash' => 'Cash', 'upi' => 'UPI', 'bank_transfer' => 'Bank transfer', 'card' => 'Card',
        'cheque' => 'Cheque', 'online' => 'Online', 'other' => 'Other', 'unknown' => 'Unknown',
    ];

    public const NO_PROPERTY = '-none-';

    public const SORTS = ['date' => 'paid_on', 'amount' => 'amount', 'customer' => 'party_name'];

    /**
     * @param array    $f       Cleaned filters, see PaymentTransactionController::filters()
     * @param int|null $ownerId When set, only payments on bookings created by this admin
     */
    public function filtered(array $f, ?int $ownerId): Builder
    {
        $this->avoidMariaDbCrash();

        $union = $this->tour()
            ->unionAll($this->cab())
            ->unionAll($this->boat())
            ->unionAll($this->vendor());

        $q = DB::query()->fromSub($union, 't');

        // Vendor payments have no owning booking, so they never match an owner.
        if ($ownerId !== null) {
            $q->where('t.owner_id', $ownerId);
        }

        if ($f['record'] === 'active') {
            $q->whereNull('t.deleted_at');
        } elseif ($f['record'] === 'deleted') {
            $q->whereNotNull('t.deleted_at');
        }

        if ($f['from']) $q->where('t.paid_on', '>=', $f['from']);
        if ($f['to'])   $q->where('t.paid_on', '<=', $f['to']);

        // Only stays have a property, so choosing one also narrows to stays
        if ($f['property'] === self::NO_PROPERTY) {
            $q->where('t.source', 'stay')->whereNull('t.property');
        } elseif ($f['property'] !== '') {
            $q->where('t.property', $f['property']);
        }

        if ($f['direction'] !== '') $q->where('t.direction', $f['direction']);
        if ($f['source'])           $q->whereIn('t.source', $f['source']);
        if ($f['method'])           $q->whereIn('t.method', $f['method']);

        if ($f['account_id']) {
            $ids  = array_values(array_filter($f['account_id'], 'is_numeric'));
            $none = in_array('none', $f['account_id'], true);
            $q->where(function ($w) use ($ids, $none) {
                if ($ids)  $w->whereIn('t.account_id', $ids);
                if ($none) $w->orWhereNull('t.account_id');
            });
        }

        if ($f['received_by'] !== '')    $q->where('t.received_by', $f['received_by']);
        if ($f['cash_receiver'] !== '')  $q->where('t.cash_receiver', 'like', $this->like($f['cash_receiver']));
        if ($f['min'] !== '')            $q->where('t.amount', '>=', $f['min']);
        if ($f['max'] !== '')            $q->where('t.amount', '<=', $f['max']);
        if ($f['booking_status'] !== '') $q->where('t.booking_status', $f['booking_status']);

        if ($f['has_reference'] === 'yes') {
            $q->whereNotNull('t.reference_no')->where('t.reference_no', '!=', '');
        } elseif ($f['has_reference'] === 'no') {
            $q->where(fn ($w) => $w->whereNull('t.reference_no')->orWhere('t.reference_no', ''));
        }

        if ($f['q'] !== '') {
            $this->search($q, $f['q']);
        }

        return $q;
    }

    /**
     * MariaDB 10.4 segfaults (the whole database server goes down) when it pushes
     * a filter on the boat JSON columns into the UNION. Switch that optimisation
     * off for this connection. Do not remove without testing every filter.
     */
    private function avoidMariaDbCrash(): void
    {
        $version = DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);

        if (stripos($version, 'MariaDB') !== false) {
            DB::statement("SET SESSION optimizer_switch = 'condition_pushdown_for_derived=off'");
        }
    }

    /** Property names that have stay payments, limited to the owner's bookings when set. */
    public function properties(?int $ownerId)
    {
        $this->avoidMariaDbCrash();

        return DB::query()->fromSub($this->tour(), 't')
            ->when($ownerId !== null, fn ($q) => $q->where('t.owner_id', $ownerId))
            ->whereNull('t.deleted_at')
            ->whereNotNull('t.property')
            ->distinct()
            ->orderBy('t.property')
            ->pluck('t.property');
    }

    public function totals(Builder $filtered): object
    {
        return (clone $filtered)->selectRaw("
            COUNT(*) AS n,
            COALESCE(SUM(CASE WHEN t.direction = 'in'  THEN t.amount END), 0) AS total_in,
            COALESCE(SUM(CASE WHEN t.direction = 'out' THEN t.amount END), 0) AS total_out,
            COALESCE(SUM(CASE WHEN t.direction = 'in' AND t.method = 'cash' THEN t.amount END), 0) AS cash_in,
            COALESCE(SUM(CASE WHEN t.account_id IS NULL THEN t.amount END), 0) AS unassigned
        ")->first();
    }

    public function paginate(Builder $filtered, array $f)
    {
        return (clone $filtered)
            ->leftJoin('admins', 'admins.id', '=', 't.received_by')
            ->leftJoin('payment_accounts', 'payment_accounts.id', '=', 't.account_id')
            ->select('t.*', 'admins.name as received_by_name', 'payment_accounts.account_name')
            ->orderBy('t.' . self::SORTS[$f['sort']], $f['dir'])
            // Tie-breakers keep the order stable, so rows never repeat across pages.
            ->orderBy('t.source')
            ->orderBy('t.source_id', $f['dir'])
            ->paginate($f['per_page']);
    }

    private function search(Builder $q, string $term): void
    {
        // "TR-12" style transaction ID looks up that single row
        if (preg_match('/^(TR|CB|BT|VN)-(\d+)$/i', $term, $m)) {
            $sources = array_keys(self::PREFIXES, strtoupper($m[1]), true);
            $q->whereIn('t.source', $sources)->where('t.source_id', (int) $m[2]);
            return;
        }

        $like = $this->like($term);
        $q->where(function ($w) use ($like) {
            foreach (['party_name', 'party_phone', 'booking_no', 'reference_no', 'notes', 'property'] as $col) {
                $w->orWhere('t.' . $col, 'like', $like);
            }
        });
    }

    private function like(string $term): string
    {
        return '%' . addcslashes($term, '\\%_') . '%';
    }

    /**
     * booking_payments covers stays and tours. They are told apart by the service
     * type of the booking's first item, the same item the booking page checks.
     * A booking with no service type is a stay if the Direct Booking form made it
     * (only the Stay/Hotel form posts there), otherwise "other".
     *
     * The property is the chosen template's name, or the name typed by hand.
     */
    private function tour(): Builder
    {
        $type = "LOWER(COALESCE(tt.name, it.name, ''))";
        $isTour = "({$type} LIKE '%tour%' OR {$type} LIKE '%package%')";
        $isStay = "({$type} LIKE '%stay%' OR {$type} LIKE '%hotel%'
            OR ({$type} = '' AND qt.notes = 'Auto-created via Direct Booking'))";

        return DB::table('booking_payments as p')
            ->leftJoin('bookings as b', 'b.id', '=', 'p.booking_id')
            ->leftJoin('leads as l', 'l.id', '=', 'b.lead_id')
            ->leftJoin('quotations as qt', 'qt.id', '=', 'b.quotation_id')
            ->leftJoin('quotation_items as i', 'i.id', '=',
                DB::raw('(SELECT MIN(id) FROM quotation_items WHERE quotation_id = b.quotation_id)'))
            ->leftJoin('service_templates as st', 'st.id', '=', 'i.service_template_id')
            ->leftJoin('service_types as tt', 'tt.id', '=', 'st.service_type_id')
            ->leftJoin('service_types as it', 'it.id', '=', 'i.service_type_id')
            ->selectRaw("
                CASE
                    WHEN {$isTour} THEN 'tour'
                    WHEN {$isStay} THEN 'stay'
                    ELSE 'other'
                END AS source, p.id AS source_id, 'in' AS direction,
                p.payment_date AS paid_on, p.payment_time AS paid_time, p.amount AS amount,
                p.payment_method AS method, p.payment_account_id AS account_id,
                p.reference_number AS reference_no, b.id AS booking_key, b.booking_number AS booking_no,
                l.guest_name AS party_name, l.contact AS party_phone, b.booking_status AS booking_status,
                p.received_by AS received_by, p.cash_receiver_name AS cash_receiver, p.notes AS notes,
                b.created_by AS owner_id, p.deleted_at AS deleted_at, b.deleted_at AS booking_deleted_at,
                CASE WHEN {$isStay} AND NOT {$isTour}
                    THEN NULLIF(TRIM(COALESCE(st.name, i.custom_name)), '') END AS property
            ");
    }

    private function cab(): Builder
    {
        return DB::table('cab_booking_payments as p')
            ->leftJoin('cab_bookings as b', 'b.id', '=', 'p.cab_booking_id')
            ->selectRaw("
                'cab', p.id, 'in',
                p.payment_date, NULL, p.amount,
                p.payment_method, p.payment_account_id,
                NULL, b.id, b.booking_number,
                b.customer_name, b.customer_phone, b.booking_status,
                p.received_by, p.cash_receiver_name, p.notes,
                b.created_by, NULL, b.deleted_at,
                NULL
            ");
    }

    /**
     * Boat payments carry no date, account or method columns of their own: the date
     * is the entry date, and account and fallback method come from the booking.
     */
    private function boat(): Builder
    {
        $json = fn (string $key) => "CASE WHEN JSON_VALID(p.payment_details)
            THEN NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(p.payment_details, '$.{$key}')), 'null'), '') END";

        return DB::table('boat_booking_payments as p')
            ->leftJoin('boat_bookings as b', 'b.id', '=', 'p.boat_booking_id')
            ->selectRaw("
                'boat', p.id, 'in',
                DATE(p.created_at), TIME(p.created_at), p.amount,
                COALESCE({$json('payment_mode')}, NULLIF(b.payment_method, ''), 'unknown'), b.payment_account_id,
                {$json('transaction_id')}, b.booking_id, b.booking_id,
                b.name, b.phone, b.booking_status,
                NULL, NULL, {$json('notes')},
                b.created_by, p.deleted_at, b.deleted_at,
                NULL
            ");
    }

    private function vendor(): Builder
    {
        return DB::table('vendor_payments as p')
            ->leftJoin('service_providers as s', 's.id', '=', 'p.service_provider_id')
            ->selectRaw("
                'vendor', p.id, 'out',
                p.payment_date, p.payment_time, p.amount,
                p.payment_method, p.payment_account_id,
                p.reference_number, NULL, NULL,
                s.name, s.contact_number, NULL,
                p.recorded_by, NULL, p.notes,
                NULL, NULL, NULL,
                NULL
            ");
    }
}
