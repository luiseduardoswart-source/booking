<?php

namespace App\Models;

use App\Models\Concerns\GuardedOwnership;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PaymentType;
use App\Payments\ManualProvider;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

#[Fillable([
    'booking_id', 'type', 'status', 'amount_cents', 'deposit_part_cents',
    'provider', 'test_mode', 'provider_payment_id', 'refunded_payment_id', 'checkout_url', 'description', 'paid_at',
])]
class Payment extends Model
{
    use GuardedOwnership, LogsActivity;

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function refunds(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Payment::class, 'refunded_payment_id');
    }

    /**
     * Revenue received from these payments (paid down payments and
     * remainders), per currency of the booking: currency => cents. Amounts in
     * different currencies must not simply be added up; see
     * Money::inDefaultCurrency.
     *
     * @return array<string, int>
     */
    public static function revenuePerCurrency(Builder $query): array
    {
        return $query
            ->where('payments.status', PaymentTransactionStatus::Paid->value)
            ->whereIn('payments.type', [PaymentType::DownPayment->value, PaymentType::Balance->value])
            ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
            ->groupBy('bookings.currency')
            // A deposit paid along with the stay is not revenue.
            ->selectRaw('bookings.currency as currency, sum(payments.amount_cents - payments.deposit_part_cents) as cents')
            ->pluck('cents', 'currency')
            ->map(fn ($cents) => (int) $cents)
            ->all();
    }

    /**
     * Where the guest returns after the payment provider: signed, so nobody
     * can view other payments by changing the number, and as long-lived as
     * the booking's other links (the provider keeps this address).
     */
    public function returnUrl(): string
    {
        return $this->booking->signedLink('payment.return', ['payment' => $this]);
    }

    /**
     * The name of this payment as guest and admin see it, translated.
     */
    public function kind(): string
    {
        $kind = __($this->booking->paymentKind($this->type));

        return $this->type !== PaymentType::Deposit && $this->deposit_part_cents > 0
            ? $kind.' + '.__(PaymentType::Deposit->label())
            : $kind;
    }

    /**
     * The deposit this payment still holds: paid and not refunded. All of a
     * deposit payment, or the deposit paid along with the first payment of the
     * stay (deposit right after booking).
     */
    public function depositHeldCents(): int
    {
        if ($this->status !== PaymentTransactionStatus::Paid || $this->type === PaymentType::Refund) {
            return 0;
        }

        if ($this->type === PaymentType::Deposit) {
            return $this->remainingRefundableCents();
        }

        // No query for a payment without a deposit part (most rows in the overview).
        if ((int) $this->deposit_part_cents <= 0) {
            return 0;
        }

        return max(0, (int) $this->deposit_part_cents - (int) $this->refunds()->sum('deposit_part_cents'));
    }

    /**
     * What can still be refunded of the stay: everything left except the deposit
     * this payment holds (that has its own refund). 0 for a deposit payment.
     */
    public function stayRefundableCents(): int
    {
        return $this->type === PaymentType::Deposit
            ? 0
            : max(0, $this->remainingRefundableCents() - $this->depositHeldCents());
    }

    /**
     * Paid outside any payment provider (bank transfer). The site cannot move
     * this money: a refund is only written down, so never do one by itself.
     */
    public function isManual(): bool
    {
        return $this->provider === ManualProvider::NAME;
    }

    /** How it was paid, for people: in the admin and on the guest's receipt. */
    public function providerLabel(): string
    {
        return $this->isManual() ? __('Bank transfer') : ucfirst($this->provider);
    }

    /** Can the owner record that this money has arrived? */
    public function canBeMarkedReceived(): bool
    {
        return $this->isManual() && $this->status === PaymentTransactionStatus::Open;
    }

    public function hasOpenLink(): bool
    {
        return $this->status === PaymentTransactionStatus::Open && $this->checkout_url !== null;
    }

    /**
     * What can still be refunded of this payment: 0 if it is not paid,
     * is itself a refund, or has already been fully refunded.
     * Uses the sum from withSum('refunds', 'amount_cents') if present.
     */
    public function remainingRefundableCents(): int
    {
        if ($this->status !== PaymentTransactionStatus::Paid || $this->type === PaymentType::Refund) {
            return 0;
        }

        $alreadyBack = array_key_exists('refunds_sum_amount_cents', $this->attributes)
            ? (int) $this->refunds_sum_amount_cents
            : (int) $this->refunds()->sum('amount_cents');

        return max(0, $this->amount_cents - $alreadyBack);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'amount_cents', 'provider_payment_id', 'paid_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    protected function casts(): array
    {
        return [
            'type' => PaymentType::class,
            'status' => PaymentTransactionStatus::class,
            'paid_at' => 'datetime',
            'test_mode' => 'boolean',
        ];
    }
}
