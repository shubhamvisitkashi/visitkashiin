{{--
  Payment entry fields for the tour booking Payment History (add + inline edit).
  $p          BookingPayment being edited, or null for a new payment
  $prefix     unique id prefix per form (several forms share the page)
  $maxAmount  most this payment may be (balance due, plus the payment's own amount when editing)
  $withReason true on edit: a reason is required and logged
  Old input is only reused for the form that was submitted (matched by the hidden _pay_form field).
--}}
@php
  $own    = old('_pay_form') === $prefix;
  $val    = fn($key, $default = '') => $own ? old($key, $default) : $default;
  $method = $val('payment_method', $p->payment_method ?? 'upi');
@endphp
<input type="hidden" name="_pay_form" value="{{ $prefix }}" data-pay-prefix="{{ $prefix }}">
<div class="row g-3">
  <div class="col-6 col-md-2">
    <label class="tb-label">Date <span style="color:#EF4444;">*</span></label>
    <input type="date" name="payment_date" class="tb-input" required max="{{ date('Y-m-d') }}"
           value="{{ $val('payment_date', $p ? \Carbon\Carbon::parse($p->payment_date)->format('Y-m-d') : date('Y-m-d')) }}">
  </div>
  <div class="col-6 col-md-2">
    <label class="tb-label">Time</label>
    <input type="time" name="payment_time" class="tb-input"
           value="{{ $val('payment_time', $p && $p->payment_time ? \Carbon\Carbon::parse($p->payment_time)->format('H:i') : '') }}">
  </div>
  <div class="col-6 col-md-2">
    <label class="tb-label">Amount (₹) <span style="color:#EF4444;">*</span></label>
    <div class="tb-rupee-wrap"><span class="tb-rupee">₹</span>
      <input type="number" name="amount" id="{{ $prefix }}-amount" class="tb-input tb-input-rs" required min="1" max="{{ $maxAmount }}" step="0.01"
             placeholder="{{ number_format($maxAmount, 0, '.', '') }}" value="{{ $val('amount', $p ? (float) $p->amount : '') }}">
    </div>
    @if(!$p && $maxAmount > 0)
    <button type="button" onclick="document.getElementById('{{ $prefix }}-amount').value='{{ number_format($maxAmount, 0, '.', '') }}'"
            style="background:none;border:none;color:#059669;font-size:.68rem;font-weight:700;cursor:pointer;padding:2px 0;">Fill full balance ₹{{ number_format($maxAmount) }}</button>
    @endif
  </div>
  <div class="col-6 col-md-3">
    <label class="tb-label">Payment Method <span style="color:#EF4444;">*</span></label>
    <select name="payment_method" id="{{ $prefix }}-method" class="tb-select" onchange="tbPayMethodChanged('{{ $prefix }}')">
      @foreach($pmLabels as $k => $label)
      <option value="{{ $k }}" {{ $method === $k ? 'selected' : '' }}>{{ $label }}</option>
      @endforeach
    </select>
  </div>
  <div class="col-12 col-md-3" id="{{ $prefix }}-acc-wrap" style="{{ $method === 'cash' ? 'display:none;' : '' }}">
    <label class="tb-label">Received In Account <span style="color:#EF4444;">*</span></label>
    @php $accSel = $val('payment_account_id', $p->payment_account_id ?? ''); @endphp
    <select name="payment_account_id" class="tb-select">
      <option value="">Select account…</option>
      @foreach($paymentAccounts as $acc)
      <option value="{{ $acc->id }}" {{ (string) $accSel === (string) $acc->id ? 'selected' : '' }}>{{ $acc->account_name }}</option>
      @endforeach
    </select>
  </div>
  <div class="col-12 col-md-3" id="{{ $prefix }}-cash-wrap" style="{{ $method === 'cash' ? '' : 'display:none;' }}">
    <label class="tb-label">Cash Received By <span style="color:#EF4444;">*</span></label>
    <input type="text" name="cash_receiver_name" class="tb-input" placeholder="Staff name"
           value="{{ $val('cash_receiver_name', $p->cash_receiver_name ?? auth('admin')->user()->name) }}">
  </div>
  <div class="col-12 col-md-4">
    <label class="tb-label">Reference No.</label>
    <input type="text" name="reference_number" class="tb-input" placeholder="UPI Ref / Cheque No / TXN ID"
           value="{{ $val('reference_number', $p->reference_number ?? '') }}">
  </div>
  <div class="col-12 col-md-{{ $withReason ? 4 : 8 }}">
    <label class="tb-label">Note</label>
    <input type="text" name="notes" class="tb-input" placeholder="e.g. Second instalment" value="{{ $val('notes', $p->notes ?? '') }}">
  </div>
  @if($withReason)
  <div class="col-12 col-md-4">
    <label class="tb-label" style="color:#B91C1C;">Reason for change <span style="color:#EF4444;">*</span></label>
    <input type="text" name="reason" class="tb-input" required placeholder="e.g. Wrong amount entered" value="{{ $val('reason') }}">
  </div>
  @endif
</div>
