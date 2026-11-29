<?php

namespace Tests\Feature;

use App\Engines\BookingEngine;
use App\Engines\PaymentEngine;
use App\Enums\BookingStatus;
use App\Enums\MailType;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PaymentType;
use App\Enums\UserRole;
use App\Filament\Resources\Properties\Pages\EditProperty;
use App\Mail\BookingMail;
use App\Models\Booking;
use App\Models\Property;
use App\Models\Setting;
use App\Models\User;
use App\Payments\FakeProvider;
use App\Payments\PaymentProvider;
use App\Payments\ProviderPaymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The deposit is a separate payment, never part of the price. The owner
 * chooses when the guest pays it: right after booking, or a number of days
 * before arrival.
 */
class DepositMomentTest extends TestCase
{
    use RefreshDatabase;

    private FakeProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        $this->provider = new FakeProvider;
        $this->app->instance(PaymentProvider::class, $this->provider);
        Setting::set('payments', 'provider', 'fake');
    }

    private function accommodation(array $extra = []): Property
    {
        static $counter = 0;
        $counter++;

        return Property::create([
            'name' => 'Strandhuis', 'slug' => "strandhuis-{$counter}", 'type' => 'holiday_home',
            'max_guests' => 4, 'active' => true, 'base_price_cents' => 10000, 'deposit_cents' => 25000, ...$extra,
        ]);
    }

    private function booking(Property $accommodation, int $arrivalInDays = 60): Booking
    {
        return app(BookingEngine::class)->create(
            $accommodation,
            CarbonImmutable::today()->addDays($arrivalInDays),
            CarbonImmutable::today()->addDays($arrivalInDays + 3),
            2,
            ['name' => 'Jan Jansen', 'email' => 'jan@example.com'],
        );
    }

    private function depositRequested(Booking $booking): bool
    {
        return Mail::queued(BookingMail::class, fn (BookingMail $mail) => $mail->booking->is($booking) && $mail->type === MailType::Deposit)->isNotEmpty();
    }

    /** The guest pays the down payment and comes back to the payment page. */
    private function payStay(Booking $booking)
    {
        $payment = app(PaymentEngine::class)->createPayment($booking, PaymentType::DownPayment);
        $this->provider->setStatus($payment->provider_payment_id, ProviderPaymentStatus::Paid);

        return $this->get($payment->returnUrl())->assertOk();
    }

    public function test_the_deposit_is_a_separate_notice_on_the_booking_form(): void
    {
        $before = $this->accommodation(['deposit_moment' => 'before_arrival', 'deposit_days_before_arrival' => 7]);
        $atBooking = $this->accommodation(['deposit_moment' => 'booking']);
        $dates = '?arrival='.today()->addDays(60)->toDateString().'&departure='.today()->addDays(63)->toDateString().'&guests=2';

        $this->get("/{$before->slug}/book{$dates}")->assertOk()
            ->assertSee(trans_choice('{0} The deposit of :amount is not part of the price. You pay it separately on the day of arrival and get it back after your stay.|{1} The deposit of :amount is not part of the price. You pay it separately, 1 day before arrival, and get it back after your stay.|[2,*] The deposit of :amount is not part of the price. You pay it separately, :count days before arrival, and get it back after your stay.', 7, ['amount' => '€ 250,00']));
        // 3 nights of €100 = €300, 30% down payment = €90, plus the €250 deposit now.
        $this->get("/{$atBooking->slug}/book{$dates}")->assertOk()
            ->assertSee(__('The deposit of :amount is not part of the price, but you pay it now together with your booking. You get it back after your stay.', ['amount' => '€ 250,00']))
            ->assertSee(__('To pay now'))
            ->assertSee('€ 340,00');
    }

    /**
     * Without a down payment nothing is paid when booking, not even a deposit
     * "right after booking": that request goes out once the booking is
     * confirmed. The pages and the email say the same.
     */
    public function test_without_a_down_payment_nothing_says_the_guest_pays_when_booking(): void
    {
        $accommodation = $this->accommodation(['deposit_moment' => 'booking', 'down_payment_percentage' => 0]);
        $stay = ['arrival' => today()->addDays(60)->toDateString(), 'departure' => today()->addDays(63)->toDateString(), 'guests' => 2];
        $form = "/{$accommodation->slug}/book";
        $note = 'The deposit of :amount is not part of the price. You pay it separately once your booking is confirmed: you receive a link by email. You get it back after your stay.';

        $this->get($form.'?'.http_build_query($stay))->assertOk()
            ->assertSee(__('Confirm booking'))
            ->assertSee(__('You do not pay anything now.'))
            ->assertSee(__($note, ['amount' => '€ 250,00']))
            ->assertDontSee(__('To pay now'))
            ->assertDontSee(__('Confirm and pay down payment (:amount)', ['amount' => '€ 250,00']))
            ->assertDontSee(__('You will be redirected to our secure payment environment.'));

        $confirmation = $this->post($form, [...$stay, 'name' => 'Jan Jansen', 'email' => 'jan@example.com', 'terms' => '1'])
            ->assertRedirectContains('/confirmation')->headers->get('Location');
        $booking = Booking::sole();
        $this->assertSame(0, $booking->payments()->count());
        $this->get($confirmation)->assertOk()->assertDontSee('€ 0,00');

        $mail = Mail::queued(BookingMail::class, fn (BookingMail $mail) => $mail->type === MailType::Confirmation)->sole();
        $this->assertStringNotContainsString('0,00.', strip_tags($mail->render()));

        // And so it happens.
        $this->assertFalse($this->depositRequested($booking));
        $booking->update(['status' => BookingStatus::Confirmed]);
        $this->artisan('mails:send-scheduled')->assertSuccessful();
        $this->assertTrue($this->depositRequested($booking));

        // The same with booking requests, where accepting asks for no payment.
        $this->app->instance(PaymentProvider::class, new \App\Payments\ManualProvider);
        $later = ['arrival' => today()->addDays(90)->toDateString(), 'departure' => today()->addDays(93)->toDateString(), 'guests' => 2];
        $this->get($form.'?'.http_build_query($later))->assertOk()
            ->assertSee(__('Send booking request'))
            ->assertSee(__($note, ['amount' => '€ 250,00']))
            ->assertDontSee(__('To pay after we accept'));

        // With a down payment, the page, the confirmation and the email do name it.
        $this->app->instance(PaymentProvider::class, $this->provider);
        $accommodation->update(['down_payment_percentage' => 30]);
        $this->get($form.'?'.http_build_query($later))->assertOk()
            ->assertSee(__('Confirm and pay down payment (:amount)', ['amount' => '€ 340,00']))
            ->assertSee(__('You will be redirected to our secure payment environment.'));
        $paid = $this->booking($accommodation->refresh(), 120);
        $this->get($paid->signedLink('bookings.confirmation'))->assertOk()->assertSee('€ 90,00');
        $this->assertStringContainsString(
            __('The down payment is :amount.', ['amount' => '€ 90,00']),
            strip_tags((new BookingMail($paid, MailType::Confirmation))->render()),
        );
    }

    public function test_right_after_booking_the_deposit_goes_in_the_same_checkout(): void
    {
        $booking = $this->booking($this->accommodation(['deposit_moment' => 'booking']));

        // The thank-you page names both parts of the payment.
        $this->payStay($booking)
            ->assertDontSee(__('Pay the deposit'))
            ->assertSee(mb_strtolower(__('Down payment').' + '.__('Deposit')));

        // One payment: the down payment plus the deposit.
        $payment = $booking->payments()->sole();
        $this->assertSame(PaymentType::DownPayment, $payment->type);
        $this->assertSame(9000 + 25000, $payment->amount_cents);
        $this->assertSame(25000, $payment->deposit_part_cents);
        $this->assertSame(PaymentTransactionStatus::Paid, $payment->status);

        // The deposit is not part of what the stay costs: €90 of €300 paid, €210 to go.
        $booking->refresh();
        $this->assertSame(['paid' => 9000, 'refunded' => 0, 'outstanding' => 21000], $booking->paymentOverview());
        $this->assertSame(\App\Enums\PaymentStatus::DownPaymentPaid, $booking->payment_status);
        $this->assertSame(25000, $booking->depositHeldCents());
        // Revenue on the dashboard: only the stay.
        $this->assertSame(['EUR' => 9000], \App\Models\Payment::revenuePerCurrency(\App\Models\Payment::query()));

        // No separate deposit request any more, also not from the daily run.
        $this->artisan('mails:send-scheduled')->assertSuccessful();
        $this->assertFalse($this->depositRequested($booking));
    }

    public function test_the_deposit_part_is_refunded_on_its_own(): void
    {
        $booking = $this->booking($this->accommodation(['deposit_moment' => 'booking']));
        $this->payStay($booking);
        $payment = $booking->payments()->sole();

        // Refunding the stay never touches the deposit, and the other way round.
        $this->assertSame(9000, $payment->stayRefundableCents());

        $refund = app(PaymentEngine::class)->refundDeposit($payment);

        $this->assertSame(25000, $refund->amount_cents);
        $this->assertSame(25000, $refund->deposit_part_cents);
        $this->assertSame([['payment' => $payment->provider_payment_id, 'amount_cents' => 25000]], $this->provider->refunds);
        $this->assertSame(0, $payment->refresh()->depositHeldCents());
        $this->assertSame(9000, $payment->stayRefundableCents());
        $this->assertSame(['paid' => 9000, 'refunded' => 0, 'outstanding' => 21000], $booking->refresh()->paymentOverview());
        $this->assertSame(\App\Enums\PaymentStatus::DownPaymentPaid, $booking->payment_status);
    }

    public function test_after_departure_the_deposit_part_is_refunded_automatically(): void
    {
        $booking = $this->booking($this->accommodation(['deposit_moment' => 'booking', 'deposit_auto_refund' => true, 'deposit_days_after_departure' => 2]), 5);
        $this->payStay($booking);

        $this->travel(5 + 3 + 2)->days();
        $this->artisan('deposits:process')->assertSuccessful();

        $this->assertSame([25000], array_column($this->provider->refunds, 'amount_cents'));
        $this->assertSame(0, $booking->refresh()->depositHeldCents());

        // Once is enough.
        $this->artisan('deposits:process')->assertSuccessful();
        $this->assertCount(1, $this->provider->refunds);
    }

    public function test_before_arrival_nothing_happens_at_the_first_payment(): void
    {
        $booking = $this->booking($this->accommodation(['deposit_moment' => 'before_arrival', 'deposit_days_before_arrival' => 7]));

        $this->payStay($booking)->assertDontSee(__('Pay the deposit'));

        $this->assertFalse($this->depositRequested($booking));
    }

    public function test_the_daily_run_catches_bookings_confirmed_by_hand(): void
    {
        Property::master()->update(['deposit_moment' => 'before_arrival', 'deposit_days_before_arrival' => 7]);
        $atBooking = $this->booking($this->accommodation(['deposit_moment' => 'booking']), 60);
        $before = $this->booking($this->accommodation(), 60);
        $atBooking->update(['status' => BookingStatus::Confirmed]);
        $before->update(['status' => BookingStatus::Confirmed]);

        $this->artisan('mails:send-scheduled')->assertSuccessful();

        $this->assertTrue($this->depositRequested($atBooking));
        $this->assertFalse($this->depositRequested($before));
    }

    public function test_an_accommodation_follows_the_moment_of_the_default(): void
    {
        Property::master()->update(['deposit_moment' => 'booking']);

        $this->assertTrue($this->accommodation()->depositAtBooking());
        $this->assertFalse($this->accommodation(['deposit_moment' => 'before_arrival'])->depositAtBooking());
    }

    public function test_the_days_field_only_shows_when_the_deposit_comes_before_arrival(): void
    {
        $accommodation = $this->accommodation();

        Livewire::actingAs(User::factory()->create(['role' => UserRole::Administrator]))
            ->test(EditProperty::class, ['record' => $accommodation->getKey()])
            ->fillForm(['deposit_moment' => 'booking'])
            ->assertFormFieldIsHidden('deposit_days_before_arrival')
            ->fillForm(['deposit_moment' => 'before_arrival'])
            ->assertFormFieldIsVisible('deposit_days_before_arrival')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('before_arrival', $accommodation->refresh()->deposit_moment);
    }
}
