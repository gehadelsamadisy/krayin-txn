<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI booking asks the customer to confirm first (Support\Ai\ReplyBookingEngine):
 * once the time and details are known, the customer gets "please confirm" with
 * them and the booking is made only after they say yes.
 *
 *   ai_confirm_sent_at  when the "please confirm" message for ai_pending_slot
 *                       went out; null = no confirmation waiting
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('calcom_booking_links') && ! Schema::hasColumn('calcom_booking_links', 'ai_confirm_sent_at')) {
            Schema::table('calcom_booking_links', function (Blueprint $table) {
                $table->timestamp('ai_confirm_sent_at')->nullable()->after('ai_pending_slot');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('calcom_booking_links') && Schema::hasColumn('calcom_booking_links', 'ai_confirm_sent_at')) {
            Schema::table('calcom_booking_links', function (Blueprint $table) {
                $table->dropColumn('ai_confirm_sent_at');
            });
        }
    }
};
