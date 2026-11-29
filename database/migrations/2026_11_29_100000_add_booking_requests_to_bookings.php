<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking requests, for a site without a payment provider (see
 * App\Engines\BookingRequestEngine): until when the owner can answer, by
 * which day an accepted request must be paid, and when the owner was told
 * that it was not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dateTime('request_expires_at')->nullable()->after('hold_until');
            $table->date('payment_due_at')->nullable()->after('request_expires_at');
            $table->dateTime('payment_overdue_at')->nullable()->after('payment_due_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['request_expires_at', 'payment_due_at', 'payment_overdue_at']);
        });
    }
};
