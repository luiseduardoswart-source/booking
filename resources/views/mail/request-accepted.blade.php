@php \Carbon\Carbon::setLocale(app()->getLocale()); \Carbon\CarbonImmutable::setLocale(app()->getLocale()); @endphp
<x-mail::message>
# {{ __('Your booking request has been accepted') }}

{{ __('Dear :name,', ['name' => $guestName]) }}

{{ __('Good news: we have accepted your request :number. Your booking is final once we have received your payment.', ['number' => $booking->booking_number]) }}

@if (!empty($extraText))
{{ $extraText }}

@endif
**{{ $property->localized('name') }}**<br>
{{ __('Check-in') }}: **{{ $booking->arrival_date->translatedFormat('l j F Y') }}**<br>
{{ __('Check-out') }}: **{{ $booking->departure_date->translatedFormat('l j F Y') }}**<br>
{{ __('Guests') }}: **{{ $booking->guests }}**<br>
{{ __('Total') }}: **{{ \App\Support\Money::format($booking->total_cents, $booking->currency) }}**

@if ($payment)
{{ $payment->kind() }}: **{{ \App\Support\Money::format($payment->amount_cents, $booking->currency) }}**

@endif
@if ($booking->payment_due_at)
**{{ __('Please pay by :date at the latest.', ['date' => $booking->payment_due_at->translatedFormat('l j F Y')]) }}**

@endif
{{-- The payment details are on the page behind the link, never in the email itself: one place, so old emails never show an old account. --}}
<x-mail::button :url="$booking->paymentLink(\App\Enums\PaymentType::DownPayment)">
{{ __('View how to pay') }}
</x-mail::button>

{{ __('You receive the confirmation as soon as your payment has arrived. A bank transfer can take a few days.') }}

@include('mail.partials.booking-link')
{{ __('Kind regards,') }}<br>
{{ $company }}
</x-mail::message>
