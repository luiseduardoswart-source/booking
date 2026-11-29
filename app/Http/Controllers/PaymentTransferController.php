<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Models\Payment;
use App\Payments\ManualProvider;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * The "checkout" without a payment provider: how much, with which reference
 * and how to pay (Settings > Keys > Payments). Signed, so nobody finds the
 * amounts of others. Only while there is something to pay: a paid or
 * cancelled payment leads to its status, so nobody transfers money for a
 * booking that is off.
 */
class PaymentTransferController extends Controller
{
    public function __invoke(Payment $payment): View|RedirectResponse
    {
        abort_unless($payment->isManual(), 404);

        $booking = $payment->booking;

        if (! $payment->canBeMarkedReceived() || $booking->status === BookingStatus::Cancelled) {
            return redirect()->to($payment->returnUrl());
        }

        return view('site.bookings.transfer', [
            'payment' => $payment,
            'booking' => $booking,
            // What has to arrive, not the currency the visitor browses in.
            'amount' => Money::inChargedCurrency(fn (): string => Money::format($payment->amount_cents, $booking->currency)),
            'instructions' => ManualProvider::instructions(),
            'dueDate' => $booking->awaitsFirstPayment() ? $booking->payment_due_at : null,
        ]);
    }
}
