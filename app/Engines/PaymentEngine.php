<?php

namespace App\Engines;

use App\Engines\Exceptions\NothingToPayException;
use App\Enums\AdminNotification;
use App\Enums\BookingStatus;
use App\Enums\MailType;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PaymentType;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\ManualProvider;
use App\Payments\PaymentProvider;
use App\Payments\PaymentProviders;
use App\Payments\ProviderPaymentStatus;
use App\Support\AdminNotifications;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * All payment logic in one place. The engine talks to the provider via the
 * PaymentProvider interface and updates the payment and booking status
 * after every status change.
 */
class PaymentEngine
{
    public function __construct(
        private readonly PaymentProvider $provider,
        private readonly BookingEngine $bookings,
        private readonly NotificationEngine $notifications,
    ) {}

    /**
     * Create a payment request (down payment, balance or deposit) and return the
     * Payment with checkout URL. If a valid link already exists for
     * the same amount, that one is returned: two links side by side means
     * the guest can pay twice. Therefore the other open
     * links for the same purpose expire too.
     */
    public function createPayment(Booking $booking, PaymentType $type): Payment
    {
        if ($booking->status === BookingStatus::Cancelled) {
            throw new NothingToPayException(__('This booking has been cancelled.'));
        }

        if ($booking->awaitsApproval()) {
            throw new NothingToPayException(__('This booking request has not been accepted yet.'));
        }

        // Deposit right after booking: it goes along with the first payment of
        // the stay, in one checkout. Its own open links then expire too, so the
        // guest cannot pay the deposit twice.
        $withDeposit = $type === PaymentType::DownPayment && $booking->property?->depositAtBooking() === true;

        // Ask the provider first: an open link may have been paid or
        // expired by now, and that determines what is left to pay.
        $open = $this->validPayments($booking, [...$this->sameTarget($type), ...($withDeposit ? [PaymentType::Deposit] : [])]);

        $amountCents = match ($type) {
            PaymentType::DownPayment => $this->downPaymentCents($booking),
            PaymentType::Balance => $this->remainingAmountCents($booking),
            PaymentType::Deposit => $this->depositCents($booking),
            PaymentType::Refund => throw new InvalidArgumentException('Use refund() for refunds.'),
        };

        if ($amountCents <= 0) {
            throw new NothingToPayException(__('There is nothing to pay for this type.'));
        }

        $depositPartCents = $withDeposit ? $this->depositCents($booking) : 0;
        $amountCents += $depositPartCents;

        $existing = $open->first(
            fn (Payment $payment): bool => $payment->type === $type
                // Not a link of before the owner changed to or from bank transfer.
                && $payment->provider === $this->provider->name()
                && $payment->amount_cents === $amountCents
                && (int) $payment->deposit_part_cents === $depositPartCents
        );

        $open->reject(fn (Payment $payment): bool => $payment->is($existing))
            ->each(fn (Payment $payment) => $this->letsExpire($payment));

        if ($existing !== null) {
            return $existing;
        }

        // In one transaction: when the provider refuses (no key, a currency it
        // does not charge in), no half payment without a link stays behind.
        return DB::transaction(function () use ($booking, $type, $amountCents, $depositPartCents): Payment {
            $payment = Payment::create([
                'booking_id' => $booking->id,
                'type' => $type,
                'status' => PaymentTransactionStatus::Open,
                'amount_cents' => $amountCents,
                'deposit_part_cents' => $depositPartCents,
                'provider' => $this->provider->name(),
                // By bank transfer only the owner knows whether it was a test.
                'test_mode' => $this->provider instanceof ManualProvider ? null : $this->provider->isTestMode(),
                'description' => $depositPartCents > 0
                    ? "{$booking->paymentKind($type)} + ".PaymentType::Deposit->label()." {$booking->booking_number}"
                    : "{$booking->paymentKind($type)} {$booking->booking_number}",
            ]);

            $result = $this->provider->create(
                $payment,
                redirectUrl: $payment->returnUrl(),
            );

            $payment->update([
                'provider_payment_id' => $result->providerPaymentId,
                'checkout_url' => $result->checkoutUrl,
            ]);

            return $payment;
        });
    }

    /**
     * The provider that handles this payment: the current one, except when
     * the owner changed to or from bank transfer since. A bank transfer can
     * never be looked up or refunded at Mollie or Stripe, and the other way
     * round: without this a card refund would only be written down.
     */
    private function providerOf(Payment $payment): PaymentProvider
    {
        return $this->crossesBankTransfer($payment)
            ? PaymentProviders::named($payment->provider)
            : $this->provider;
    }

    private function crossesBankTransfer(Payment $payment): bool
    {
        return $payment->isManual() !== ($this->provider->name() === ManualProvider::NAME);
    }

    /**
     * The open links of this provider that, according to the provider, can still
     * be paid, and those of before a change to or from bank transfer. If a
     * link is unknown there (e.g. after changing a key),
     * it does not count: that must not stand in the way of a new link.
     *
     * @param  PaymentType[]  $types
     * @return Collection<int, Payment>
     */
    private function validPayments(Booking $booking, array $types): Collection
    {
        return $booking->openPayments()
            ->whereIn('type', $types)
            ->filter(fn (Payment $payment): bool => $payment->provider === $this->provider->name() || $this->crossesBankTransfer($payment))
            ->filter(function (Payment $payment): bool {
                try {
                    return $this->syncFromProvider($payment)->status === PaymentTransactionStatus::Open;
                } catch (Throwable $e) {
                    report($e);

                    return false;
                }
            });
    }

    /**
     * Down payment and balance pay for the same stay; the deposit is separate.
     *
     * @return PaymentType[]
     */
    private function sameTarget(PaymentType $type): array
    {
        return $type === PaymentType::Deposit
            ? [PaymentType::Deposit]
            : [PaymentType::DownPayment, PaymentType::Balance];
    }

    /**
     * Let all open links of a booking expire, e.g. after cancellation.
     */
    public function letsOpenPaymentsExpire(Booking $booking): void
    {
        $this->validPayments($booking, PaymentType::cases())
            ->each(fn (Payment $payment) => $this->letsExpire($payment));
    }

    /**
     * If expiring fails, the payment stays open: the link can then still
     * be paid. That must not stop the current action.
     */
    private function letsExpire(Payment $payment): void
    {
        try {
            $this->providerOf($payment)->cancel($payment);
            $payment->update(['status' => PaymentTransactionStatus::Cancelled]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Create the down payment link and return the checkout URL.
     *
     * - Nothing to pay now (no down payment asked): the booking stands as it
     *   is, the payment link follows by mail and the guest goes to the
     *   confirmation page. The same for a booking the owner made (it holds no
     *   dates) while online payment is not set up.
     * - The checkout cannot be made (provider down, amount or currency
     *   refused, or no key for a booking made on the site): that is no
     *   booking that stands. No confirmation, the hold stays so the dates
     *   come free again, and the guest gets a page to try again.
     */
    public function checkoutOrConfirmationUrl(Booking $booking): string
    {
        // Not accepted yet: nothing to pay, but certainly no booking that stands.
        if ($booking->awaitsApproval()) {
            return $booking->signedLink('bookings.confirmation');
        }

        try {
            $checkoutUrl = $this->createPayment($booking, PaymentType::DownPayment)->checkout_url;

            // A booking made on the site that holds its dates: the time counts
            // from the moment the guest goes to pay (after any ID check).
            // Never longer than twice the hold time after booking, so
            // repeating the ID check cannot hold the dates for ever.
            if ($booking->hold_until !== null) {
                $booking->update(['hold_until' => now()->addMinutes(Booking::HOLD_MINUTES)
                    ->min($booking->created_at->copy()->addMinutes(2 * Booking::HOLD_MINUTES))]);
            }

            return $checkoutUrl;
        } catch (Throwable $e) {
            // Nothing (more) to pay is not an error. Only our own exception:
            // the provider's library throws InvalidArgumentException too, for
            // a key it refuses, and that booking has not been paid.
            $nothingToPay = $e instanceof NothingToPayException;

            if (! $nothingToPay) {
                report($e);

                // A site booking never stands unpaid, also without a key: the
                // page refuses it (Property::bookableOnline), but the key can
                // disappear while the guest is booking.
                if ($this->provider->isConfigured() || $booking->hold_until !== null) {
                    return self::unavailableUrl($booking);
                }
            }

            // No online payment now: the booking stands, so it no longer expires.
            if ($booking->hold_until !== null) {
                $booking->update(['hold_until' => null]);
            }

            // No online payment now: the booking stands as it is, so the guest
            // gets the confirmation here. Not for a cancelled booking.
            if ($booking->status !== BookingStatus::Cancelled) {
                $this->notifications->sendOnce($booking, MailType::Confirmation);
            }

            return $booking->signedLink('bookings.confirmation');
        }
    }

    /** The page for a checkout that could not be made, with a button to try again. */
    public static function unavailableUrl(Booking $booking): string
    {
        return $booking->signedLink('booking.payment-unavailable');
    }

    /**
     * Fetch the current status from the provider and process it. Idempotent:
     * webhooks may arrive twice without being processed twice.
     * Used by both the webhook and the return page.
     */
    public function syncFromProvider(Payment $payment): Payment
    {
        $provider = $this->providerOf($payment);
        $providerStatus = $provider->status($payment);

        $newStatus = match ($providerStatus) {
            ProviderPaymentStatus::Paid => PaymentTransactionStatus::Paid,
            ProviderPaymentStatus::Failed => PaymentTransactionStatus::Failed,
            ProviderPaymentStatus::Expired => PaymentTransactionStatus::Expired,
            ProviderPaymentStatus::Canceled => PaymentTransactionStatus::Cancelled,
            ProviderPaymentStatus::Open => PaymentTransactionStatus::Open,
        };

        if ($payment->status === $newStatus) {
            // Nothing changed (e.g. duplicate webhook). A provider also calls
            // about a payment that stays "paid" when money went back.
            if ($newStatus === PaymentTransactionStatus::Paid) {
                $this->followReturnsOutsideTheSite($payment);
            }

            return $payment;
        }

        // Extra check: only counts as paid if the provider reports the same
        // amount in the same currency as we created. If not,
        // the payment stays as is and the admin has to look.
        if ($newStatus === PaymentTransactionStatus::Paid && ! $provider->amountIsCorrect($payment)) {
            Log::critical('Paid amount differs from the payment; not processed as paid', [
                'payment_id' => $payment->id,
                'booking_id' => $payment->booking_id,
                'provider' => $provider->name(),
            ]);

            return $payment;
        }

        return $this->process($payment, $newStatus);
    }

    /**
     * The owner records that a bank transfer has arrived in full. From there
     * on it is a payment like any other: it confirms the booking, and the
     * guest gets the confirmation with the receipt. Locked, so a double
     * click does not process it twice.
     */
    public function markReceived(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment): Payment {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if (! $payment->canBeMarkedReceived()) {
                throw new InvalidArgumentException(__('Only an open bank transfer can be recorded as received.'));
            }

            return $this->process($payment, PaymentTransactionStatus::Paid);
        });
    }

    /** Store the new status of a payment and do what follows from it. */
    private function process(Payment $payment, PaymentTransactionStatus $newStatus): Payment
    {
        $payment->status = $newStatus;

        if ($newStatus === PaymentTransactionStatus::Paid && $payment->paid_at === null) {
            $payment->paid_at = now();
        }

        $payment->save();

        if ($newStatus === PaymentTransactionStatus::Paid) {
            $this->applyPaymentToBooking($payment->booking);
            $booking = $payment->booking->refresh();

            // Paid on a booking that was cancelled meanwhile (its payment link
            // could not be closed): the money is booked, but the guest gets no
            // confirmation for dates that are free again. The owner's payment
            // notice says the booking is cancelled (admin-notification).
            if (! $booking->status->isConfirmed()) {
                return $payment;
            }

            // The first paid stay payment confirms the booking: only now the
            // confirmation goes out (any ID check came before the payment), and
            // it names this payment and carries its receipt. Later payments
            // get their own "payment received", so one email per payment.
            $confirmed = $payment->type !== PaymentType::Deposit
                && $this->notifications->sendOnce($booking, MailType::Confirmation, $payment);

            if (! $confirmed) {
                $this->notifications->send($booking, MailType::PaymentReceived, $payment);
            }

            // Deposit right after booking: the request goes out as soon as the stay
            // is paid for (the payment page shows the button as well).
            if ($payment->type !== PaymentType::Deposit && $this->depositDueNow($booking)) {
                $this->notifications->sendOnce($booking, MailType::Deposit);
            }
        }

        return $payment;
    }

    /**
     * Refund the deposit a payment holds: a deposit payment, or the deposit
     * part of a first payment that included it.
     */
    public function refundDeposit(Payment $payment): Payment
    {
        return $this->refund($payment, null, deposit: true);
    }

    /**
     * Refund (part of) a paid payment. Without $deposit only the stay part: a
     * deposit paid along with the stay has its own refund (refundDeposit), so
     * it is never refunded as if it were the stay, or the other way round.
     */
    public function refund(Payment $payment, ?int $amountCents = null, bool $deposit = false): Payment
    {
        // The payment stays locked until the refund row is there. A webhook that
        // asks the provider what went back (followReturnsOutsideTheSite) waits
        // for it, and so never takes this refund for one made outside the site.
        $refund = DB::transaction(fn (): Payment => $this->refundLocked(
            Payment::query()->lockForUpdate()->findOrFail($payment->id), $amountCents, $deposit,
        ));

        $this->applyPaymentToBooking($payment->booking);

        return $refund;
    }

    private function refundLocked(Payment $payment, ?int $amountCents, bool $deposit): Payment
    {
        if ($payment->status !== PaymentTransactionStatus::Paid) {
            throw new InvalidArgumentException(__('Only paid payments can be refunded.'));
        }

        $deposit = $deposit || $payment->type === PaymentType::Deposit;
        $maximum = $deposit ? $payment->depositHeldCents() : $payment->stayRefundableCents();

        if ($maximum <= 0) {
            throw new InvalidArgumentException(__('This payment has already been fully refunded.'));
        }

        $amountCents ??= $maximum;

        if ($amountCents <= 0 || $amountCents > $maximum) {
            throw new InvalidArgumentException(__('At most :amount of this payment can still be refunded.', ['amount' => Money::format($maximum, $payment->booking?->currency)]));
        }

        $provider = $this->providerOf($payment);
        $refundId = $provider->refund($payment, $amountCents);

        return Payment::create([
            'booking_id' => $payment->booking_id,
            'type' => PaymentType::Refund,
            'status' => PaymentTransactionStatus::Refunded,
            'amount_cents' => $amountCents,
            'deposit_part_cents' => $deposit ? $amountCents : 0,
            'provider' => $provider->name(),
            'test_mode' => $payment->test_mode,
            'provider_payment_id' => $refundId,
            'refunded_payment_id' => $payment->id,
            'description' => "Refund of {$payment->description}",
            'paid_at' => now(),
        ]);
    }

    /**
     * Money can go back to the guest outside this site: the owner refunds at
     * the provider itself, or the guest has the payment reversed by the bank
     * (chargeback). The provider keeps calling the payment "paid".
     *
     * We ask the provider what went back in total and keep one refund row
     * (without a provider id) for the part we did not refund ourselves. The
     * stay is then no longer paid in full, so the check-in instructions and
     * the door code wait (Booking::owesBalance), and the owner is told. If
     * the bank later decides for the owner, the row goes again.
     */
    private function followReturnsOutsideTheSite(Payment $payment): void
    {
        try {
            $returned = $this->providerOf($payment)->returnedCents($payment);
        } catch (Throwable $e) {
            report($e); // the next webhook asks again

            return;
        }

        [$changed, $more] = DB::transaction(function () use ($payment, $returned): array {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            $throughTheSite = (int) $payment->refunds()->whereNotNull('provider_payment_id')->sum('amount_cents');
            $known = (int) $payment->refunds()->whereNull('provider_payment_id')->sum('amount_cents');
            $outside = max(0, min($returned, $payment->amount_cents) - $throughTheSite);

            if ($outside === $known) {
                return [false, null];
            }

            $payment->refunds()->whereNull('provider_payment_id')->get()->each->delete();

            if ($outside === 0) {
                return [true, null];
            }

            $row = Payment::create([
                'booking_id' => $payment->booking_id,
                'type' => PaymentType::Refund,
                'status' => PaymentTransactionStatus::Refunded,
                'amount_cents' => $outside,
                // A first payment that carried the deposit: the stay first, the rest is deposit.
                'deposit_part_cents' => $payment->type === PaymentType::Deposit
                    ? $outside
                    : max(0, $outside - $payment->stayRefundableCents()),
                'provider' => $this->providerOf($payment)->name(),
                'test_mode' => $payment->test_mode,
                'refunded_payment_id' => $payment->id,
                'description' => "Returned outside the website: {$payment->description}",
                'paid_at' => now(),
            ]);

            return [true, $outside > $known ? $row : null];
        });

        if ($changed) {
            $this->applyPaymentToBooking($payment->booking);
        }

        if ($more !== null) {
            Log::warning('A payment was returned to the guest outside the website', ['payment_id' => $payment->id, 'booking_id' => $payment->booking_id, 'cents' => $more->amount_cents]);
            AdminNotifications::send(AdminNotification::PaymentReturned, $payment->booking, $more);
        }
    }

    /**
     * Amount still outstanding: total minus everything already paid
     * (the deposit does not count towards the total).
     */
    public function remainingAmountCents(Booking $booking): int
    {
        return $booking->paymentOverview()['outstanding'];
    }

    /**
     * The down payment, as long as nothing has been paid that has not been refunded.
     */
    private function downPaymentCents(Booking $booking): int
    {
        return $this->paidAmountCents($booking) > 0 ? 0 : $booking->down_payment_cents;
    }

    /**
     * The deposit, as long as there is no paid deposit that has not been refunded
     * (separately or along with the stay).
     */
    private function depositCents(Booking $booking): int
    {
        return $booking->depositHeldCents() > 0 ? 0 : (int) $booking->deposit_cents;
    }

    private function paidAmountCents(Booking $booking): int
    {
        $overview = $booking->paymentOverview();

        return $overview['paid'] - $overview['refunded'];
    }

    /**
     * Should the guest pay the deposit now? When the accommodation collects it
     * right after booking, the booking is confirmed and the deposit is still open.
     */
    public function depositDueNow(Booking $booking): bool
    {
        return $booking->property?->depositAtBooking() === true
            && $booking->status->isConfirmed()
            && $this->depositCents($booking) > 0;
    }

    /**
     * Update the booking's payment status and move the booking status along.
     */
    private function applyPaymentToBooking(Booking $booking): void
    {
        $booking->refresh();
        $paidCents = $this->paidAmountCents($booking);

        $booking->payment_status = match (true) {
            $paidCents <= 0 && $booking->payments()->where('type', PaymentType::Refund->value)->exists() => PaymentStatus::Refunded,
            $paidCents >= $booking->total_cents => PaymentStatus::Paid,
            $paidCents > 0 => PaymentStatus::DownPaymentPaid,
            default => PaymentStatus::Unpaid,
        };
        $booking->save();

        // Move the booking status along: the first payment confirms the booking,
        // full payment sets it to paid.
        if ($paidCents > 0 && $booking->status->canTransitionTo(BookingStatus::Confirmed)) {
            $this->bookings->transition($booking, BookingStatus::Confirmed);
        }

        if ($paidCents >= $booking->total_cents
            && $booking->status->canTransitionTo(BookingStatus::Paid)) {
            $this->bookings->transition($booking, BookingStatus::Paid);
        }
    }
}
