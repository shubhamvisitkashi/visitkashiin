<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lists records that break the booking rules the admin forms now enforce
 * (payments above the total, end date before start, invalid phone numbers…).
 * Read-only: which value is wrong (the total or a payment, the start or the end)
 * needs a person to decide, so each row links to the page where it can be fixed.
 *
 *   php artisan vk:data-check
 */
class DataCheck extends Command
{
    protected $signature = 'vk:data-check';

    protected $description = 'List bookings, leads and cabs with inconsistent amounts, dates or phone numbers (read-only)';

    // Same rule as the admin forms: 10–15 digits, optional +, spaces, dashes or brackets.
    private const PHONE_SQL = "NOT REGEXP '^\\\\+?([ ()-]*[0-9]){10,15}[ ()-]*$'";

    public function handle(): int
    {
        $base   = rtrim(config('app.url'), '/') . '/admin';
        $issues = 0;

        $issues += $this->section(
            'Bookings paid more than their total (negative balance)',
            ['Booking', 'Total', 'Payments', 'Over by', 'Fix at'],
            DB::select("
                SELECT * FROM (SELECT b.id, b.booking_number, b.total_amount,
                       COALESCE((SELECT SUM(p.amount) FROM booking_payments p WHERE p.booking_id = b.id AND p.deleted_at IS NULL), 0) AS paid
                FROM bookings b
                WHERE b.deleted_at IS NULL
                ) t
                WHERE paid > t.total_amount + 0.5
                ORDER BY t.id"),
            fn ($r) => [$r->booking_number, $this->inr($r->total_amount), $this->inr($r->paid), $this->inr($r->paid - $r->total_amount), "$base/bookings/{$r->id}"],
            'Either the booking total is too low or a payment was entered twice / with a typo.'
        );

        $issues += $this->section(
            'Bookings whose stored "paid" does not match their payment records',
            ['Booking', 'Stored paid', 'Sum of payments', 'Fix at'],
            DB::select("
                SELECT * FROM (SELECT b.id, b.booking_number, b.paid_amount,
                       COALESCE((SELECT SUM(p.amount) FROM booking_payments p WHERE p.booking_id = b.id AND p.deleted_at IS NULL), 0) AS paid
                FROM bookings b
                WHERE b.deleted_at IS NULL
                ) t
                WHERE ABS(paid - t.paid_amount) > 0.5
                ORDER BY t.id"),
            fn ($r) => [$r->booking_number, $this->inr($r->paid_amount), $this->inr($r->paid), "$base/bookings/{$r->id}"],
            'Saving any payment on the booking re-calculates the stored figure.'
        );

        $issues += $this->section(
            'Trips that end before they start (enquiry / booking dates)',
            ['Guest', 'Start', 'End', 'Booking', 'Fix at'],
            DB::select("
                SELECT l.id, l.guest_name, l.booking_start_date, l.booking_end_date,
                       (SELECT b.id FROM bookings b WHERE b.lead_id = l.id AND b.deleted_at IS NULL LIMIT 1) AS booking_id,
                       (SELECT b.booking_number FROM bookings b WHERE b.lead_id = l.id AND b.deleted_at IS NULL LIMIT 1) AS booking_number
                FROM leads l
                WHERE l.booking_end_date < l.booking_start_date
                ORDER BY l.id"),
            fn ($r) => [$r->guest_name, $r->booking_start_date, $r->booking_end_date, $r->booking_number ?: '—',
                        $r->booking_id ? "$base/bookings/{$r->booking_id}/edit" : "$base/lead/{$r->id}/edit"],
            'Usually a wrong month/year in one of the two dates.'
        );

        $issues += $this->section(
            'Cab bookings that return before pickup',
            ['Booking', 'Pickup', 'Return', 'Fix at'],
            DB::select("SELECT id, booking_number, pickup_date, return_date FROM cab_bookings WHERE return_date < pickup_date ORDER BY id"),
            fn ($r) => [$r->booking_number, $r->pickup_date, $r->return_date, "$base/cab-bookings/{$r->id}/edit"]
        );

        $issues += $this->section(
            'Cab bookings paid more than their total',
            ['Booking', 'Total', 'Payments', 'Fix at'],
            DB::select("
                SELECT * FROM (SELECT c.id, c.booking_number, c.total_amount,
                       COALESCE((SELECT SUM(p.amount) FROM cab_booking_payments p WHERE p.cab_booking_id = c.id), 0) AS paid
                FROM cab_bookings c
                ) t
                WHERE paid > t.total_amount + 0.5
                ORDER BY t.id"),
            fn ($r) => [$r->booking_number, $this->inr($r->total_amount), $this->inr($r->paid), "$base/cab-bookings/{$r->id}"]
        );

        $issues += $this->section(
            'Invalid phone numbers',
            ['Where', 'Name', 'Phone', 'Fix at'],
            array_merge(
                DB::select("SELECT 'Enquiry' AS src, id, guest_name AS name, contact AS phone FROM leads WHERE contact IS NOT NULL AND contact <> '' AND contact " . self::PHONE_SQL),
                DB::select("SELECT 'Cab' AS src, id, customer_name AS name, customer_phone AS phone FROM cab_bookings WHERE customer_phone " . self::PHONE_SQL),
                DB::select("SELECT 'Boat' AS src, id, name, phone FROM boat_bookings WHERE phone IS NOT NULL AND phone <> '' AND phone " . self::PHONE_SQL)
            ),
            fn ($r) => [$r->src, $r->name, $r->phone, $r->src === 'Enquiry' ? "$base/lead/{$r->id}/edit" : ($r->src === 'Cab' ? "$base/cab-bookings/{$r->id}/edit" : "$base/boat-booking/{$r->id}")]
        );

        $this->newLine();
        if ($issues === 0) {
            $this->info('No data problems found.');
            return self::SUCCESS;
        }
        $this->warn("$issues record(s) need attention. Nothing was changed.");
        return self::FAILURE;
    }

    private function section(string $title, array $headers, array $rows, callable $map, ?string $hint = null): int
    {
        $this->newLine();
        $this->line('<options=bold>' . $title . '</> (' . count($rows) . ')');
        if (!$rows) {
            $this->line('  <fg=green>none</>');
            return 0;
        }
        if ($hint) {
            $this->line('  <fg=gray>' . $hint . '</>');
        }
        $this->table($headers, array_map($map, $rows));
        return count($rows);
    }

    private function inr($n): string
    {
        return '₹' . number_format((float) $n);
    }
}
