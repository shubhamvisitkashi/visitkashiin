@extends('admin.layouts.app')
@section('content')
<style>
.tcf-page{padding:24px;background:#F1F5F9;min-height:100vh;}
.tcf-actions{display:flex;gap:10px;margin-bottom:18px;margin-top:50px;flex-wrap:wrap;align-items:center;}
.tcf-actions a,.tcf-actions button{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;border-radius:8px;font-size:.82rem;font-weight:700;cursor:pointer;text-decoration:none;border:1px solid #000;transition:.2s;}
.tcf-btn-pdf{background:#000;color:#fff;}
.tcf-btn-pdf:hover{opacity:.85;color:#fff;}
.tcf-btn-print{background:#000;color:#fff;}
.tcf-btn-print:hover{opacity:.85;color:#fff;}
.tcf-btn-back{background:#fff;color:#000;}
.tcf-btn-back:hover{background:#F1F5F9;}

.tcf-paper{background:#fff;max-width:860px;margin:0 auto;padding:36px 44px 30px;border-radius:6px;box-shadow:0 1px 3px rgba(15,23,42,.08),0 8px 24px rgba(15,23,42,.06);}

@media print{
  .tcf-page{background:#fff;padding:0;}
  .tcf-actions{display:none !important;}
  .tcf-paper{box-shadow:none;max-width:100%;padding:0;border-radius:0;}
  .tcf-print-hide{display:none !important;}
}
</style>

<div class="tcf-page">

  {{-- Action buttons --}}
  <div class="tcf-actions">
    <a href="{{ route('tour-booking.view', $booking->id) }}" class="tcf-btn-back">
      ← Booking Details
    </a>
    <a href="{{ route('tour-booking.pdf', $booking->id) }}" class="tcf-btn-pdf" target="_blank">
      <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
      Download PDF
    </a>
    <button onclick="window.print()" class="tcf-btn-print">
      <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
      Print
    </button>
  </div>

  {{-- Confirmation document: same layout as the PDF --}}
  <div class="tcf-paper">
    @php $doc = $doc ?? \App\Support\TourConfirmation::build($booking); @endphp
    @include('admin.bookings.partials.tour-confirmation-doc', ['doc' => $doc, 'pdf' => false])
  </div>
</div>
@endsection
