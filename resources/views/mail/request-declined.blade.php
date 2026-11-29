@php \Carbon\Carbon::setLocale(app()->getLocale()); \Carbon\CarbonImmutable::setLocale(app()->getLocale()); @endphp
<x-mail::message>
# {{ __('Your booking request cannot be confirmed') }}

{{ __('Dear :name,', ['name' => $guestName]) }}

{{ __('Unfortunately we cannot confirm your request :number for :accommodation (:arrival to :departure). You have not paid anything, and the request has been closed.', [
    'number' => $booking->booking_number,
    'accommodation' => $property->localized('name'),
    'arrival' => $booking->arrival_date->translatedFormat('j F'),
    'departure' => $booking->departure_date->translatedFormat('j F Y'),
]) }}

@if (!empty($extraText))
{{ $extraText }}

@endif
{{ __('Would you like to come on other dates? You are welcome to send a new request.') }}

{{ __('Kind regards,') }}<br>
{{ $company }}
</x-mail::message>
