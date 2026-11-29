<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI reply booking (Support\Ai\ReplyBookingEngine).
 *
 * txn_ai_reviews: cases waiting for an admin (Leads > AI reviews): a booking
 * the AI understood while the AI booking guard is on, or anything that looked
 * wrong (low confidence, out of rounds, Cal.com refused, ...). reason says why.
 *
 * calcom_booking_links gets the conversation state of its link:
 *   ai_offered       every time offered so far ("Y-m-d\TH:i"), for new rounds
 *   ai_round         sets of times offered (1 = the first link)
 *   ai_pending_slot  the time the customer chose while details are missing
 *   ai_answers       details the customer gave in replies (booking field slug => value)
 *   ai_detail_asks   how often Krayin asked for missing details
 *   ai_booked_at     when Krayin booked this link from a reply
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('txn_ai_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('lead_id')->nullable();
            $table->unsignedInteger('person_id')->nullable();
            $table->unsignedBigInteger('link_id')->nullable();
            $table->string('channel', 10);               // yelp, email, sms
            $table->json('channel_ref')->nullable();     // where to answer
            $table->text('customer_text')->nullable();
            $table->json('ai_result')->nullable();
            $table->string('proposed_slot', 16)->nullable();
            $table->unsignedInteger('proposed_worker_id')->nullable();
            $table->json('proposed_fields')->nullable();
            $table->string('kind', 20);                  // booking, problem
            $table->string('reason', 300);
            $table->string('status', 12)->default('pending'); // pending, approved, rejected
            $table->unsignedInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('result', 300)->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
            $table->index('lead_id');
        });

        Schema::table('calcom_booking_links', function (Blueprint $table) {
            $table->json('ai_offered')->nullable();
            $table->unsignedTinyInteger('ai_round')->default(1);
            $table->string('ai_pending_slot', 16)->nullable();
            $table->json('ai_answers')->nullable();
            $table->unsignedTinyInteger('ai_detail_asks')->default(0);
            $table->timestamp('ai_booked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('txn_ai_reviews');

        Schema::table('calcom_booking_links', function (Blueprint $table) {
            $table->dropColumn(['ai_offered', 'ai_round', 'ai_pending_slot', 'ai_answers', 'ai_detail_asks', 'ai_booked_at']);
        });
    }
};
