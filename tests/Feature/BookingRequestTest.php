<?php

namespace Tests\Feature;

use App\Engines\BookingEngine;
use App\Engines\BookingRequestEngine;
use App\Engines\Exceptions\NothingToPayException;
use App\Engines\PaymentEngine;
use App\Enums\AdminNotification;
use App\Enums\BookingStatus;
use App\Enums\IdentityStatus;
use App\Enums\MailType;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PaymentType;
use App\Enums\UserRole;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Bookings\Pages\EditBooking;
use App\Filament\Resources\Bookings\Pages\ListBookings;
use App\Filament\Resources\Payments\Pages\ManagePayments;
use App\Filament\Widgets\FinishInstallation;
use App\Mail\AdminNotificationMail;
use App\Mail\BookingMail;
use App\Mail\DepositReminderMail;
use App\Models\Booking;
use App\Models\Coupon;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Setting;
use App\Models\User;
use App\Payments\FakeProvider;
use App\Payments\ManualProvider;
use App\Payments\PaymentProvider;
use App\Support\Access;
use App\Support\AdminLanguages;
use App\Support\GuestAccess;
use App\Support\Money;
use App\Support\TestBookingsCleaner;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A site without a payment provider: the guest sends a request, the owner
 * accepts or declines it, the guest pays by bank transfer, and only the
 * payment the owner records confirms the booking.
 */
class BookingRequestTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        $this->useProvider('manual');
        Setting::set('payments', 'transfer_instructions', "J. Owner\nBancolombia 123-456");
        Setting::set('company', 'name', 'Casa Cartagena');
        Setting::set('company', 'email', 'owner@example.com');

        $this->property = Property::create([
            'name' => 'Beach house', 'slug' => 'beach-house', 'type' => 'holiday_home',
            'max_guests' => 4, 'active' => true, 'base_price_cents' => 10000, 'down_payment_percentage' => 30,
        ]);
    }

    private function useProvider(string $name): void
    {
        Setting::set('payments', 'provider', $name);

        foreach ([PaymentProvider::class, PaymentEngine::class, BookingRequestEngine::class] as $class) {
            $this->app->forgetInstance($class);
        }
    }

    private function owner(): User
    {
        return User::factory()->create(['role' => UserRole::Administrator]);
    }

    private function send(int $daysAhead = 40, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->post('/beach-house/book', [
            'arrival' => today()->addDays($daysAhead)->toDateString(),
            'departure' => today()->addDays($daysAhead + 3)->toDateString(),
            'guests' => 2, 'name' => 'Jan Jansen', 'email' => 'jan@example.com', 'terms' => '1',
            ...$extra,
        ]);
    }

    private function request(int $daysAhead = 40, array $extra = []): Booking
    {
        $this->send($daysAhead, $extra)->assertSessionHasNoErrors()->assertRedirect();

        return Booking::query()->latest('id')->first();
    }

    private function accepted(int $daysAhead = 40): Booking
    {
        $booking = $this->request($daysAhead);
        $this->assertTrue(app(BookingRequestEngine::class)->accept($booking));

        return $booking->refresh();
    }

    /** @return Collection<int, BookingMail> */
    private function mailed(MailType $type): Collection
    {
        return Mail::queued(BookingMail::class, fn (BookingMail $mail) => $mail->type === $type);
    }

    /** @return Collection<int, AdminNotificationMail> */
    private function notices(AdminNotification $notification): Collection
    {
        return Mail::sent(AdminNotificationMail::class, fn (AdminNotificationMail $mail) => $mail->notification === $notification);
    }

    public function test_the_guest_sends_a_request_and_nothing_can_be_paid_yet(): void
    {
        $this->get('/en/beach-house')->assertOk()->assertSee('Request to book');
        $this->get('/beach-house/book?'.http_build_query([
            'arrival' => today()->addDays(40)->toDateString(), 'departure' => today()->addDays(43)->toDateString(), 'guests' => 2,
        ]))->assertOk()->assertSee(__('Send booking request'))->assertDontSee(__('You will be redirected to our secure payment environment.'));

        $booking = $this->request();

        $this->assertTrue($booking->awaitsApproval());
        $this->assertSame(BookingStatus::Pending, $booking->status);
        $this->assertNull($booking->hold_until);
        $this->assertEqualsWithDelta(now()->addHours(24)->timestamp, $booking->request_expires_at->timestamp, 5);
        $this->assertCount(1, $this->mailed(MailType::RequestReceived));
        $this->assertCount(0, $this->mailed(MailType::Confirmation));
        $this->assertCount(1, $this->notices(AdminNotification::NewRequest));
        $this->assertCount(0, $this->notices(AdminNotification::NewBooking));
        $this->assertSame(0, Payment::count());

        // The dates are held: nobody else can ask for them.
        $this->send()->assertSessionHasErrors('availability');

        // Neither the payment link nor My booking leads to a payment.
        $confirmation = $this->get($booking->paymentLink(PaymentType::DownPayment))->assertRedirect()->headers->get('Location');
        $this->get($confirmation)->assertOk()->assertSee(__('Thank you for your request!'));
        $this->get(GuestAccess::bookingUrl($booking))->assertOk()
            ->assertSee(__('Your request is waiting for our answer. You do not pay anything yet.'))
            ->assertDontSee('/pay/', false);
        $this->assertSame(0, Payment::count());
    }

    public function test_the_pages_only_say_pay_now_with_a_payment_provider(): void
    {
        $this->property->update(['deposit_cents' => 20000, 'deposit_moment' => Property::DEPOSIT_AT_BOOKING]);
        $form = '/beach-house/book?'.http_build_query([
            'arrival' => today()->addDays(40)->toDateString(), 'departure' => today()->addDays(43)->toDateString(), 'guests' => 2,
        ]);
        $now = [
            '/en/beach-house' => ['Due now (down payment)', 'Secure online payment'],
            $form => ['Complete your booking', 'To pay now', 'The deposit of :amount is not part of the price, but you pay it now together with your booking. You get it back after your stay.'],
        ];
        $later = [
            '/en/beach-house' => ['Down payment, after we accept', 'Pay after we accept'],
            $form => ['Request to book', 'To pay after we accept', 'The deposit of :amount is not part of the price, but you pay it together with your first payment. You get it back after your stay.'],
        ];

        foreach (['manual' => [$later, $now], 'fake' => [$now, $later]] as $provider => [$shown, $hidden]) {
            $this->useProvider($provider);

            foreach ($shown as $address => $texts) {
                $page = $this->get($address)->assertOk();
                $amount = ['amount' => Money::format(20000, 'EUR')];

                foreach ($texts as $text) {
                    $page->assertSee(__($text, $amount));
                }
                foreach ($hidden[$address] as $text) {
                    $page->assertDontSee(__($text, $amount));
                }
            }

            // 30% of 3 nights of 100, plus the deposit.
            $page->assertSee(Money::format(29000, 'EUR'));
        }

        // Without the deposit, the button no longer says the amount of the
        // first payment, so the summary does.
        $this->property->update(['deposit_cents' => 0]);
        $this->useProvider('manual');
        $this->get($form)->assertOk()->assertSee(__('To pay after we accept'))->assertSee(Money::format(9000, 'EUR'));
    }

    public function test_a_request_is_never_confirmed_behind_the_owners_back(): void
    {
        $this->property->update(['id_required' => true, 'id_moment' => Property::ID_BEFORE_PAYMENT]);
        $booking = $this->request();

        // Not through the ID check either (it would cost the owner money as well).
        $this->get($booking->signedLink('identity.start'))->assertRedirectContains('/confirmation');
        $booking->update(['identity_status' => IdentityStatus::Verified]);
        app(PaymentEngine::class)->checkoutOrConfirmationUrl($booking);

        // Nor by whoever asks the engine directly, like the webhook after an ID check.
        try {
            app(PaymentEngine::class)->createPayment($booking, PaymentType::DownPayment);
            $this->fail('A request that is not accepted could be paid');
        } catch (NothingToPayException) {
            $this->assertSame(0, Payment::count());
        }

        $this->assertTrue($booking->refresh()->awaitsApproval());
        $this->assertCount(0, $this->mailed(MailType::Confirmation));
        $this->assertSame(0, Payment::count());
    }

    public function test_accepting_sends_how_to_pay_but_only_the_payment_confirms(): void
    {
        Setting::set('payments', 'transfer_days', '7');
        $booking = $this->accepted();

        $this->assertSame(BookingStatus::Pending, $booking->status);
        $this->assertTrue($booking->awaitsFirstPayment());
        $this->assertSame(today()->addDays(7)->toDateString(), $booking->payment_due_at->toDateString());

        // The email has the link, never the account itself.
        $mail = $this->mailed(MailType::RequestAccepted)->sole()->render();
        $this->assertStringContainsString('/pay/down_payment', $mail);
        $this->assertStringNotContainsString('Bancolombia', $mail);

        $payment = $booking->payments()->sole();
        $this->assertTrue($payment->canBeMarkedReceived());
        $this->assertSame($booking->down_payment_cents, $payment->amount_cents);
        $this->assertNull($payment->test_mode);

        $page = $this->get($booking->paymentLink(PaymentType::DownPayment))->assertRedirect()->headers->get('Location');
        $this->get($page)->assertOk()
            ->assertSee('Bancolombia 123-456')
            ->assertSee($booking->booking_number)
            ->assertSee($booking->payment_due_at->translatedFormat('l j F Y'));
        $this->get(route('payment.transfer', $payment))->assertForbidden();

        // Days before arrival, not paid: no check-in email, so no door code.
        $this->travelTo($booking->arrival_date->subDays(2)->setTime(9, 0));
        $this->artisan('mails:send-scheduled')->assertSuccessful();
        $this->assertCount(0, $this->mailed(MailType::Checkin));
        $this->travelBack();

        app(PaymentEngine::class)->markReceived($payment);

        $booking->refresh();
        $this->assertSame(BookingStatus::Confirmed, $booking->status);
        $this->assertSame(PaymentStatus::DownPaymentPaid, $booking->payment_status);
        $this->assertFalse($booking->awaitsFirstPayment());
        $this->assertTrue($this->mailed(MailType::Confirmation)->sole()->payment->is($payment));

        // Once is enough, and the page no longer shows where to pay.
        try {
            app(PaymentEngine::class)->markReceived($payment);
            $this->fail('Recorded twice');
        } catch (InvalidArgumentException) {
            $this->assertCount(1, $this->mailed(MailType::Confirmation));
        }
        $this->get($page)->assertRedirect()->assertDontSee('Bancolombia');

        // The balance goes the same way.
        $balance = $this->get($booking->paymentLink(PaymentType::Balance))->assertRedirect()->headers->get('Location');
        $this->get($balance)->assertOk()->assertSee('Bancolombia 123-456');
        app(PaymentEngine::class)->markReceived($booking->payments()->where('type', PaymentType::Balance->value)->sole());
        $this->assertSame(BookingStatus::Paid, $booking->refresh()->status);

        // Paid in full: now the check-in email does go out.
        $this->travelTo($booking->arrival_date->subDays(2)->setTime(9, 0));
        $this->artisan('mails:send-scheduled')->assertSuccessful();
        $this->assertCount(1, $this->mailed(MailType::Checkin));
    }

    public function test_declining_frees_the_dates_and_the_coupon_and_tells_the_guest(): void
    {
        $coupon = Coupon::create(['code' => 'SPRING', 'type' => 'percent', 'value' => 10, 'active' => true]);
        $booking = $this->request(extra: ['coupon' => 'SPRING']);
        $this->assertSame(1, $coupon->refresh()->used_count);

        app(BookingRequestEngine::class)->decline($booking);

        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertSame(0, $coupon->refresh()->used_count);
        $this->assertCount(1, $this->mailed(MailType::RequestDeclined));

        // One answer only.
        try {
            app(BookingRequestEngine::class)->accept($booking);
            $this->fail('Accepted after declining');
        } catch (InvalidArgumentException) {
            $this->assertCount(0, $this->mailed(MailType::RequestAccepted));
        }

        $this->request();
        $this->assertSame(2, Booking::count());
    }

    public function test_an_unanswered_request_closes_by_itself(): void
    {
        $booking = $this->request();

        $this->travel(23)->hours();
        $this->artisan('requests:process')->assertSuccessful();
        $this->artisan('bookings:release-unpaid')->assertSuccessful();
        $this->assertTrue($booking->refresh()->awaitsApproval());

        $this->travel(2)->hours();
        $this->artisan('requests:process')->assertSuccessful();
        $this->artisan('requests:process')->assertSuccessful();

        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertCount(1, $this->mailed(MailType::RequestDeclined));
        $this->assertStringContainsString(
            e(__('Closed automatically: this request was not answered in time. The guest has been told.', [], AdminLanguages::default())),
            $this->notices(AdminNotification::Cancellation)->sole()->render(),
        );
    }

    public function test_an_accepted_request_that_is_not_paid_is_reported_once_and_never_cancelled(): void
    {
        $booking = $this->accepted();

        // On the last day itself the guest can still pay.
        $this->travelTo($booking->payment_due_at->setTime(20, 0));
        $this->artisan('requests:process')->assertSuccessful();
        $this->assertCount(0, $this->notices(AdminNotification::PaymentOverdue));

        $this->travelTo($booking->payment_due_at->addDay()->setTime(8, 0));
        $this->artisan('requests:process')->assertSuccessful();
        $this->artisan('requests:process')->assertSuccessful();

        $this->assertCount(1, $this->notices(AdminNotification::PaymentOverdue));
        $this->assertTrue($booking->refresh()->awaitsFirstPayment());

        // A late transfer still confirms it.
        app(PaymentEngine::class)->markReceived($booking->payments()->sole());
        $this->assertSame(BookingStatus::Confirmed, $booking->refresh()->status);
    }

    public function test_one_visitor_cannot_fill_the_calendar_with_requests(): void
    {
        foreach (range(1, 5) as $number) {
            $this->request($number * 10);
        }

        $this->send(90)->assertSessionHasErrors('availability');
        $this->assertSame(5, Booking::count());
    }

    public function test_the_site_never_pretends_to_refund_a_bank_transfer(): void
    {
        // The deposit comes along with the first payment and is refunded automatically.
        $this->property->update([
            'deposit_cents' => 20000, 'deposit_moment' => Property::DEPOSIT_AT_BOOKING,
            'deposit_auto_refund' => true, 'deposit_days_after_departure' => 1,
        ]);
        $booking = $this->accepted();
        $payment = $booking->payments()->sole();
        $this->assertSame(20000, (int) $payment->deposit_part_cents);
        app(PaymentEngine::class)->markReceived($payment);

        $this->travelTo($booking->departure_date->addDays(2)->setTime(9, 30));
        $this->artisan('deposits:process')->assertSuccessful();

        $this->assertSame(20000, $booking->refresh()->depositHeldCents());
        $this->assertSame(0, Payment::query()->where('type', PaymentType::Refund->value)->count());
        // "Turn on automatic refunds" would not help with a bank transfer.
        Mail::assertSent(DepositReminderMail::class, fn (DepositReminderMail $mail): bool => ! str_contains($mail->render(), __('Refund deposit automatically')));
        $payment->refresh()->update(['provider' => 'fake']);
        $this->assertStringContainsString(__('Refund deposit automatically'), (new DepositReminderMail(collect([$payment])))->render());
        $payment->update(['provider' => 'manual']);

        // The owner transferred it and writes it down.
        $refund = app(PaymentEngine::class)->refundDeposit($payment->refresh());
        $this->assertSame('manual', $refund->provider);
        $this->assertSame(0, $booking->refresh()->depositHeldCents());
    }

    public function test_cancelling_without_the_id_check_leaves_the_transfer_to_the_owner(): void
    {
        $this->property->update([
            'id_required' => true, 'id_moment' => Property::ID_AFTER_PAYMENT, 'id_deadline_days' => 7,
            'id_overdue_action' => Property::ID_OVERDUE_CANCEL, 'id_cancel_refund' => Property::ID_REFUND_FULL,
        ]);
        $booking = $this->accepted();
        $payment = $booking->payments()->sole();
        app(PaymentEngine::class)->markReceived($payment);

        $this->travelTo($booking->arrival_date->subDays(3)->setTime(8, 45));
        $this->artisan('identity:process')->assertSuccessful();

        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertSame($payment->amount_cents, $booking->bankTransferHeldCents());
        $this->assertSame(0, Payment::query()->where('type', PaymentType::Refund->value)->count());
        $this->assertStringContainsString(
            e(__('The guest paid :amount by bank transfer. The website cannot send that back: transfer what the guest gets back yourself, and then record it under Payments with Refund.', ['amount' => Money::format($payment->amount_cents, $booking->currency)], AdminLanguages::default())),
            $this->notices(AdminNotification::Cancellation)->sole()->render(),
        );
    }

    public function test_changing_the_provider_keeps_every_payment_with_its_own(): void
    {
        // Paid by card, then the owner changes to bank transfer.
        $this->useProvider('fake');
        $card = new FakeProvider;
        $this->app->instance(PaymentProvider::class, $card);
        $booking = app(BookingEngine::class)->create($this->property, today()->addDays(60)->toImmutable(), today()->addDays(63)->toImmutable(), 2, ['name' => 'Eva', 'email' => 'eva@example.com']);
        $paid = app(PaymentEngine::class)->createPayment($booking, PaymentType::DownPayment);
        $paid->update(['status' => PaymentTransactionStatus::Paid, 'paid_at' => now()]);

        $this->useProvider('manual');
        $refund = app(PaymentEngine::class)->refund($paid->refresh(), 1000);
        $this->assertSame('fake', $refund->provider); // refunded where it was paid, not just written down

        // An open bank transfer, then the owner changes to a payment provider:
        // the old transfer closes, so the guest cannot pay twice.
        $request = $this->accepted();
        $transfer = $request->payments()->sole();
        $this->useProvider('fake');
        $new = app(PaymentEngine::class)->createPayment($request, PaymentType::DownPayment);

        $this->assertSame('fake', $new->provider);
        $this->assertSame(PaymentTransactionStatus::Cancelled, $transfer->refresh()->status);
    }

    public function test_the_owner_answers_and_records_the_payment_in_the_admin(): void
    {
        $owner = $this->owner();
        $first = $this->request();
        $second = $this->request(60);

        Livewire::actingAs($owner)->test(ListBookings::class)
            ->assertActionVisible(TestAction::make('accept_request')->table($first))
            ->assertActionHidden(TestAction::make('payment_link')->table($first))
            ->assertActionHidden(TestAction::make('to_confirmed')->table($first))
            ->callAction(TestAction::make('accept_request')->table($first))
            ->assertNotified(__('Request accepted'))
            ->assertActionHidden(TestAction::make('accept_request')->table($first));

        // The notice about a new request links to the booking itself.
        Livewire::actingAs($owner)->test(EditBooking::class, ['record' => $second->getKey()])
            ->assertActionVisible('accept_request')
            ->callAction('decline_request')
            ->assertNotified(__('Request declined'))
            ->assertActionHidden('accept_request')
            ->assertActionHidden('decline_request');
        $this->assertSame(BookingStatus::Cancelled, $second->refresh()->status);

        $payment = $first->payments()->sole();
        Livewire::actingAs($owner)->test(ManagePayments::class)
            ->assertTableColumnFormattedStateSet('provider', __('Bank transfer'), $payment)
            ->assertActionHidden(TestAction::make('status_refresh')->table($payment))
            ->callAction(TestAction::make('mark_received')->table($payment))
            ->assertNotified(__('Payment recorded'));
        $this->assertSame(BookingStatus::Confirmed, $first->refresh()->status);

        // The guest's receipt does not say "Manual".
        $company = ['name' => 'Casa Cartagena', ...array_fill_keys(['address', 'postal_code_city', 'email', 'phone', 'coc', 'vat_number'], null)];
        $receipt = view('pdf.payment-receipt', ['payment' => $payment->refresh(), 'booking' => $first, 'company' => $company])->render();
        $this->assertStringContainsString(__('Bank transfer'), $receipt);
        $this->assertStringNotContainsString('Manual', $receipt);
    }

    public function test_answering_and_recording_need_their_own_right(): void
    {
        $request = $this->request();
        $accepted = $this->accepted(60);
        $viewer = User::factory()->create(['role' => UserRole::Staff, 'permissions' => ['bookings' => [Access::VIEW], 'payments' => [Access::VIEW]]]);

        Livewire::actingAs($viewer)->test(ListBookings::class)
            ->assertActionHidden(TestAction::make('accept_request')->table($request))
            ->assertActionHidden(TestAction::make('decline_request')->table($request));
        Livewire::actingAs($viewer)->test(ManagePayments::class)
            ->assertActionHidden(TestAction::make('mark_received')->table($accepted->payments()->sole()));
    }

    public function test_the_settings_ask_how_guests_pay_and_keep_it(): void
    {
        $owner = $this->owner();
        Setting::set('payments', 'transfer_instructions', null);
        $this->assertContains(__('Fill in how guests pay'), array_column(FinishInstallation::steps(), 'title'));

        Livewire::actingAs($owner)->test(Settings::class)
            ->set('data.payments_provider', 'manual')
            ->set('data.payments_transfer_instructions', '')
            ->call('save')
            ->assertHasFormErrors(['payments_transfer_instructions' => 'required'])
            ->set('data.payments_transfer_instructions', 'Account 789')
            ->set('data.payments_request_hours', 48)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Account 789', ManualProvider::instructions());
        $this->assertSame(48, ManualProvider::requestHours());
        $this->assertNotContains(__('Fill in how guests pay'), array_column(FinishInstallation::steps(), 'title'));

        // Another provider: hidden, not wiped.
        Livewire::actingAs($owner)->test(Settings::class)->set('data.payments_provider', 'stripe')->call('save');
        $this->assertSame('Account 789', ManualProvider::instructions());

        // Whatever is stored, the dates are never held for longer than the limit.
        Setting::set('payments', 'request_hours', '9999');
        $this->assertSame(ManualProvider::MAX_REQUEST_HOURS, ManualProvider::requestHours());
    }

    public function test_only_received_transfers_can_be_real_money_when_clearing_test_bookings(): void
    {
        $booking = $this->accepted();
        $cleaner = app(TestBookingsCleaner::class);

        $this->assertCount(0, $cleaner->livePayments());
        $this->assertCount(0, $cleaner->unknownPayments());

        app(PaymentEngine::class)->markReceived($booking->payments()->sole());
        $this->assertCount(0, $cleaner->livePayments());
        $this->assertCount(1, $cleaner->unknownPayments()); // the owner is asked
    }
}
