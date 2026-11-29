<x-site-layout :title="__('How to pay')" :property="$booking->property">
    <div class="mx-auto max-w-2xl px-4 py-12">
        <div class="rounded-2xl border border-stone-200 bg-white p-8 shadow-sm">
            <h1 class="text-2xl font-bold text-stone-900">{{ __('How to pay') }}</h1>
            <p class="mt-2 text-stone-600">{{ __('Booking :number', ['number' => $booking->booking_number]) }} · {{ $booking->property?->localized('name') }}</p>

            <dl class="mt-6 grid gap-4 rounded-xl border border-stone-200 bg-stone-50 p-5 sm:grid-cols-2">
                <div>
                    <dt class="text-sm text-stone-500">{{ $payment->kind() }}</dt>
                    <dd class="text-lg font-semibold text-stone-900">{{ $amount }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-stone-500">{{ __('Reference') }}</dt>
                    <dd class="text-lg font-semibold text-stone-900">{{ $booking->booking_number }}</dd>
                </div>
                @if ($dueDate)
                    <div class="sm:col-span-2">
                        <dt class="text-sm text-stone-500">{{ __('Pay by') }}</dt>
                        <dd class="font-semibold text-stone-900">{{ $dueDate->translatedFormat('l j F Y') }}</dd>
                    </div>
                @endif
            </dl>

            @if ($instructions)
                <div class="mt-6 whitespace-pre-line break-words text-stone-800">{{ $instructions }}</div>
            @else
                <p class="mt-6 text-stone-800">{{ __('Reply to our email and we will send you the payment details.') }}</p>
            @endif

            <p class="mt-6 text-sm text-stone-600">{{ __('Always add the reference, so we can find your payment. Any bank costs are for you: the full amount has to arrive. You receive a confirmation by email as soon as it has; a bank transfer can take a few days.') }}</p>
            <p class="mt-2 text-sm text-stone-600">{{ __('These details are only on this page. Do you get an email or message with a different account? Do not pay, and contact us.') }}</p>
        </div>
    </div>
</x-site-layout>
