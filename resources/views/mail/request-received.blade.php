@php \Carbon\Carbon::setLocale(app()->getLocale()); \Carbon\CarbonImmutable::setLocale(app()->getLocale()); @endphp
<x-mail::message>
# {{ __('We have received your booking request') }}

{{ __('Dear :name,', ['name' => $guestName]) }}

{{ trans_choice('{1} Thank you for your request :number. We are holding the dates for you and will answer within 1 hour. You do not pay anything yet.|[2,*] Thank you for your request :number. We are holding the dates for you and will answer within :count hours. You do not pay anything yet.', \App\Payments\ManualProvider::requestHours(), ['number' => $booking->booking_number]) }}

@if (!empty($extraText))
{{ $extraText }}

@endif
**{{ $property->localized('name') }}**<br>
{{ __('Check-in') }}: **{{ $booking->arrival_date->translatedFormat('l j F Y') }}**<br>
{{ __('Check-out') }}: **{{ $booking->departure_date->translatedFormat('l j F Y') }}**<br>
{{ __('Guests') }}: **{{ $booking->guests }}**<br>
{{ __('Total') }}: **{{ \App\Support\Money::format($booking->total_cents, $booking->currency) }}**

{{ __('This is not a confirmation yet. If we accept your request, you receive an email with how to pay.') }}

@include('mail.partials.booking-link')
{{ __('Kind regards,') }}<br>
{{ $company }}
</x-mail::message>
