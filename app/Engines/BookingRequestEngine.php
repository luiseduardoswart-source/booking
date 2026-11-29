<?php

namespace App\Engines;

use App\Engines\Exceptions\NothingToPayException;
use App\Enums\AdminNotification;
use App\Enums\BookingStatus;
use App\Enums\MailType;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Booking;
use App\Payments\ManualProvider;
use App\Support\AdminNotifications;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Booking requests: how guests book on a site without a payment provider
 * (App\Payments\ManualProvider).
 *
 *  1. The guest sends a request. The dates are held until the owner answers,
 *     a number of hours at most.
 *  2. The owner accepts it: the guest gets the payment details and a day to
 *     pay by. Or declines it, or does not answer in time: the dates are free
 *     again and the guest is told.
 *  3. The owner records the transfer (PaymentEngine::markReceived), and only
 *     that confirms the booking. Accepting does not: a confirmed booking
 *     gets the check-in email, with the door code.
 *
 * An accepted request that is not paid in time is never cancelled by itself:
 * a transfer can be on its way, or have arrived without being recorded. The
 * owner is told once and decides.
 */
class BookingRequestEngine
{
    public function __construct(
        private readonly BookingEngine $bookings,
        private readonly PaymentEngine $payments,
        private readonly NotificationEngine $notifications,
    ) {}

    /** Until when the owner can answer a request made now; the day of arrival at the latest. */
    public static function expiresAt(CarbonImmutable $arrival): CarbonImmutable
    {
        return CarbonImmutable::now()->addHours(ManualProvider::requestHours())->min($arrival->endOfDay());
    }

    /**
     * Accept the request and send the guest the payment details. With
     * nothing to pay now the booking is confirmed right away, like a booking
     * the owner confirms by hand. Returns whether the email went out.
     */
    public function accept(Booking $booking): bool
    {
        $booking = $this->answer($booking, function (Booking $booking): void {
            $booking->update([
                'request_expires_at' => null,
                'payment_due_at' => CarbonImmutable::today()->addDays(ManualProvider::paymentDays())->min($booking->arrival_date),
            ]);
        });

        try {
            $payment = $this->payments->createPayment($booking, PaymentType::DownPayment);
        } catch (NothingToPayException) {
            $this->bookings->transition($booking, BookingStatus::Confirmed);
            $booking->update(['payment_due_at' => null]);

            return $this->notifications->send($booking, MailType::Confirmation);
        } catch (Throwable $e) {
            // Changed to a payment provider since, and it does not answer:
            // the link in the email makes the payment when the guest opens it.
            report($e);
            $payment = null;
        }

        return $this->notifications->send($booking, MailType::RequestAccepted, $payment);
    }

    /** Decline the request: the dates are free again. Returns whether the email went out. */
    public function decline(Booking $booking): bool
    {
        $booking = $this->answer($booking, function (Booking $booking): void {
            $booking->update(['request_expires_at' => null]);
            $this->bookings->release($booking);
        });

        return $this->notifications->send($booking, MailType::RequestDeclined);
    }

    /**
     * Requests nobody answered in time, and accepted ones that were not paid
     * by their day.
     *
     * @return array{expired: int, overdue: int}
     */
    public function process(): array
    {
        $done = ['expired' => 0, 'overdue' => 0];

        $unanswered = Booking::query()
            ->where('status', BookingStatus::Pending->value)
            ->where('request_expires_at', '<', now())
            ->get();

        foreach ($unanswered as $booking) {
            try {
                // request_expires_at stays: the owner's notice says why it was cancelled.
                $booking = $this->answer($booking, fn (Booking $booking) => $this->bookings->release($booking));
                $this->notifications->send($booking, MailType::RequestDeclined);
                $done['expired']++;
            } catch (InvalidArgumentException) {
                continue; // the owner answered it this very moment
            } catch (Throwable $e) {
                report($e);
            }
        }

        $unpaid = Booking::query()
            ->where('status', BookingStatus::Pending->value)
            ->where('payment_status', PaymentStatus::Unpaid->value)
            ->whereNull('request_expires_at')
            ->whereNull('payment_overdue_at')
            ->whereDate('payment_due_at', '<', today())
            ->get();

        foreach ($unpaid as $booking) {
            $booking->update(['payment_overdue_at' => now()]);
            AdminNotifications::send(AdminNotification::PaymentOverdue, $booking);
            $done['overdue']++;
        }

        return $done;
    }

    /**
     * Give one answer to a request: the row is locked, so accepting in one
     * tab and declining in another (or the time running out) never both
     * happen.
     *
     * @param  Closure(Booking): mixed  $change
     */
    private function answer(Booking $booking, Closure $change): Booking
    {
        return DB::transaction(function () use ($booking, $change): Booking {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if (! $booking->awaitsApproval()) {
                throw new InvalidArgumentException(__('This request has already been answered.'));
            }

            $change($booking);

            return $booking;
        });
    }
}
