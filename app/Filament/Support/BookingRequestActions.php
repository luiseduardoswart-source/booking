<?php

namespace App\Filament\Support;

use App\Engines\BookingRequestEngine;
use App\Engines\PaymentEngine;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Booking;
use App\Models\Payment;
use App\Payments\ManualProvider;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

/**
 * Answering a booking request (in the bookings list and on the booking) and
 * recording a bank transfer (at the payments and on the booking).
 */
class BookingRequestActions
{
    public static function accept(): Action
    {
        return Action::make('accept_request')
            ->label(__('Accept request'))
            ->icon(Heroicon::OutlinedHandThumbUp)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(fn (): string => trans_choice('{1} The guest receives how to pay, and has 1 day. The booking is confirmed once you record the payment.|[2,*] The guest receives how to pay, and has :count days. The booking is confirmed once you record the payment.', ManualProvider::paymentDays()))
            ->authorize(fn (Booking $record): bool => BookingResource::canEdit($record))
            ->visible(fn (Booking $record): bool => $record->awaitsApproval())
            ->action(fn (Booking $record) => self::answer(
                $record,
                fn (): bool => app(BookingRequestEngine::class)->accept($record),
                __('Request accepted'),
            ));
    }

    public static function decline(): Action
    {
        return Action::make('decline_request')
            ->label(__('Decline request'))
            ->icon(Heroicon::OutlinedHandThumbDown)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('The dates are free again and the guest is told by email.'))
            ->authorize(fn (Booking $record): bool => BookingResource::canEdit($record))
            ->visible(fn (Booking $record): bool => $record->awaitsApproval())
            ->action(fn (Booking $record) => self::answer(
                $record,
                fn (): bool => app(BookingRequestEngine::class)->decline($record),
                __('Request declined'),
            ));
    }

    /**
     * Record that a bank transfer arrived. Without $payment, it concerns the
     * payment of the table row. It needs the right to change payments, also
     * on the booking.
     */
    public static function received(string $name = 'mark_received', ?Payment $payment = null): Action
    {
        return Action::make($name)
            ->label(__('Payment received'))
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading(fn ($record): string => __('Has :amount arrived?', [
                'amount' => Money::format(($payment ?? $record)->amount_cents, ($payment ?? $record)->booking?->currency),
            ]))
            ->modalDescription(__('Only record this when the full amount is in your account. The guest is told by email, and the first payment confirms the booking.'))
            ->authorize(fn ($record): bool => PaymentResource::canEdit($payment ?? $record))
            ->visible(fn ($record): bool => ($payment ?? $record)->canBeMarkedReceived())
            ->action(function ($record) use ($payment): void {
                try {
                    app(PaymentEngine::class)->markReceived($payment ?? $record);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title($e->getMessage())->warning()->send();

                    return;
                }

                Notification::make()->title(__('Payment recorded'))->success()->send();
            });
    }

    /** @param  Closure(): bool  $answer  whether the email to the guest went out */
    private static function answer(Booking $booking, Closure $answer, string $done): void
    {
        try {
            $mailed = $answer();
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->warning()->send();

            return;
        } finally {
            // The engine answers a locked copy: without this, the page still
            // offers to accept a request that has just been answered.
            $booking->refresh();
        }

        $mailed
            ? Notification::make()->title($done)->body(__('The guest has been told by email.'))->success()->send()
            : Notification::make()->title($done)->body(__('The email to the guest could not be sent. Contact the guest yourself.'))->warning()->persistent()->send();
    }
}
