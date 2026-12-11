<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Tour Booking Confirmation — {{ $booking->booking_number }}</title>
<style>
@page { margin: 34px 40px 56px 40px; }
body { margin: 0; background: #fff; }
</style>
</head>
<body>
@php $doc = $doc ?? \App\Support\TourConfirmation::build($booking); @endphp
@include('admin.bookings.partials.tour-confirmation-doc', ['doc' => $doc, 'pdf' => true])
</body>
</html>
