@php \Carbon\Carbon::setLocale(app()->getLocale()); \Carbon\CarbonImmutable::setLocale(app()->getLocale()); @endphp
<x-mail::message>
# {{ $notification->title() }}

@if ($notification === \App\Enums\AdminNotification::IdentityMissing)
{{ __('The guest has not verified their identity by :date. You decide whether the booking goes ahead.', ['date' => $booking->identityDeadline()?->translatedFormat('j M Y')]) }}

@elseif ($notification === \App\Enums\AdminNotification::Cancellation && $booking->identity_overdue_at !== null)
{{ __('Cancelled automatically: the guest did not verify their identity in time.') }}

@endif
@if ($notification === \App\Enums\AdminNotification::NewRequest)
{{ trans_choice('{1} Open the booking and accept or decline the request within 1 hour. Until then its dates are held. Without an answer the request is closed and the dates are free again.|[2,*] Open the booking and accept or decline the request within :count hours. Until then its dates are held. Without an answer the request is closed and the dates are free again.', \App\Payments\ManualProvider::requestHours()) }}

@elseif ($notification === \App\Enums\AdminNotification::PaymentOverdue)
{{ __('This guest had to pay by :date, and no payment has been recorded. Check your bank account. If the money has arrived, record it at the booking ("Payment received"). If not, remind the guest or cancel the booking: until then the dates stay taken.', ['date' => $booking->payment_due_at?->translatedFormat('j M Y')]) }}

@elseif ($notification === \App\Enums\AdminNotification::Cancellation && $booking->request_expires_at !== null)
{{ __('Closed automatically: this request was not answered in time. The guest has been told.') }}

@endif
@if ($notification === \App\Enums\AdminNotification::Cancellation && ($toReturn = $booking->bankTransferHeldCents()) > 0)
{{ __('The guest paid :amount by bank transfer. The website cannot send that back: transfer what the guest gets back yourself, and then record it under Payments with Refund.', ['amount' => \App\Support\Money::format($toReturn, $booking->currency)]) }}

@endif
@if ($notification === \App\Enums\AdminNotification::PaymentReturned && $payment)
{{ __(':amount of a payment for this booking went back to the guest outside the website: a refund at the payment provider itself, or the guest had the payment reversed by the bank.', ['amount' => \App\Support\Money::format($payment->amount_cents, $booking->currency)]) }}

{{ __('The website has booked it as returned. While the stay is not paid in full, the check-in instructions and the door code are not sent. Check the payment at your payment provider.') }}

@endif
@if ($notification === \App\Enums\AdminNotification::SmartLockFailed)
{{ __('The smart lock did not give this stay a code: no lock chosen at the accommodation, no Seam key under Settings → Keys, or the lock did not answer. The check-in mail tells the guest they receive the code from you separately: send it yourself. As soon as the lock gives a code, the guest gets the check-in mail again with it.') }}

@elseif ($notification === \App\Enums\AdminNotification::SmartLockNotRemoved)
{{ __('This stay no longer gets in, but its code could not be taken off the smart lock. The website keeps trying every hour; to be sure, remove the code yourself in your Seam account or in the app of the lock.') }}

@endif
@if ($notification === \App\Enums\AdminNotification::Payment && $payment)
**{{ $payment->kind() }}**: {{ \App\Support\Money::format($payment->amount_cents, $booking->currency) }}

@if (! $booking->status->isConfirmed())
**{{ __('This booking is cancelled.') }}** {{ __('The guest paid anyway, and did not get a confirmation. The dates may be free for someone else: refund the payment, or check the calendar and take the booking up again with the guest.') }}

@endif
@endif
<x-mail::table>
| | |
|:--|:--|
| {{ __('Booking') }} | {{ $booking->booking_number }} |
| {{ __('Accommodation') }} | {{ $property->name }} |
| {{ __('Stay') }} | {{ $booking->arrival_date->translatedFormat('j M Y') }} – {{ $booking->departure_date->translatedFormat('j M Y') }} ({{ trans_choice('{1} 1 night|[2,*] :count nights', $booking->nights()) }}) |
| {{ __('Guest') }} | {{ $guestName }}, {{ trans_choice('{1} 1 guest|[2,*] :count guests', $booking->guests) }} |
| {{ __('Total') }} | {{ \App\Support\Money::format($booking->total_cents, $booking->currency) }} |
| {{ __('Payment') }} | {{ $booking->payment_status->getLabel() }} |
</x-mail::table>

<x-mail::button :url="$link">
{{ __('Open booking') }}
</x-mail::button>

{{ $company }}
</x-mail::message>
