<?php

namespace App\Payments;

use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\Setting;

/**
 * No payment provider: for owners who cannot get an account with one (most
 * ask for a registered business). Guests send a booking request, the owner
 * accepts it, and the guest pays by bank transfer (or however the owner
 * explains it). See App\Engines\BookingRequestEngine.
 *
 * The "checkout" is our own page with the owner's payment details, so every
 * payment link on the site and in the emails leads there. Nobody but the
 * owner knows whether the money arrived: they record it in the admin
 * (PaymentEngine::markReceived), and our own database is the source.
 *
 * This provider never moves money. A refund is only written down: the owner
 * transfers it. So nothing may refund such a payment automatically
 * (Payment::isManual).
 */
class ManualProvider implements PaymentProvider
{
    public const NAME = 'manual';

    /** How long the owner has to answer a request; the dates are held until then. */
    public const DEFAULT_REQUEST_HOURS = 24;

    public const MAX_REQUEST_HOURS = 72;

    /** How many days the guest has to pay an accepted request. */
    public const DEFAULT_PAYMENT_DAYS = 5;

    public const MAX_PAYMENT_DAYS = 30;

    /** Does the site work with booking requests now? */
    public static function active(): bool
    {
        return app(PaymentProvider::class) instanceof self;
    }

    /**
     * How the guest pays. One text for all languages on purpose: with a text
     * per language, a changed account number that is forgotten in one of
     * them sends a guest's money to the old account.
     */
    public static function instructions(): ?string
    {
        $text = trim((string) Setting::get('payments', 'transfer_instructions'));

        return $text === '' ? null : $text;
    }

    public static function requestHours(): int
    {
        return self::within(Setting::get('payments', 'request_hours'), self::DEFAULT_REQUEST_HOURS, self::MAX_REQUEST_HOURS);
    }

    public static function paymentDays(): int
    {
        return self::within(Setting::get('payments', 'transfer_days'), self::DEFAULT_PAYMENT_DAYS, self::MAX_PAYMENT_DAYS);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function isTestMode(): bool
    {
        return false;
    }

    public function supportsCurrency(string $currency): bool
    {
        return true;
    }

    /** The owner compares the amount themselves before recording it. */
    public function amountIsCorrect(Payment $payment): bool
    {
        return true;
    }

    public function create(Payment $payment, string $redirectUrl): ProviderPaymentResult
    {
        return new ProviderPaymentResult(
            self::NAME.'_'.$payment->id,
            $payment->booking->signedLink('payment.transfer', ['payment' => $payment->id]),
        );
    }

    public function status(Payment $payment): ProviderPaymentStatus
    {
        return match ($payment->status) {
            PaymentTransactionStatus::Paid, PaymentTransactionStatus::Refunded => ProviderPaymentStatus::Paid,
            PaymentTransactionStatus::Failed => ProviderPaymentStatus::Failed,
            PaymentTransactionStatus::Expired => ProviderPaymentStatus::Expired,
            PaymentTransactionStatus::Cancelled => ProviderPaymentStatus::Canceled,
            PaymentTransactionStatus::Open => ProviderPaymentStatus::Open,
        };
    }

    /** Only written down: the owner transfers the money. */
    public function refund(Payment $payment, int $amountCents): string
    {
        return self::NAME.'_refund_'.$payment->id.'_'.uniqid();
    }

    /** Nothing can go back without the owner writing it down here. */
    public function returnedCents(Payment $payment): int
    {
        return (int) $payment->refunds()->sum('amount_cents');
    }

    /** Nothing to close anywhere else. */
    public function cancel(Payment $payment): void {}

    private static function within(?string $value, int $default, int $maximum): int
    {
        return is_numeric($value) ? max(1, min($maximum, (int) $value)) : $default;
    }
}
