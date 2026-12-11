{{--
  Tour booking confirmation document — shared by the screen page and the PDF.
  Expects: $doc (App\Support\TourConfirmation::build), $pdf (bool).
  Tables and plain CSS only: DomPDF has no flexbox / grid.
--}}
@php
  $tcdLogo = $doc['logo']
      ? ($pdf ? public_path('backend/admin/website_setup/' . $doc['logo']) : asset('backend/admin/website_setup/' . $doc['logo']))
      : null;
  $tcdMoney = $doc['money'];
  $tcdItin  = $doc['itinerary'];
  $tcdGuest = array_filter([
      'Guest Name'    => $doc['guest']['name'],
      'Mobile Number' => $doc['guest']['phone'],
      'Guests'        => $doc['guest']['guests'],
      'Travel Dates'  => $doc['guest']['dates'],
      'Email'         => $doc['guest']['email'],
  ], fn ($v) => $v !== null && $v !== '');
@endphp
<style>
.tcd { font-family: "DejaVu Sans", Arial, Helvetica, sans-serif; font-size: 10.5px; color: #1F2937; line-height: 1.5; }
.tcd * { box-sizing: border-box; }
.tcd-top { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
.tcd-top td { vertical-align: middle; padding: 0; }
.tcd-logo { height: 40px; width: auto; max-width: 190px; }
.tcd-brand { font-size: 15px; font-weight: bold; color: #1D3557; }
.tcd-badge { display: inline-block; background: #E7F5EE; color: #0F7A4A; border: 1px solid #B7E2CB; border-radius: 10px; padding: 2px 9px; font-size: 8.5px; font-weight: bold; letter-spacing: .6px; text-transform: uppercase; }
.tcd-ref { font-size: 10px; color: #475569; margin-top: 4px; }
.tcd-ref b { color: #1D3557; }

.tcd-title { font-size: 21px; font-weight: bold; color: #1D3557; text-align: center; text-transform: uppercase; letter-spacing: .4px; margin: 0 0 4px; line-height: 1.25; }
.tcd-sub { font-size: 11.5px; color: #1E7F86; text-align: center; text-transform: uppercase; letter-spacing: .3px; margin: 0; }
.tcd-rule { border: 0; border-top: 1.5px solid #D4A24C; margin: 12px 0 6px; height: 0; }

.tcd-h { font-size: 12.5px; font-weight: bold; color: #1D3557; text-transform: uppercase; letter-spacing: .3px; margin: 16px 0 7px; }
.tcd-cap { font-size: 9.5px; font-weight: bold; color: #1E7F86; text-transform: uppercase; letter-spacing: .4px; margin: 8px 0 4px 14px; }

.tcd-kv { width: 100%; border-collapse: collapse; margin: 0 0 4px 0; page-break-inside: avoid; }
.tcd-kv th, .tcd-kv td { border: 1px solid #D5E0E8; padding: 7px 10px; text-align: left; vertical-align: top; font-size: 10.5px; }
.tcd-kv th { background: #EAF1F5; color: #1D3557; font-weight: bold; width: 17%; }
.tcd-kv td { background: #F7FAFC; color: #1F2937; width: 33%; }

.tcd-day { page-break-inside: avoid; margin-bottom: 9px; }
.tcd-dayh { font-size: 11.5px; font-weight: bold; color: #1E7F86; text-transform: uppercase; letter-spacing: .2px; margin: 0 0 3px; }
.tcd-li { padding-left: 11px; text-indent: -9px; margin: 0 0 2px; font-size: 10.5px; color: #1F2937; }
.tcd-plain { font-size: 10.5px; color: #1F2937; }
.tcd-plain p { margin: 0 0 4px; }
.tcd-plain ul { margin: 2px 0 6px 16px; padding: 0; }
.tcd-plain h1, .tcd-plain h2, .tcd-plain h3 { font-size: 11.5px; font-weight: bold; color: #1E7F86; text-transform: uppercase; margin: 10px 0 3px; }
.tcd-plain h4, .tcd-plain h5, .tcd-plain h6 { font-size: 10.5px; font-weight: bold; color: #1D3557; margin: 6px 0 2px; }
.tcd-plain li { margin: 0 0 2px; }
.tcd-plain table { border-collapse: collapse; }
.tcd-plain td, .tcd-plain th { border: 1px solid #D5E0E8; padding: 3px 6px; }

.tcd-pay { width: 100%; border-collapse: collapse; page-break-inside: avoid; }
.tcd-pay th, .tcd-pay td { border: 1px solid #D5E0E8; background: #EEF5F7; padding: 9px 12px; }
.tcd-pay th { text-align: left; font-size: 10.5px; color: #1D3557; width: 50%; }
.tcd-pay td { text-align: right; font-size: 13px; font-weight: bold; color: #1D3557; }
.tcd-pay .tcd-due td, .tcd-pay .tcd-due th { color: #B42318; }
.tcd-pay .tcd-ok td { color: #0F7A4A; }
.tcd-incl { font-size: 10px; color: #334155; margin: 6px 0 0; }

.tcd-policy { page-break-inside: avoid; }
.tcd-small .tcd-li { font-size: 9.5px; color: #334155; }

.tcd-end { border-top: 1px solid #D4A24C; margin-top: 16px; padding-top: 12px; text-align: center; page-break-inside: avoid; }
.tcd-end .l1 { font-size: 12px; font-weight: bold; color: #1D3557; }
.tcd-end .l2 { font-size: 11px; font-weight: bold; color: #1D3557; margin-top: 2px; }
.tcd-end .l3 { font-size: 11px; font-weight: bold; color: #1D3557; margin-top: 2px; text-transform: uppercase; }
.tcd-end .l4 { font-size: 9px; color: #64748B; margin-top: 8px; }

.tcd-foot { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 8.5px; color: #64748B; border-top: 1px solid #E2E8F0; padding-top: 5px; }
.tcd-foot table { width: 100%; border-collapse: collapse; }
.tcd-pn:after { content: counter(page); }
</style>

@if($pdf)
{{-- Repeats on every PDF page (position:fixed in the bottom margin). --}}
<div class="tcd-foot" style="position: fixed; left: 0; right: 0; bottom: -28px;">
  <table><tr>
    <td>{{ $doc['brand'] }} | {{ $doc['title'] }}</td>
    <td style="text-align:right;">Page <span class="tcd-pn"></span></td>
  </tr></table>
</div>
@endif

<div class="tcd">

  {{-- Brand + booking reference --}}
  <table class="tcd-top">
    <tr>
      <td style="width:55%;">
        @if($tcdLogo)
          <img src="{{ $tcdLogo }}" alt="{{ $doc['brand'] }}" class="tcd-logo">
        @else
          <span class="tcd-brand">{{ $doc['brand'] }}</span>
        @endif
      </td>
      <td style="width:45%; text-align:right;">
        <span class="tcd-badge">&#10003; Booking Confirmed</span>
        <div class="tcd-ref">Booking No. <b>{{ $doc['number'] }}</b>@if($doc['booked_on']) &nbsp;·&nbsp; {{ $doc['booked_on'] }}@endif</div>
      </td>
    </tr>
  </table>

  {{-- Title --}}
  <div class="tcd-title">{{ $doc['title'] }}</div>
  @if($doc['duration'] || $doc['date_range'])
    <div class="tcd-sub">{{ implode(' | ', array_filter([$doc['duration'], $doc['date_range']])) }}</div>
  @endif
  <div class="tcd-rule"></div>

  {{-- Guest --}}
  <div class="tcd-h">Guest Details</div>
  @include('admin.bookings.partials.tcd-kv', ['kv' => $tcdGuest])

  {{-- Hotels --}}
  @if($doc['hotels'])
    <div class="tcd-h">Hotel Booking Details</div>
    @foreach($doc['hotels'] as $i => $h)
      @if(count($doc['hotels']) > 1)
        <div class="tcd-cap">Stay {{ $i + 1 }}{{ $h['city'] ? ' · ' . $h['city'] : '' }}</div>
      @endif
      @include('admin.bookings.partials.tcd-kv', ['kv' => array_filter([
          'Hotel'      => $h['name'],
          'Room'       => $h['room'] ?: null,
          'Check-in'   => $h['checkin'],
          'Check-out'  => $h['checkout'],
          'Total Stay' => $h['nights'],
          'Rooms'      => $h['rooms'] ?: null,
          'City'       => count($doc['hotels']) > 1 ? null : ($h['city'] ?: null),
      ])])
    @endforeach
  @endif

  {{-- Boat --}}
  @if($doc['boat'])
    <div class="tcd-h">Boat Ride Details</div>
    @include('admin.bookings.partials.tcd-kv', ['kv' => $doc['boat']])
  @endif

  {{-- Cab --}}
  @if($doc['cab'])
    <div class="tcd-h">Cab / Transport Details</div>
    @include('admin.bookings.partials.tcd-kv', ['kv' => $doc['cab']])
  @endif

  {{-- Guide --}}
  @if($doc['guide'])
    <div class="tcd-h">Guide Details</div>
    @include('admin.bookings.partials.tcd-kv', ['kv' => $doc['guide']])
  @endif

  {{-- Itinerary --}}
  @if($tcdItin['days'])
    <div class="tcd-h">Day-wise Tour Itinerary</div>
    @foreach($tcdItin['overview'] as $ln)
      <div class="tcd-li">&bull; {{ $ln }}</div>
    @endforeach
    @if($tcdItin['overview'])<div style="height:6px;"></div>@endif
    @foreach($tcdItin['days'] as $d)
      <div class="tcd-day">
        <div class="tcd-dayh">Day {{ $d['n'] }}{{ $d['date'] ? ' – ' . $d['date'] : '' }}{{ $d['title'] ? ' | ' . $d['title'] : '' }}</div>
        @foreach($d['items'] as $ln)
          <div class="tcd-li">&bull; {{ $ln }}</div>
        @endforeach
      </div>
    @endforeach
    @if($tcdItin['extra'])
      <div class="tcd-h">Additional Information</div>
      @foreach($tcdItin['extra'] as $ln)
        <div class="tcd-li">&bull; {{ $ln }}</div>
      @endforeach
    @endif
  @elseif(trim(strip_tags((string) $doc['plan_html'])) !== '')
    <div class="tcd-h">Tour Itinerary</div>
    <div class="tcd-plain">{!! $doc['plan_html'] !!}</div>
  @endif

  {{-- Payment --}}
  <div style="page-break-inside: avoid;">
    <div class="tcd-h">Booking &amp; Payment Details</div>
    <table class="tcd-pay">
      @if($tcdMoney['disc'] > 0)
        <tr><th>Package Amount</th><td>&#8377;{{ number_format($tcdMoney['gross']) }}/-</td></tr>
        <tr><th>Discount</th><td>&minus; &#8377;{{ number_format($tcdMoney['disc']) }}/-</td></tr>
      @endif
      <tr><th>Booking Amount</th><td>&#8377;{{ number_format($tcdMoney['net']) }}/-</td></tr>
      <tr><th>{{ $tcdMoney['due'] > 0 ? 'Advance Payment' : 'Amount Paid' }}</th><td>&#8377;{{ number_format($tcdMoney['paid']) }}/-</td></tr>
      @if($tcdMoney['due'] > 0)
        <tr class="tcd-due"><th>Due Payment</th><td>&#8377;{{ number_format($tcdMoney['due']) }}/-</td></tr>
      @else
        <tr class="tcd-ok"><th>Due Payment</th><td>Fully Paid</td></tr>
      @endif
    </table>
    @if($doc['inclusions'])
      <div class="tcd-incl"><b>Included:</b> {{ implode(', ', $doc['inclusions']) }}</div>
    @endif
  </div>

  {{-- Policy --}}
  <div class="tcd-policy tcd-small">
    <div class="tcd-h">Cancellation &amp; Refund Policy</div>
    <div class="tcd-li">&bull; Cancellations made <b>30 days or more</b> prior to the scheduled departure date are eligible for a <b>full refund</b>, subject to a processing fee of &#8377;500.</div>
    <div class="tcd-li">&bull; Cancellations made <b>15 to 29 days</b> prior to departure are eligible for a refund of <b>75%</b> of the total booking amount.</div>
    <div class="tcd-li">&bull; Cancellations made <b>7 to 14 days</b> prior to departure are eligible for a refund of <b>50%</b> of the total booking amount.</div>
    <div class="tcd-li">&bull; Cancellations made <b>3 to 6 days</b> prior to departure are eligible for a refund of <b>25%</b> of the total booking amount.</div>
    <div class="tcd-li">&bull; Cancellations made <b>within 48 hours</b> of departure, or in the event of a no-show, are <b>non-refundable</b>.</div>
    <div class="tcd-li">&bull; Approved refunds will be processed within <b>7 to 10 working days</b> to the original mode of payment.</div>
    <div class="tcd-li">&bull; In the event of natural calamities, strikes or Government orders affecting travel, a <b>full credit note</b> will be issued for future travel.</div>
    <div class="tcd-li">&bull; A <b>one-time change</b> of travel date (rescheduling) is permitted free of charge, provided the request is received at least <b>7 days</b> prior to departure.</div>
  </div>

  <div class="tcd-policy tcd-small">
    <div class="tcd-h">Important Information</div>
    <div class="tcd-li">&bull; All guests are required to carry a valid government-issued photo identification document throughout the journey.</div>
    <div class="tcd-li">&bull; All bookings are subject to availability and shall stand confirmed only upon receipt of payment.</div>
    <div class="tcd-li">&bull; For any modifications or assistance, please contact us at <b>{{ $doc['phones'] }}</b>.</div>
    <div class="tcd-li">&bull; This is a computer-generated confirmation and does not require a signature.</div>
  </div>

  {{-- Sign-off --}}
  <div class="tcd-end">
    <div class="l1">Thank You for Choosing {{ $doc['brand'] }}!</div>
    <div class="l2">Har Har Mahadev!</div>
    <div class="l3">{{ $doc['brand'] }} Team</div>
    <div class="l4">{{ $doc['address'] }} &nbsp;·&nbsp; {{ $doc['phones'] }} &nbsp;·&nbsp; {{ $doc['email'] }}</div>
  </div>

</div>
