<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Reminders (Support\Reminders): each office user's own reminders, once or
 * repeating (ReminderSchedule), optionally linked to a lead or a contact.
 *
 *   next_at     the next time it rings (UTC); null = the series is over
 *   snooze_at   a snoozed ring comes back at this time (UTC)
 *   ringing_at  rang and not handled yet (UTC): the popup and the "Ringing" list
 *   done_at     finished (a one-time reminder handled, or a series stopped)
 *
 * The open Krayin pages ring them (every few seconds), so nothing here needs
 * the scheduler or the queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('txn_reminders')) {
            return;
        }

        Schema::create('txn_reminders', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('title', 200);
            $table->text('note')->nullable();
            $table->unsignedInteger('lead_id')->nullable()->index();
            $table->unsignedInteger('person_id')->nullable()->index();

            $table->string('repeat', 10)->default('none');
            $table->unsignedSmallInteger('every')->default(1);
            $table->json('days')->nullable();
            $table->json('times');
            $table->date('starts_on');
            $table->string('ends', 10)->default('never');
            $table->date('ends_on')->nullable();
            $table->unsignedSmallInteger('ends_after')->nullable();

            $table->dateTime('next_at')->nullable();
            $table->dateTime('snooze_at')->nullable();
            $table->dateTime('ringing_at')->nullable();
            $table->dateTime('last_rang_at')->nullable();
            $table->unsignedInteger('rang_count')->default(0);
            $table->dateTime('done_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'done_at', 'next_at']);
            $table->index(['user_id', 'ringing_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('txn_reminders');
    }
};
