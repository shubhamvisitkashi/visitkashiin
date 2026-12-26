@extends('admin.layouts.app')

@php
    use App\Services\PaymentTransactionQuery as Q;
    use App\Http\Controllers\Admin\PaymentTransactionController as C;

    // Whole rupees read better; paise are shown only when there are any
    $money = fn ($v) => '₹' . number_format((float) $v, fmod(round((float) $v, 2), 1.0) == 0.0 ? 0 : 2);
    $day   = fn ($v, $format = 'd M Y') => $v ? \Carbon\Carbon::parse($v)->format($format) : '—';
    $words = fn ($v) => ucfirst(str_replace('_', ' ', $v));

    $base = route('payment-transactions.index');

    // Links keep the other filters but restart at page 1
    $link = fn (array $change, array $drop = []) => route('payment-transactions.index',
        array_merge(request()->except(array_merge(['page'], $drop)), $change));

    $sortLink = function (string $key) use ($f, $link) {
        return $link(['sort' => $key, 'dir' => $f['sort'] === $key && $f['dir'] === 'desc' ? 'asc' : 'desc']);
    };
    $arrow = fn (string $key) => $f['sort'] === $key ? ($f['dir'] === 'asc' ? '↑' : '↓') : '';

    $accountOptions = $accounts->mapWithKeys(fn ($a) => [
        (string) $a->id => $a->account_name . ($a->is_active ? '' : ' (inactive)'),
    ])->all() + ['none' => 'No account'];

    $multi = [
        'source'     => ['Source', $seesAll ? Q::SOURCES : array_diff_key(Q::SOURCES, ['vendor' => 1])],
        'method'     => ['Payment method', Q::METHODS],
        'account_id' => ['Account', $accountOptions],
    ];
    $directions = ['' => 'All', 'in' => 'Received', 'out' => 'Paid out'];
    $statuses   = ['pending', 'confirmed', 'assigned', 'in_progress', 'completed', 'cancelled'];
    $sorts      = [
        'date:desc' => 'Newest first', 'date:asc' => 'Oldest first',
        'amount:desc' => 'Highest amount', 'amount:asc' => 'Lowest amount',
        'customer:asc' => 'Customer A–Z', 'customer:desc' => 'Customer Z–A',
    ];

    // Removable chips for everything applied on top of the date range
    $chips = [];
    if ($f['q'] !== '') $chips[] = ['Search: ' . $f['q'], $link([], ['q'])];
    $noProperty = Q::NO_PROPERTY;
    if ($f['property'] !== '') $chips[] = [$f['property'] === $noProperty ? 'Property not recorded' : $f['property'], $link([], ['property'])];
    if ($f['direction'] !== '') $chips[] = [$directions[$f['direction']], $link([], ['direction'])];
    foreach ($multi as $name => [$title, $options]) {
        foreach ($f[$name] as $value) {
            $rest = array_values(array_diff($f[$name], [$value]));
            $chips[] = [$options[$value] ?? $value, $rest ? $link([$name => $rest]) : $link([], [$name])];
        }
    }
    if ($f['received_by'] !== '') $chips[] = ['By ' . (optional($staff->firstWhere('id', (int) $f['received_by']))->name ?? 'staff'), $link([], ['received_by'])];
    if ($f['cash_receiver'] !== '') $chips[] = ['Cash taken by: ' . $f['cash_receiver'], $link([], ['cash_receiver'])];
    if ($f['min'] !== '') $chips[] = ['Min ' . $money($f['min']), $link([], ['min'])];
    if ($f['max'] !== '') $chips[] = ['Max ' . $money($f['max']), $link([], ['max'])];
    if ($f['booking_status'] !== '') $chips[] = [$words($f['booking_status']) . ' bookings', $link([], ['booking_status'])];
    if ($f['has_reference'] !== '') $chips[] = [$f['has_reference'] === 'yes' ? 'With reference' : 'Missing reference', $link([], ['has_reference'])];
    if ($f['record'] !== 'active') $chips[] = [$f['record'] === 'deleted' ? 'Deleted only' : 'Including deleted', $link([], ['record'])];

    $filterCount = count($chips) - ($f['q'] !== '' ? 1 : 0) - ($f['property'] !== '' ? 1 : 0);

    $rangeText = !$f['from'] && !$f['to'] ? 'All time'
        : ($f['from'] === $f['to'] ? $day($f['from'])
        : ($f['from'] ? $day($f['from']) : 'Start') . ' – ' . ($f['to'] ? $day($f['to']) : 'Today'));

    $icons = ['stay' => 'home', 'other' => 'file-text', 'tour' => 'map', 'cab' => 'truck', 'boat' => 'anchor', 'vendor' => 'briefcase'];

    $bookingUrl = fn ($r) => $r->booking_key && !$r->booking_deleted_at
        ? route(['stay' => 'bookings.show', 'other' => 'bookings.show', 'tour' => 'bookings.show', 'cab' => 'cab-bookings.show', 'boat' => 'boat-booking.show'][$r->source], $r->booking_key)
        : null;

    // Summary tiles: [label, value, hint, tone, link]
    $stats = [['Received', $money($totals->total_in), number_format($totals->n) . ' ' . \Illuminate\Support\Str::plural('transaction', $totals->n), 'in', null]];
    if ($seesAll) {
        $stats[] = ['Paid out', $money($totals->total_out), 'To vendors', 'out', $link(['direction' => 'out'])];
        $stats[] = ['Net', $money($totals->total_in - $totals->total_out), 'Received − paid out', '', null];
    }
    $stats[] = ['Cash', $money($totals->cash_in), 'Tap to view', '', $link(['method' => ['cash']])];
    $stats[] = ['UPI, bank & other', $money($totals->total_in - $totals->cash_in), 'Non-cash received', '', null];
    if ($totals->unassigned > 0) {
        $stats[] = ['No account', $money($totals->unassigned), 'Tap to review', 'warn', $link(['account_id' => ['none']])];
    }
@endphp

@section('content')
<style>
    .pt { --pt-bg:#fff; --pt-line:#e6e8ef; --pt-soft:#f6f7fb; --pt-text:#111827; --pt-muted:#6b7280;
          --pt-accent:var(--bs-primary,#6571ff); --pt-in:#078a4b; --pt-out:#c62828; --pt-warn:#a15c00; color:var(--pt-text); }
    body.dark-mode .pt { --pt-bg:#0c1427; --pt-line:#1f2a44; --pt-soft:#111b33; --pt-text:#e5e7eb; --pt-muted:#94a3b8;
          --pt-in:#4ade80; --pt-out:#f87171; --pt-warn:#fbbf24; }
    .pt a { text-decoration:none; }
    .pt-card { background:var(--pt-bg); border:1px solid var(--pt-line); border-radius:14px; }
    .pt-muted { color:var(--pt-muted); }

    .pt-scroll { display:flex; gap:.4rem; overflow-x:auto; scrollbar-width:none; }
    .pt-scroll::-webkit-scrollbar { display:none; }
    .pt-pill { flex:0 0 auto; padding:.4rem .9rem; border-radius:999px; border:1px solid var(--pt-line); background:var(--pt-bg); color:var(--pt-muted); font-weight:500; white-space:nowrap; }
    .pt-pill:hover { border-color:var(--pt-accent); color:var(--pt-accent); }
    .pt-pill.on { background:var(--pt-accent); border-color:var(--pt-accent); color:#fff; }

    .pt-bar { display:flex; gap:.5rem; align-items:center; }
    .pt-search { flex:1; position:relative; min-width:0; }
    .pt-search svg { position:absolute; left:.8rem; top:50%; transform:translateY(-50%); width:17px; height:17px; color:var(--pt-muted); }
    .pt-search input { padding-left:2.4rem; height:42px; border-radius:10px; }
    .pt-btn { height:42px; border-radius:10px; display:inline-flex; align-items:center; justify-content:center; gap:.4rem; white-space:nowrap; }
    .pt-btn svg { width:16px; height:16px; }
    .pt-count { background:var(--pt-accent); color:#fff; border-radius:999px; min-width:20px; padding:0 .35rem; font-size:.72rem; line-height:20px; }

    .pt-property { position:relative; margin-top:.5rem; }
    .pt-property svg { position:absolute; left:.8rem; top:50%; transform:translateY(-50%); width:17px; height:17px; color:var(--pt-muted); pointer-events:none; }
    .pt-property select { padding-left:2.4rem; height:42px; border-radius:10px; }
    .pt-panel { display:none; border-top:1px solid var(--pt-line); margin-top:.9rem; padding-top:.9rem; }
    .pt-panel.open { display:block; }
    .pt-panel-head, .pt-panel-foot { display:none; }
    .pt-group { margin-bottom:.9rem; }
    .pt-group > span, .pt-group > label { display:block; font-size:.72rem; font-weight:600; text-transform:uppercase; letter-spacing:.04em; color:var(--pt-muted); margin-bottom:.35rem; }
    .pt-choices { display:flex; flex-wrap:wrap; gap:.35rem; }
    .pt-choice { margin:0; position:relative; }
    .pt-choice input { position:absolute; opacity:0; pointer-events:none; }
    .pt-choice span { display:block; padding:.35rem .75rem; border:1px solid var(--pt-line); border-radius:8px; cursor:pointer; user-select:none; }
    .pt-choice input:checked + span { background:var(--pt-accent); border-color:var(--pt-accent); color:#fff; }
    .pt-choice input:focus-visible + span { outline:2px solid var(--pt-accent); outline-offset:2px; }
    .pt-fields { display:grid; grid-template-columns:repeat(auto-fill,minmax(170px,1fr)); gap:.75rem; }
    .pt-fields .pt-group { margin:0; }

    .pt-chip { display:inline-flex; align-items:center; gap:.35rem; padding:.25rem .7rem; border-radius:999px; background:var(--pt-soft); border:1px solid var(--pt-line); color:var(--pt-text); font-size:.8rem; white-space:nowrap; }
    .pt-chip:hover { border-color:var(--pt-out); color:var(--pt-out); }

    .pt-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(165px,1fr)); gap:.75rem; }
    .pt-stat { display:block; padding:.85rem 1rem; color:var(--pt-text); min-width:0; }
    a.pt-stat:hover { border-color:var(--pt-accent); color:var(--pt-text); }
    .pt-stat small { display:block; color:var(--pt-muted); font-size:.75rem; }
    .pt-stat strong { display:block; font-size:1.35rem; line-height:1.3; margin:.1rem 0; font-variant-numeric:tabular-nums; }
    .pt-stat.in { border-left:4px solid var(--pt-in); } .pt-stat.in strong { color:var(--pt-in); }
    .pt-stat.out strong { color:var(--pt-out); } .pt-stat.warn strong { color:var(--pt-warn); }

    .pt-table { width:100%; margin:0; }
    .pt-table th { font-size:.72rem; text-transform:uppercase; letter-spacing:.04em; color:var(--pt-muted); background:var(--pt-soft); padding:.7rem .75rem; border-bottom:1px solid var(--pt-line); white-space:nowrap; }
    .pt-table th a { color:inherit; }
    .pt-table td { padding:.7rem .75rem; border-bottom:1px solid var(--pt-line); vertical-align:middle; color:var(--pt-text); }
    .pt-table tr:last-child td { border-bottom:0; }
    .pt-table tr[data-href] { cursor:pointer; }
    .pt-table tbody tr:hover td { background:var(--pt-soft); }
    .pt-icon { width:34px; height:34px; border-radius:10px; flex:0 0 34px; display:inline-flex; align-items:center; justify-content:center; }
    .pt-icon svg { width:16px; height:16px; }
    .pt-icon.tour { background:#ede9fe; color:#6d28d9; } .pt-icon.stay { background:#d1fae5; color:#047857; } .pt-icon.other { background:#e5e7eb; color:#374151; } .pt-icon.cab { background:#fef3c7; color:#92400e; }
    .pt-icon.boat { background:#dbeafe; color:#1d4ed8; } .pt-icon.vendor { background:#fee2e2; color:#b91c1c; }
    .pt-method { display:inline-block; padding:.1rem .55rem; border-radius:6px; font-size:.75rem; font-weight:600; background:var(--pt-soft); border:1px solid var(--pt-line); }
    .pt-amount { font-weight:700; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .pt-amount.in { color:var(--pt-in); } .pt-amount.out { color:var(--pt-out); }
    .pt-tag { display:inline-block; font-size:.68rem; font-weight:600; border-radius:5px; padding:0 .4rem; }
    .pt-tag.warn { background:#fef3c7; color:#92400e; } .pt-tag.gone { background:#e5e7eb; color:#374151; } .pt-tag.bad { background:#fee2e2; color:#b91c1c; }

    .pt-name-cell { min-width:150px; }
    @media (max-width: 1499.98px) {
        .pt-table th, .pt-table td { padding:.65rem .5rem; }
        .pt-table .pt-by, .pt-table .pt-icon { display:none; }
    }
    .pt-list { display:none; }
    .pt-foot { display:flex; flex-wrap:wrap; gap:.75rem; align-items:center; justify-content:space-between; padding:.75rem 1rem; border-top:1px solid var(--pt-line); }
    .pt-foot .pagination { margin:0; }
    .pt-pager { display:none; }
    .pt-backdrop { display:none; }

    @media (max-width: 991.98px) {
        .pt-pill { padding:.45rem .85rem; }
        .pt-stats { display:flex; flex-wrap:wrap; gap:.5rem; }
        .pt-stat { flex:1 1 30%; padding:.55rem .65rem; }
        .pt-stat small { font-size:.68rem; }
        .pt-stat small:last-child { display:none; }
        .pt-stat strong { font-size:1rem; }
        .pt-stat.in { flex-basis:100%; }
        .pt-stat.in small:last-child { display:block; }
        .pt-stat.in strong { font-size:1.6rem; }

        /* 16px stops iOS zooming the page when a field is focused */
        .pt input.form-control, .pt select.form-select { font-size:16px; min-height:42px; }
        .pt-apply { display:none; }

        /* Filters become a bottom sheet */
        .pt-panel { position:fixed; left:0; right:0; bottom:0; margin:0; padding:0 1rem; max-height:85vh; max-height:85dvh; overflow-y:auto; overscroll-behavior:contain;
                    background:var(--pt-bg); border:0; border-radius:18px 18px 0 0; box-shadow:0 -10px 40px rgba(0,0,0,.25); z-index:10060; }
        .pt-panel-head { display:flex; justify-content:space-between; align-items:center; position:sticky; top:0; z-index:2; background:var(--pt-bg); padding:.9rem 0 .6rem; }
        .pt-panel-foot { display:flex; gap:.5rem; position:sticky; bottom:0; z-index:2; background:var(--pt-bg); border-top:1px solid var(--pt-line); margin:0 -1rem; padding:.75rem 1rem calc(.75rem + env(safe-area-inset-bottom)); }
        .pt-panel-foot > * { flex:1; }
        .pt-choice span { padding:.55rem .9rem; }
        .pt-fields { grid-template-columns:repeat(2,minmax(0,1fr)); }
        .pt-backdrop.open { display:block; position:fixed; inset:0; background:rgba(15,23,42,.5); z-index:10050; }
        body.pt-lock { overflow:hidden; }

        /* Table becomes cards */
        .pt-desktop { display:none; }
        .pt-list { display:block; }
        .pt-results { background:transparent; border:0; }
        .pt-date-head { display:flex; justify-content:space-between; font-size:.75rem; font-weight:700; color:var(--pt-muted); text-transform:uppercase; padding:.75rem .25rem .35rem; }
        .pt-item { display:flex; gap:.7rem; padding:.8rem; margin-bottom:.5rem; position:relative; }
        .pt-item-main { flex:1; min-width:0; }
        .pt-row { display:flex; justify-content:space-between; gap:.5rem; align-items:baseline; }
        .pt-name { font-weight:600; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; min-width:0; }
        .pt-sub { font-size:.8rem; color:var(--pt-muted); overflow-wrap:anywhere; }
        /* Whole card opens the booking; the phone link stays on top of it */
        .pt-cover { position:absolute; inset:0; border-radius:14px; }
        .pt-call { position:relative; z-index:1; display:inline-flex; align-items:center; gap:.3rem; padding:.3rem .7rem; margin-top:.4rem; border:1px solid var(--pt-line); border-radius:8px; font-size:.8rem; }
        .pt-call svg { width:13px; height:13px; }

        .pt-foot { flex-direction:column; border:0; padding:.5rem 0 1rem; }
        .pt-links { display:none; }
        .pt-pager { display:flex; gap:.5rem; width:100%; align-items:center; }
        .pt-pager .pt-btn { flex:1; }
    }
</style>

<div class="page-content">
    <div class="container-fluid pt">

        <div class="mb-3">
            <h4 class="mb-0">Payment Transactions</h4>
            <small class="pt-muted">
                {{ $rangeText }} · {{ $seesAll ? 'All payments' : 'Payments on bookings you created' }}
            </small>
        </div>

        @if ($problems)
            <div class="alert alert-warning py-2">Some filters were ignored or changed: {{ implode(' ', $problems) }}</div>
        @endif

        <nav class="pt-scroll mb-3" aria-label="Date range">
            @foreach (C::PRESETS as $key => $label)
                @continue($key === 'custom' && $f['preset'] !== 'custom')
                <a href="{{ $link(['preset' => $key], ['from', 'to']) }}"
                   class="pt-pill {{ $f['preset'] === $key ? 'on' : '' }}">{{ $label }}</a>
            @endforeach
        </nav>

        <form method="GET" action="{{ $base }}" id="pt-form" class="pt-card p-2 p-md-3 mb-3">
            <input type="hidden" name="preset" value="{{ $f['preset'] }}">
            <input type="hidden" name="sort" value="{{ $f['sort'] }}">
            <input type="hidden" name="dir" value="{{ $f['dir'] }}">
            <input type="hidden" name="per_page" value="{{ $f['per_page'] }}">

            <div class="pt-bar">
                <div class="pt-search">
                    <i data-feather="search"></i>
                    <input type="search" name="q" value="{{ $f['q'] }}" class="form-control" enterkeyhint="search"
                           aria-label="Search payments" placeholder="Search name, phone, booking…">
                </div>
                <button type="button" class="btn btn-outline-primary pt-btn" id="pt-toggle" aria-controls="pt-panel" aria-expanded="false">
                    <i data-feather="sliders"></i><span class="d-none d-sm-inline">Filters</span>
                    @if ($filterCount) <span class="pt-count">{{ $filterCount }}</span> @endif
                </button>
                <button type="submit" class="btn btn-primary pt-btn pt-apply">Search</button>
            </div>

            <div class="pt-property">
                <i data-feather="home"></i>
                <select name="property" id="pt-property" class="form-select" aria-label="Stay property">
                    <option value="">All properties</option>
                    @foreach ($properties as $name)
                        <option value="{{ $name }}" @selected($f['property'] === $name)>{{ $name }}</option>
                    @endforeach
                    <option value="{{ $noProperty }}" @selected($f['property'] === $noProperty)>Stays with no property recorded</option>
                </select>
            </div>

            <div class="pt-panel" id="pt-panel">
                <div class="pt-panel-head">
                    <h5 class="mb-0">Filters</h5>
                    <button type="button" class="btn-close pt-close" aria-label="Close filters"></button>
                </div>

                <div class="pt-fields pt-group">
                    <div class="pt-group">
                        <label for="pt-from">From</label>
                        <input type="date" id="pt-from" name="from" value="{{ $f['from'] }}" class="form-control pt-date">
                    </div>
                    <div class="pt-group">
                        <label for="pt-to">To</label>
                        <input type="date" id="pt-to" name="to" value="{{ $f['to'] }}" class="form-control pt-date">
                    </div>
                    <div class="pt-group">
                        <label for="pt-sort">Sort by</label>
                        <select id="pt-sort" class="form-select">
                            @foreach ($sorts as $value => $label)
                                <option value="{{ $value }}" @selected($value === $f['sort'] . ':' . $f['dir'])>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                @if ($seesAll)
                    <div class="pt-group">
                        <span>Direction</span>
                        <div class="pt-choices">
                            @foreach ($directions as $value => $label)
                                <label class="pt-choice">
                                    <input type="radio" name="direction" value="{{ $value }}" @checked($f['direction'] === $value)>
                                    <span>{{ $label }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endif

                @foreach ($multi as $name => [$title, $options])
                    <div class="pt-group">
                        <span>{{ $title }}</span>
                        <div class="pt-choices">
                            @foreach ($options as $value => $label)
                                <label class="pt-choice">
                                    <input type="checkbox" name="{{ $name }}[]" value="{{ $value }}" @checked(in_array((string) $value, $f[$name], true))>
                                    <span>{{ $label }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endforeach

                <div class="pt-fields pt-group">
                    @if ($seesAll)
                        <div class="pt-group">
                            <label for="pt-staff">Recorded by</label>
                            <select id="pt-staff" name="received_by" class="form-select">
                                <option value="">Anyone</option>
                                @foreach ($staff as $s)
                                    <option value="{{ $s->id }}" @selected((string) $f['received_by'] === (string) $s->id)>{{ $s->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="pt-group">
                        <label for="pt-status">Booking status</label>
                        <select id="pt-status" name="booking_status" class="form-select">
                            <option value="">Any</option>
                            @foreach ($statuses as $s)
                                <option value="{{ $s }}" @selected($f['booking_status'] === $s)>{{ $words($s) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="pt-group">
                        <label for="pt-ref">Reference / UTR</label>
                        <select id="pt-ref" name="has_reference" class="form-select">
                            <option value="">Any</option>
                            <option value="yes" @selected($f['has_reference'] === 'yes')>Has reference</option>
                            <option value="no" @selected($f['has_reference'] === 'no')>Missing</option>
                        </select>
                    </div>
                    <div class="pt-group">
                        <label for="pt-cash">Cash taken by</label>
                        <input type="text" id="pt-cash" name="cash_receiver" value="{{ $f['cash_receiver'] }}" class="form-control">
                    </div>
                    <div class="pt-group">
                        <label for="pt-min">Min amount</label>
                        <input type="number" inputmode="decimal" min="0" step="0.01" id="pt-min" name="min" value="{{ $f['min'] }}" class="form-control" placeholder="₹">
                    </div>
                    <div class="pt-group">
                        <label for="pt-max">Max amount</label>
                        <input type="number" inputmode="decimal" min="0" step="0.01" id="pt-max" name="max" value="{{ $f['max'] }}" class="form-control" placeholder="₹">
                    </div>
                    @if ($seeDeleted)
                        <div class="pt-group">
                            <label for="pt-record">Records</label>
                            <select id="pt-record" name="record" class="form-select">
                                <option value="active" @selected($f['record'] === 'active')>Active</option>
                                <option value="deleted" @selected($f['record'] === 'deleted')>Deleted</option>
                                <option value="all" @selected($f['record'] === 'all')>All</option>
                            </select>
                        </div>
                    @endif
                </div>

                <div class="d-none d-lg-flex gap-2">
                    <button type="submit" class="btn btn-primary">Apply filters</button>
                    <a href="{{ $base }}" class="btn btn-outline-secondary">Reset all</a>
                </div>
                <div class="pt-panel-foot">
                    <a href="{{ $base }}" class="btn btn-outline-secondary pt-btn">Reset</a>
                    <button type="submit" class="btn btn-primary pt-btn">Show results</button>
                </div>
            </div>
        </form>
        <div class="pt-backdrop"></div>

        @if ($chips)
            <div class="pt-scroll mb-3">
                @foreach ($chips as [$label, $url])
                    <a href="{{ $url }}" class="pt-chip" aria-label="Remove filter {{ $label }}">{{ $label }} <span aria-hidden="true">✕</span></a>
                @endforeach
                <a href="{{ $base }}" class="pt-chip">Clear all</a>
            </div>
        @endif

        <div class="pt-stats mb-3">
            @foreach ($stats as [$label, $value, $hint, $tone, $url])
                <{{ $url ? 'a' : 'div' }} @if ($url) href="{{ $url }}" @endif class="pt-card pt-stat {{ $tone }}">
                    <small>{{ $label }}</small>
                    <strong>{{ $value }}</strong>
                    <small>{{ $hint }}</small>
                </{{ $url ? 'a' : 'div' }}>
            @endforeach
        </div>

        @if ($rows->isEmpty())
            <div class="pt-card text-center p-5">
                <i data-feather="inbox" class="pt-muted mb-2"></i>
                <h6>No payments found</h6>
                <p class="pt-muted mb-3">Nothing matches these filters for {{ $rangeText }}.</p>
                <a href="{{ route('payment-transactions.index', ['preset' => 'all']) }}" class="btn btn-primary">Show all time</a>
            </div>
        @else
            <div class="pt-card pt-results">
                <div class="pt-desktop table-responsive" style="border-radius:14px 14px 0 0">
                    <table class="pt-table">
                        <thead>
                            <tr>
                                <th><a href="{{ $sortLink('date') }}">Date {{ $arrow('date') }}</a></th>
                                <th><a href="{{ $sortLink('customer') }}">{{ $seesAll ? 'Customer / Vendor' : 'Customer' }} {{ $arrow('customer') }}</a></th>
                                <th>Booking</th>
                                <th>Paid via</th>
                                <th class="pt-by">Recorded by</th>
                                <th class="text-end"><a href="{{ $sortLink('amount') }}">Amount {{ $arrow('amount') }}</a></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $r)
                                @php $url = $bookingUrl($r); @endphp
                                <tr @if ($url) data-href="{{ $url }}" @endif>
                                    <td class="text-nowrap">
                                        {{ $day($r->paid_on) }}
                                        <div class="small pt-muted">{{ Q::PREFIXES[$r->source] }}-{{ $r->source_id }}@if ($r->paid_time) · {{ $day($r->paid_time, 'h:i A') }}@endif</div>
                                    </td>
                                    <td class="pt-name-cell">
                                        <div class="fw-semibold">{{ $r->party_name ?: '—' }}</div>
                                        @if ($r->party_phone)
                                            <a class="small pt-muted text-nowrap" href="tel:{{ preg_replace('/[^\d+]/', '', $r->party_phone) }}">{{ $r->party_phone }}</a>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="pt-icon {{ $r->source }}" title="{{ Q::SOURCES[$r->source] }}"><i data-feather="{{ $icons[$r->source] }}"></i></span>
                                            <div>
                                                @if ($url)
                                                    <a href="{{ $url }}" class="text-nowrap">{{ $r->booking_no }}</a>
                                                @else
                                                    <span>{{ $r->booking_no ?? '—' }}</span>
                                                @endif
                                                <div class="small pt-muted">
                                                    {{ $r->property ?? Q::SOURCES[$r->source] }}
                                                    @if ($r->booking_deleted_at) <span class="pt-tag gone">Booking deleted</span>
                                                    @elseif ($r->booking_status === 'cancelled') <span class="pt-tag warn">Cancelled</span> @endif
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="pt-method">{{ Q::METHODS[$r->method] ?? ($r->method ?: '—') }}</span>
                                        <div class="small pt-muted">{{ $r->account_name ?? ($r->cash_receiver ? 'Taken by ' . $r->cash_receiver : 'No account') }}</div>
                                        @if ($r->reference_no)
                                            <div class="small pt-muted">Ref: {{ $r->reference_no }}</div>
                                        @endif
                                    </td>
                                    <td class="pt-by">
                                        {{ $r->received_by_name ?? '—' }}
                                        @if ($r->notes)
                                            <div class="small pt-muted" title="{{ $r->notes }}">{{ \Illuminate\Support\Str::limit($r->notes, 30) }}</div>
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        <span class="pt-amount {{ $r->direction }}">{{ $r->direction === 'out' ? '−' : '+' }}{{ $money($r->amount) }}</span>
                                        @if ($r->deleted_at) <div><span class="pt-tag bad">Deleted</span></div> @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="pt-list">
                    @php $lastDay = null; @endphp
                    @foreach ($rows as $r)
                        @php $url = $bookingUrl($r); @endphp
                        @if ($f['sort'] === 'date' && $r->paid_on !== $lastDay)
                            @php $lastDay = $r->paid_on; @endphp
                            <div class="pt-date-head">
                                <span>{{ $day($r->paid_on, 'D, d M Y') }}</span>
                            </div>
                        @endif
                        <div class="pt-card pt-item">
                            <span class="pt-icon {{ $r->source }}"><i data-feather="{{ $icons[$r->source] }}"></i></span>
                            <div class="pt-item-main">
                                <div class="pt-row">
                                    <div class="pt-name">{{ $r->party_name ?: '—' }}</div>
                                    <span class="pt-amount {{ $r->direction }}">{{ $r->direction === 'out' ? '−' : '+' }}{{ $money($r->amount) }}</span>
                                </div>
                                <div class="pt-row">
                                    <div class="pt-sub">{{ $r->booking_no ?? Q::SOURCES[$r->source] }}</div>
                                    <span class="pt-method">{{ Q::METHODS[$r->method] ?? ($r->method ?: '—') }}</span>
                                </div>
                                <div class="pt-sub">
                                    @if ($f['sort'] !== 'date') {{ $day($r->paid_on) }} · @endif
                                    {{ $r->account_name ?? ($r->cash_receiver ? 'Taken by ' . $r->cash_receiver : 'No account') }}
                                    · {{ Q::PREFIXES[$r->source] }}-{{ $r->source_id }}
                                </div>
                                @if ($r->property) <div class="pt-sub fw-semibold">{{ $r->property }}</div> @endif
                                @if ($r->reference_no) <div class="pt-sub">Ref: {{ $r->reference_no }}</div> @endif
                                @if ($r->deleted_at) <span class="pt-tag bad">Deleted</span> @endif
                                @if ($r->booking_deleted_at) <span class="pt-tag gone">Booking deleted</span>
                                @elseif ($r->booking_status === 'cancelled') <span class="pt-tag warn">Cancelled</span> @endif
                                @if ($r->party_phone)
                                    <div><a class="pt-call" href="tel:{{ preg_replace('/[^\d+]/', '', $r->party_phone) }}"><i data-feather="phone"></i>{{ $r->party_phone }}</a></div>
                                @endif
                            </div>
                            @if ($url) <a href="{{ $url }}" class="pt-cover" aria-label="Open booking {{ $r->booking_no }}"></a> @endif
                        </div>
                    @endforeach
                </div>

                <div class="pt-foot">
                    <div class="small pt-muted">
                        Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ number_format($rows->total()) }}
                        · <label for="pt-per" class="mb-0">Per page</label>
                        <select id="pt-per" class="form-select form-select-sm d-inline-block w-auto ms-1">
                            @foreach (C::PER_PAGE as $n)
                                <option value="{{ $link(['per_page' => $n]) }}" @selected((int) $f['per_page'] === $n)>{{ $n }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="pt-links">{{ $rows->onEachSide(1)->links() }}</div>
                    @if ($rows->hasPages())
                        <div class="pt-pager">
                            <a class="btn btn-outline-primary pt-btn {{ $rows->onFirstPage() ? 'disabled' : '' }}" href="{{ $rows->previousPageUrl() ?? '#' }}">‹ Previous</a>
                            <span class="small pt-muted text-nowrap">{{ $rows->currentPage() }} / {{ $rows->lastPage() }}</span>
                            <a class="btn btn-outline-primary pt-btn {{ $rows->hasMorePages() ? '' : 'disabled' }}" href="{{ $rows->nextPageUrl() ?? '#' }}">Next ›</a>
                        </div>
                    @endif
                </div>
            </div>
        @endif

    </div>
</div>

<script>
(function () {
    var form = document.getElementById('pt-form');
    var panel = document.getElementById('pt-panel');
    var toggle = document.getElementById('pt-toggle');
    var backdrop = document.querySelector('.pt-backdrop');
    var phone = window.matchMedia('(max-width: 991.98px)');

    function setOpen(open) {
        panel.classList.toggle('open', open);
        backdrop.classList.toggle('open', open);
        document.body.classList.toggle('pt-lock', open && phone.matches);
        toggle.setAttribute('aria-expanded', open);
    }
    toggle.addEventListener('click', function () { setOpen(!panel.classList.contains('open')); });
    backdrop.addEventListener('click', function () { setOpen(false); });
    form.querySelector('.pt-close').addEventListener('click', function () { setOpen(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });

    // Editing a date means a custom range, otherwise the preset would override it
    form.querySelectorAll('.pt-date').forEach(function (input) {
        input.addEventListener('change', function () { form.elements.preset.value = 'custom'; });
    });

    document.getElementById('pt-sort').addEventListener('change', function () {
        var parts = this.value.split(':');
        form.elements.sort.value = parts[0];
        form.elements.dir.value = parts[1];
    });

    // Leave empty fields out so the address stays short and shareable
    form.addEventListener('submit', function () {
        Array.prototype.forEach.call(form.elements, function (el) {
            if (el.name && el.value === '') el.disabled = true;
        });
    });
    window.addEventListener('pageshow', function () {
        Array.prototype.forEach.call(form.elements, function (el) { el.disabled = false; });
    });

    document.getElementById('pt-property').addEventListener('change', function () { form.requestSubmit(); });

    var per = document.getElementById('pt-per');
    if (per) per.addEventListener('change', function () { window.location = this.value; });

    // Bring the chosen date range into view when the row of buttons scrolls
    var active = document.querySelector('.pt-pill.on');
    if (active) {
        var strip = active.parentNode;
        strip.scrollLeft = active.offsetLeft - strip.offsetLeft - (strip.clientWidth - active.offsetWidth) / 2;
    }

    document.querySelectorAll('.pt-table tr[data-href]').forEach(function (row) {
        row.addEventListener('click', function (e) {
            if (!e.target.closest('a') && !window.getSelection().toString()) window.location = row.dataset.href;
        });
    });
})();
</script>
@endsection
