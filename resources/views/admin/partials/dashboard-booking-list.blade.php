{{--
  Dashboard booking list card (Today / Ongoing / Upcoming).
  @param Collection $items  timeline rows built in DashboardController@index
  @param string     $mode   today | ongoing | upcoming
  @param string     $title, $hint, $empty
--}}
@php
  $today  = \Carbon\Carbon::today();
  $counts = $items->groupBy('type')->map->count();
  $chip   = ['Stay' => ['🏨','#EEF2FF','#3730A3'], 'Package' => ['📦','#EDE9FE','#5B21B6'],
             'Cab'  => ['🚗','#FEF3C7','#92400E'], 'Boat'    => ['⛵','#E0F2FE','#0C4A6E']];
@endphp
<div class="chart-card dk-bk-card" style="margin-bottom:0;">
  <div class="chart-head">
    <div>
      <div class="chart-title">{{ $title }} <span class="dk-bk-count">{{ $items->count() }}</span></div>
      <div style="font-size:.68rem;color:var(--muted);margin-top:2px;">{{ $hint }}</div>
    </div>
    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;justify-content:flex-end;">
      @foreach($chip as $type => [$ic, $bg, $fg])
        @if($counts->get($type))
          <span style="font-size:.63rem;font-weight:700;padding:2px 7px;border-radius:20px;background:{{ $bg }};color:{{ $fg }};">{{ $ic }} {{ $counts->get($type) }}</span>
        @endif
      @endforeach
    </div>
  </div>
  <div class="dk-bk-body">
  @forelse($items as $tb)
    @php
      $start = \Carbon\Carbon::parse($tb['start_ymd']);
      $end   = $tb['end_ymd'] ? \Carbon\Carbon::parse($tb['end_ymd']) : null;
      if ($mode === 'upcoming') {
          $daysAway = $today->diffInDays($start);
          $when = $daysAway === 1 ? 'Tomorrow' : 'In ' . $daysAway . ' days';
      } elseif ($mode === 'ongoing') {
          $dayNo = $start->diffInDays($today) + 1;
          $total = $end ? $start->diffInDays($end) + 1 : null;
          $when  = 'Day ' . $dayNo . ($total ? ' of ' . $total : '')
                 . ($end ? ($end->isSameDay($today) ? ' · ends today' : ' · ends ' . $end->format('d M')) : '');
      } else {
          $when = $tb['type'] === 'Cab' ? 'Pickup today' : ($tb['type'] === 'Boat' ? 'Ride today' : 'Check-in today');
          if ($end && !$end->isSameDay($start)) $when .= ' · till ' . $end->format('d M');
      }
    @endphp
    <div class="upcoming-item" onclick="openTodayBookingModal({{ json_encode($tb) }})"
         style="cursor:pointer;transition:background .15s;" onmouseover="this.style.background='#F8FAFC'" onmouseout="this.style.background=''">
      @if($mode === 'upcoming')
        <div class="upcoming-date">
          <div class="ud-day">{{ $tb['day'] }}</div>
          <div class="ud-mon">{{ $tb['mon'] }}</div>
        </div>
      @else
        <div style="width:36px;height:36px;border-radius:10px;background:{{ $tb['bg'] }};display:flex;align-items:center;justify-content:center;font-size:1.1rem;flex-shrink:0;">{{ $tb['icon'] }}</div>
      @endif
      <div class="upcoming-info">
        <div class="upcoming-name">{{ $tb['guest'] }}</div>
        <div class="upcoming-sub">
          <span style="color:var(--indigo);font-weight:700;font-family:monospace;font-size:.7rem;">{{ $tb['number'] }}</span>
          &nbsp;·&nbsp;
          <span style="font-size:.65rem;font-weight:700;padding:1px 6px;border-radius:20px;background:{{ $tb['bg'] }};color:{{ $tb['color'] }};">{{ $tb['type'] }}</span>
          @if(!empty($tb['pax'])) &nbsp;·&nbsp;{{ $tb['pax'] }} pax @endif
        </div>
        <div class="upcoming-sub" style="font-weight:600;">{{ $when }}</div>
      </div>
      <div style="text-align:right;flex-shrink:0;">
        <div class="upcoming-amt">₹{{ moneyFormatIndia($tb['amount']) }}</div>
        @if($tb['pending'] > 0)
          <div style="font-size:.65rem;font-weight:700;color:#DC2626;">Due ₹{{ moneyFormatIndia($tb['pending']) }}</div>
        @else
          <div style="font-size:.65rem;font-weight:700;color:#16A34A;">Paid</div>
        @endif
      </div>
    </div>
  @empty
    <div style="padding:28px;text-align:center;color:var(--muted);font-size:.82rem;">{{ $empty }}</div>
  @endforelse
  </div>
</div>
