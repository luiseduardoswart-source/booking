<?php

namespace App\Payments;

/** The payment providers by the name that is stored with every payment. */
final class PaymentProviders
{
    public static function named(?string $name): PaymentProvider
    {
        return match ($name) {
            'stripe' => new StripeProvider,
            'fake' => new FakeProvider,
            ManualProvider::NAME => new ManualProvider,
            default => new MollieProvider,
        };
    }
}
