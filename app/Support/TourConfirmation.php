<?php

namespace App\Support;

use App\Models\Booking;
use Carbon\Carbon;

/**
 * Builds everything the tour confirmation document shows (screen page and PDF),
 * so both always print the same thing. Display only: nothing is written back.
 */
class TourConfirmation
{
    private const CITIES = ['Varanasi', 'Ayodhya', 'Prayagraj', 'Bodhgaya', 'Gaya', 'Chitrakoot', 'Vindhyachal', 'Lucknow', 'Naimisharanya', 'Chhapaiya', 'Mirzapur', 'Kushinagar'];

    public static function build(Booking $booking): array
    {
        $lead  = $booking->lead;
        $brand = invoiceBrand($lead?->leadSource?->name);

        $raw  = $booking->quotation?->notes ?? $lead?->notes ?? '';
        $json = ($raw && substr(trim($raw), 0, 1) === '{') ? (json_decode($raw, true) ?? []) : [];

        $start = self::date($lead?->booking_start_date);
        $end   = self::date($lead?->booking_end_date);
        if ($start && $end && $end->lt($start)) {
            $end = null; // reversed dates (see vk:data-check): show the start date only
        }

        $hotels = self::hotels($json);
        if (!$end && $hotels) {
            $end = self::date(end($hotels)['checkout_raw'] ?? null);
        }

        $itin = self::parseItinerary((string) ($lead?->plan_detail ?? ''), $start);

        // Days / nights from the trip dates; fall back to the itinerary length.
        $nights = ($start && $end && $end->gte($start)) ? $start->diffInDays($end) : null;
        if ($nights === null && $itin['days']) {
            $nights = max(0, count($itin['days']) - 1);
        }
        $duration = $nights === null ? null
            : ($nights === 0 ? '1 Day' : ($nights + 1) . ' Days / ' . $nights . ' ' . ($nights === 1 ? 'Night' : 'Nights'));

        $dateRange = $start
            ? ($end && !$end->isSameDay($start) ? $start->format('d F Y') . ' – ' . $end->format('d F Y') : $start->format('d F Y'))
            : null;
        $dateRangeShort = $start
            ? ($end && !$end->isSameDay($start) ? $start->format('d M Y') . ' – ' . $end->format('d M Y') : $start->format('d M Y'))
            : null;

        $title = trim((string) ($json['conf_title'] ?? ''))
            ?: $itin['title']
            ?: self::titleFromLine((string) ($json['package_name'] ?? ''))
            ?: self::titleFromCities($hotels, strip_tags(str_replace('<', ' <', (string) ($lead?->plan_detail ?? ''))));

        // Money: total_amount is stored net of discount.
        $paid = (float) ($booking->paid_amount ?? $booking->payments_sum_amount ?? 0);
        $net  = (float) $booking->total_amount;
        $disc = (float) ($booking->discount_amount ?? 0);

        $boat  = self::boat($json['boat'] ?? null);
        $cab   = self::cab($json['cab'] ?? null);
        $guide = self::guide($json['guide'] ?? null);

        $inclusions = array_values(array_filter(array_map(
            fn ($s) => self::clean($s),
            explode(',', (string) ($json['inclusions'] ?? ''))
        )));
        if (!$inclusions && preg_match('/Incl:\s*(.+?)(\s*\||$)/iu', (string) $lead?->short_plan, $m)) {
            $inclusions = array_values(array_filter(array_map(fn ($s) => self::clean($s), explode(',', $m[1]))));
        }

        return [
            'brand'      => $brand['name'],
            'logo'       => self::logo($brand['logo'] ?? null),
            'phones'     => '7080109917 | 7080109918 | 7080109919',
            'email'      => websiteSetupValue('email') ?: 'info@visitkashi.in',
            'address'    => websiteSetupValue('address') ?: 'Varanasi, Uttar Pradesh, India',
            'number'     => $booking->booking_number,
            'booked_on'  => $booking->booking_date ? Carbon::parse($booking->booking_date)->format('d M Y') : null,
            'title'      => $title,
            'duration'   => $duration,
            'date_range' => $dateRange,
            'guest'      => [
                'name'   => $lead?->guest_name ?: '—',
                'phone'  => self::phone($lead?->contact),
                'email'  => $lead?->email,
                'guests' => self::guests($lead, $json),
                'dates'  => $dateRangeShort,
            ],
            'hotels'     => $hotels,
            'boat'       => $boat,
            'cab'        => $cab,
            'guide'      => $guide,
            'itinerary'  => $itin,
            'plan_html'  => $itin['days'] ? null : self::stripEmoji(safe_html((string) ($lead?->plan_detail ?? ''))),
            'inclusions' => array_values(array_filter(array_merge($inclusions, [trim((string) ($json['conf_included'] ?? ''))]))),
            'money'      => [
                'gross' => $net + $disc,
                'disc'  => $disc,
                'net'   => $net,
                'paid'  => $paid,
                'due'   => max(0, $net - $paid),
            ],
        ];
    }

    /* ───────────────────────────── Itinerary ───────────────────────────── */

    /**
     * Turns the free-text itinerary into
     *   ['title' => ?string, 'overview' => [lines], 'days' => [[n, date, title, items]], 'extra' => [lines]].
     * 'days' is empty when the text does not follow a "Day 1 … Day 2 …" pattern;
     * the document then prints the original text instead.
     */
    public static function parseItinerary(string $html, ?Carbon $start = null): array
    {
        $out = ['title' => null, 'overview' => [], 'days' => [], 'extra' => []];
        if (trim(strip_tags($html)) === '') {
            return $out;
        }

        $text  = preg_replace('~<br\s*/?>|</p>|</li>|</div>|</h\d>|</tr>~i', "\n", $html);
        $text  = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        foreach (preg_split("/\r?\n/", $text) as $ln) {
            $ln = trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $ln)));
            if ($ln === '') continue;
            if (preg_match('/^[\-━─_=~.·•*\s]{3,}$/u', $ln)) { $lines[] = '---'; continue; }
            // "Evening: • Boat ride • Ganga Aarti" → separate lines, so they can be joined properly below.
            foreach (preg_split('/\s+[•●▪◦]\s+/u', $ln) as $part) {
                $part = self::clean($part);
                if ($part !== '') $lines[] = $part;
            }
        }

        $dayRe = '/^Day\s*0?(\d{1,2})\b\s*[:\-–—|.)]*\s*(.*)$/iu';
        $dayCount = 0;
        foreach ($lines as $ln) if (preg_match($dayRe, $ln)) $dayCount++;
        if ($dayCount < 2) {
            // Not a day-wise plan: its first line is usually a property or cab name, not a trip title.
            return $out;
        }

        $pre = []; $days = []; $extra = []; $inExtra = false; $cur = null;
        foreach ($lines as $ln) {
            if (preg_match($dayRe, $ln, $m)) {
                if ($cur) $days[] = $cur;
                $cur = self::dayHeader((int) $m[1], $m[2], $start);
                $inExtra = false;
                continue;
            }
            if ($cur === null) { $pre[] = $ln; continue; }
            // After the last day, a separator or an "Inclusions:"-style heading starts the extra notes.
            if ($ln === '---') { $inExtra = true; continue; }
            if (preg_match('/^(inclusions?|exclusions?|package (inclusions?|includes)|notes?|important|terms|stay details|hotel details|cab details|vehicle details|boat details|payment|price|cost)\b.*:?$/iu', $ln) && mb_strlen($ln) <= 40) {
                $inExtra = true;
                $ln = rtrim($ln, ' :') . ':'; // shown as a sub-heading
            }
            if ($inExtra) { $extra[] = $ln; } else { $cur['items'][] = $ln; }
        }
        if ($cur) $days[] = $cur;

        // The extra notes only make sense after the last day.
        foreach ($days as $i => $d) {
            $days[$i]['items'] = self::joinLists(self::dropPriceLines($d['items']));
        }

        // Title = first intro line that reads like one; other intro lines that repeat
        // guest / date / price facts are dropped (the document shows those already).
        $overview = [];
        $first = true;
        foreach ($pre as $ln) {
            if ($ln === '---') continue;
            if ($first) {
                if ($t = self::titleFromLine($ln)) { $out['title'] = $t; $first = false; continue; }
                // A bare "TOUR ITINERARY" heading: the real title is usually the next line.
                $first = (bool) preg_match('/^(tour|travel)?\s*(itinerary|plan|programme|schedule)$/iu', $ln);
                if ($first) continue;
            }
            if (preg_match('/^(suggested\s+)?(tour\s+)?(plan|itinerary|programme|schedule)$/iu', $ln)) continue;
            if (self::isDuplicateFact($ln)) continue;
            $overview[] = $ln;
        }

        $out['overview'] = self::joinLists($overview);
        $out['days']     = $days;
        $out['extra']    = self::joinLists(self::dropPriceLines($extra));
        return $out;
    }

    private static function dayHeader(int $n, string $rest, ?Carbon $start): array
    {
        $rest  = trim($rest, " \t*:-–—|.");
        $date  = null;
        $title = '';
        $item  = null;

        $rest  = preg_replace('/^(mon|tues|wednes|thurs|fri|satur|sun)day\s*,?\s*/iu', '', $rest);
        $months = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';
        if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?[\s\-]+(' . $months . ')\.?,?(?:\s+(\d{4}))?\b\s*(.*)$/iu', $rest, $m)) {
            $date = self::dayDate((int) $m[1], $m[2], $m[3] ?? null, $start);
            $rest = $m[4];
            // "30 Dec (Saturday) | Arrival" → drop the weekday
            $rest = preg_replace('/^\s*[(,]?\s*(mon|tues|wednes|thurs|fri|satur|sun)day\s*\)?/iu', '', $rest);
        }
        $rest = trim($rest, " \t*:-–—|()");
        if ($rest !== '') {
            // A long sentence after the date is the first activity, not a heading.
            if (mb_strlen($rest) > 60 || preg_match('/\.$/', $rest)) { $item = $rest; } else { $title = $rest; }
        }
        if (!$date && $start) {
            $date = $start->copy()->addDays($n - 1);
        }

        return ['n' => $n, 'date' => $date ? $date->format('d F Y') : null, 'title' => $title, 'items' => $item ? [$item] : []];
    }

    /** "30 December" without a year: take the trip's year, or the next one for dates that roll over New Year. */
    private static function dayDate(int $d, string $mon, ?string $year, ?Carbon $start): ?Carbon
    {
        try {
            $y = $year ? (int) $year : ($start ? $start->year : (int) date('Y'));
            $dt = Carbon::createFromFormat('!j M Y', $d . ' ' . ucfirst(strtolower(substr($mon, 0, 3))) . ' ' . $y);
            if (!$year && $start && $dt->lt($start->copy()->subDays(31))) {
                $dt->addYear();
            }
            return $dt;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * "Proceed for local sightseeing:" followed by short lines (temple names…) becomes
     * one bullet: "Proceed for local sightseeing: A, B, C and D."
     */
    private static function joinLists(array $items): array
    {
        $out = [];
        for ($i = 0, $c = count($items); $i < $c; $i++) {
            $ln = $items[$i];
            $isLabel = self::isLabel($ln) && $i + 1 < $c && self::isListPart($items[$i + 1]);
            if (preg_match('/:$/u', $ln) || $isLabel) {
                if ($isLabel) $ln .= ':';
                $parts = [];
                // After a written "…:" a city name is one of the places; after a bare heading it starts the next group.
                while ($i + 1 < $c && self::isListPart($items[$i + 1], $isLabel)) {
                    $parts[] = rtrim($items[++$i], ' .,;');
                }
                if ($parts) {
                    $last = array_pop($parts);
                    $ln  .= ' ' . ($parts ? implode(', ', $parts) . ' and ' . $last : $last) . '.';
                }
            }
            $out[] = $ln;
        }
        return $out;
    }

    /** "Afternoon Sightseeing", "Varanasi Temple Darshan" or a lone city name, used as a heading for the places under it. */
    private static function isLabel(string $ln, bool $cities = true): bool
    {
        if (mb_strlen($ln) > 40 || preg_match('/[.:]$/u', $ln)) return false;
        return (bool) preg_match('/\b(sightseeing|darshan|excursion|city tour|local tour)$/iu', $ln)
            || ($cities && in_array(mb_convert_case($ln, MB_CASE_TITLE), self::CITIES, true));
    }

    private static function isListPart(string $ln, bool $citiesStop = false): bool
    {
        // "10:00 AM" is fine; "Evening: …" or "Sightseeing:" starts a new item.
        return mb_strlen($ln) <= 45 && !preg_match('/[.:]$/u', $ln)
            && !self::isLabel($ln, $citiesStop)
            && !preg_match('/^(overnight|night stay|return|drop|pick\s*up|transfer|check[\s-]?(in|out)|drive|after|proceed|visit|depart|arriv|then|later|free time|rest)\b/iu', $ln) && !preg_match('/:\s/u', $ln) && $ln !== '---';
    }

    /** Package prices inside the itinerary text can be out of date; the payment section is the source of truth. */
    private static function dropPriceLines(array $items): array
    {
        return array_values(array_filter($items, fn ($ln) => $ln !== '---'
            && !preg_match('/\b(total|package|booking|tour)\s*(cost|price|amount)\b|^(cost|price|amount)\b/iu', $ln)));
    }

    private static function isDuplicateFact(string $ln): bool
    {
        return (bool) preg_match('/^(guest\s*name|name|mobile|phone|contact|whats\s*app|email|travel\s*dates?|booking\s*dates?|booking\s*date|dates?|arrival(\s*date)?|departure(\s*date)?|duration|guests?|total\s*guests|pax|persons?|no\.?\s*of|enquiry\s*for|package\s*cost|total\s*(booking\s*)?cost|price|cost)\b'
            . '|^\d+\s*(adults?|persons?|pax|guests?)\b'
            . '|^\d{1,2}(st|nd|rd|th)?\s+\w+\s+\d{4}\s*[–\-]\s*\d/iu', $ln);
    }

    private static function titleFromLine(string $ln): ?string
    {
        $dur = '\d+\s*(Nights?|Days?|N|D)\s*[\/,&]?\s*\d+\s*(Days?|Nights?|D|N)\b';
        $ln  = trim(preg_replace('/\s*[–\-|(]*\s*' . $dur . '\s*\)?\s*/iu', ' ', $ln), " \t*:-–—|");
        $ln  = trim(preg_replace('/\s+/u', ' ', $ln));
        $ln  = trim(preg_replace('/^(plan|package|tour|trip)\s+(in|of|for|to)\s+/iu', '', $ln), " \t()");
        // Generic headings say nothing about the trip.
        if (preg_match('/\b(details|quotation|confirmation|booking|enquiry|invoice)\b/iu', $ln)
            || preg_match('/^(tour|travel)?\s*(itinerary|plan|package|programme|program|schedule)?$/iu', $ln)) {
            return null;
        }
        if ($ln === '' || mb_strlen($ln) > 70 || strpos($ln, ':') !== false || preg_match('/^(day\s*\d|guest|mobile|travel|booking|arrival|departure)\b/iu', $ln)
            || !preg_match('/\p{L}{3,}/u', $ln) || preg_match('/\d{1,2}\s+\p{L}+\s+\d{4}/u', $ln)) {
            return null;
        }
        // "VARANASI & AYODHYA" → "Varanasi & Ayodhya" (the document prints it in capitals anyway; the page footer does not).
        if (mb_strtoupper($ln) === $ln) {
            $ln = mb_convert_case(mb_strtolower($ln), MB_CASE_TITLE);
        }
        if (!preg_match('/\b(tour|package|plan|itinerary|trip|yatra|darshan|holiday|journey)\b/iu', $ln)) {
            $ln .= ' Tour Package';
        }
        return $ln;
    }

    private static function titleFromCities(array $hotels, string $text): string
    {
        // Destinations in the order the itinerary first mentions them; hotel cities if it names none.
        $known = self::CITIES;
        $found = [];
        foreach ($known as $c) {
            if (preg_match('/\b' . $c . '\b/iu', $text, $m, PREG_OFFSET_CAPTURE)) $found[$c] = $m[0][1];
        }
        if (isset($found['Bodhgaya'])) unset($found['Gaya']);
        asort($found);
        $cities = array_keys($found);
        if (!$cities) {
            $cities = array_values(array_unique(array_filter(array_map(fn ($h) => ucwords(strtolower(trim($h['city'] ?? ''))), $hotels))));
        }
        if (!$cities) return 'Tour Package';
        $last = array_pop($cities);
        return ($cities ? implode(', ', $cities) . ' & ' : '') . $last . ' Tour Package';
    }

    /* ───────────────────────────── Services ───────────────────────────── */

    private static function hotels(array $json): array
    {
        $list = [];
        if (!empty($json['hotels']) && is_array($json['hotels'])) {
            $list = $json['hotels'];
        } elseif (!empty($json['hotel']) && is_array($json['hotel'])) {
            $list = [$json['hotel']];
        }
        $out = [];
        foreach ($list as $h) {
            $name = trim($h['name'] ?? $h['hotel_name'] ?? '');
            if ($name === '') continue;
            $ci = self::date($h['checkin'] ?? $h['hotel_checkin'] ?? null);
            $co = self::date($h['checkout'] ?? $h['hotel_checkout'] ?? null);
            $nights = $h['nights'] ?? $h['hotel_nights'] ?? (($ci && $co) ? $ci->diffInDays($co) : null);
            $room = trim(implode(' – ', array_filter([trim($h['room_type'] ?? ''), trim($h['flat_name'] ?? '')])));
            $out[] = [
                'name'         => $name,
                'city'         => trim($h['city'] ?? ''),
                'room'         => $room,
                'rooms'        => trim((string) ($h['rooms'] ?? '')),
                'checkin'      => $ci?->format('d F Y'),
                'checkout'     => $co?->format('d F Y'),
                'checkout_raw' => $co?->toDateString(),
                'nights'       => (int) $nights > 0 ? str_pad((string) (int) $nights, 2, '0', STR_PAD_LEFT) . ' ' . ((int) $nights === 1 ? 'Night' : 'Nights') : null,
            ];
        }
        return $out;
    }

    private static function boat($b): ?array
    {
        if (!is_array($b) || (empty($b['boat_type']) && empty($b['boat_ride']))) return null;
        $d = self::date($b['boat_date'] ?? null);
        $t = !empty($b['boat_time']) ? date('h:i A', strtotime($b['boat_time'])) : null;
        return array_filter([
            'Boat Type'      => $b['boat_type'] ?? null,
            'Ride'           => $b['boat_ride'] ?? null,
            'Date & Time'    => trim(($d?->format('d F Y') ?? '') . ($d && $t ? ' · ' : '') . ($t ?? '')) ?: null,
            'Seating'        => $b['boat_seating'] ?? null,
            'Pickup & Drop'  => $b['boat_ghat'] ?? null,
            'Coverage'       => $b['boat_coverage'] ?? null,
        ], fn ($v) => $v !== null && trim((string) $v) !== '');
    }

    private static function cab($c): ?array
    {
        if (!is_array($c) || (empty($c['cab_type']) && empty($c['cab_route']))) return null;
        $from = self::date($c['cab_from'] ?? null);
        $to   = self::date($c['cab_to'] ?? null);
        return array_filter([
            'Vehicle'     => $c['cab_type'] ?? null,
            'Route'       => $c['cab_route'] ?? null,
            'From'        => $from?->format('d F Y'),
            'To'          => $to?->format('d F Y'),
            'Pickup Time' => !empty($c['pickup_time']) ? date('h:i A', strtotime($c['pickup_time'])) : null,
            'Driver'      => $c['driver_name'] ?? null,
        ], fn ($v) => $v !== null && trim((string) $v) !== '');
    }

    private static function guide($g): ?array
    {
        if (!is_array($g) || empty($g['guide_name'])) return null;
        $from = self::date($g['guide_from'] ?? null);
        $to   = self::date($g['guide_to'] ?? null);
        return array_filter([
            'Guide'    => $g['guide_name'],
            'Language' => $g['guide_lang'] ?? null,
            'From'     => $from?->format('d F Y'),
            'To'       => $to?->format('d F Y'),
        ], fn ($v) => $v !== null && trim((string) $v) !== '');
    }

    /* ───────────────────────────── Small helpers ───────────────────────────── */

    private static function guests($lead, array $json = []): ?string
    {
        $sp = (string) ($lead?->short_plan ?? '');
        if (!empty($json['adults'])) {
            $sp = (int) $json['adults'] . ' Adults' . (!empty($json['children']) ? ', ' . (int) $json['children'] . ' Children' : '');
        }
        $a = preg_match('/(\d+)\s*Adults?\b/iu', $sp, $m) ? (int) $m[1] : (preg_match('/Adults?\s*:\s*(\d+)/iu', $sp, $m) ? (int) $m[1] : null);
        $c = preg_match('/(\d+)\s*(Children|Child|Kids?)\b/iu', $sp, $m) ? (int) $m[1] : (preg_match('/(Children|Child|Kids?)\s*:\s*(\d+)/iu', $sp, $m) ? (int) $m[2] : null);
        $pad = fn ($n) => str_pad((string) $n, 2, '0', STR_PAD_LEFT);
        if ($a) {
            return $pad($a) . ' ' . ($a === 1 ? 'Adult' : 'Adults') . ($c ? ', ' . $pad($c) . ' ' . ($c === 1 ? 'Child' : 'Children') : '');
        }
        $pax = (int) ($lead?->pax ?? 0);
        return $pax ? $pad($pax) . ' ' . ($pax === 1 ? 'Guest' : 'Guests') : null;
    }

    /** "+1 (479) 715-2591" stays as it is; "9876543210" becomes "+91 98765 43210". */
    private static function phone(?string $p): string
    {
        $p = trim((string) $p);
        if ($p === '') return '—';
        if ($p[0] === '+') return $p;
        $d = preg_replace('/\D/', '', $p);
        if (strlen($d) === 12 && str_starts_with($d, '91')) $d = substr($d, 2);
        return strlen($d) === 10 ? '+91 ' . substr($d, 0, 5) . ' ' . substr($d, 5) : $p;
    }

    private static function logo(?string $file): ?string
    {
        $file = $file ?: websiteSetupValue('logo');
        if (!$file) return null;
        $path = public_path('backend/admin/website_setup/' . $file);
        return file_exists($path) ? $file : null;
    }

    private static function date($v): ?Carbon
    {
        if (empty($v)) return null;
        try { return Carbon::parse($v)->startOfDay(); } catch (\Throwable $e) { return null; }
    }

    /** Emoji print as empty boxes in the PDF, and WhatsApp-style *bold* markers are noise. */
    public static function stripEmoji(string $s): string
    {
        return preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}\x{20E3}\x{25A0}-\x{25FF}\x{2190}-\x{21FF}\x{10000}-\x{1EFFF}]/u', '', $s);
    }

    private static function clean(string $s): string
    {
        $s = self::stripEmoji($s);
        $s = str_replace('*', '', $s);
        // Leading bullets / dashes / arrows, but keep numbers and brackets ("08:00 AM …", "(Optional) …").
        $s = preg_replace('/^[^\p{L}\p{N}(₹"\']+/u', '', $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }
}
