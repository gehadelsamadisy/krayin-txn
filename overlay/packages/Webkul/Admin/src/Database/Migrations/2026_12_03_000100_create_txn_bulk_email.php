<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bulk emails (Leads > Bulk emails, Support\BulkEmail):
 *  - txn_bulk_lists / txn_bulk_list_members: imported lists (an event's
 *    emails). The leads in Monthly Emails are one list too (source "stage"),
 *    read live from the leads, so it has no member rows;
 *  - txn_bulk_templates: the emails' wording;
 *  - txn_bulk_sends / txn_bulk_send_items: one send = one template to one
 *    list; one item per address, so nobody gets the same send twice;
 *  - txn_email_suppressions: addresses that unsubscribed (link or STOP
 *    reply) or were blocked by staff. Skipped by every bulk send.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('txn_bulk_lists', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            // import = pasted / uploaded emails; stage = leads in a stage (live).
            $table->string('source', 20)->default('import');
            $table->string('stage_role', 40)->nullable();
            $table->string('notes', 500)->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('txn_bulk_list_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('list_id')->constrained('txn_bulk_lists')->cascadeOnDelete();
            $table->string('email', 191);
            $table->string('first_name', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['list_id', 'email']);
        });

        Schema::create('txn_bulk_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('subject', 250);
            $table->text('body');
            $table->string('button_label', 100)->nullable();
            $table->string('button_url', 500)->nullable();
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('txn_bulk_sends', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('list_id')->nullable();
            $table->unsignedBigInteger('template_id')->nullable();
            // Copies, so the history still reads right after a list or template changes.
            $table->string('list_name', 150);
            $table->string('subject', 250);
            // manual = staff pressed Send; monthly = the monthly email (by hand or automatic).
            $table->string('kind', 20)->default('manual');
            // queued -> sending -> done | cancelled | paused (bulk sending switched off)
            $table->string('status', 20)->default('queued');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->string('started_by', 120)->nullable();
            // Only the job carrying this token works on the send (Resume / repair make a new one, so a send never runs twice as fast).
            $table->string('job_token', 40)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'created_at']);
        });

        Schema::create('txn_bulk_send_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('send_id')->constrained('txn_bulk_sends')->cascadeOnDelete();
            $table->string('email', 191);
            $table->string('first_name', 100)->nullable();
            $table->unsignedInteger('person_id')->nullable();
            $table->unsignedInteger('lead_id')->nullable();
            // pending -> sent | skipped | failed
            $table->string('status', 20)->default('pending');
            $table->string('reason', 300)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unique(['send_id', 'email']);
            $table->index(['send_id', 'status']);
            $table->index(['status', 'sent_at']);
            $table->index('email');
        });

        Schema::create('txn_email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->string('email', 191)->unique();
            // unsubscribed (link) | stop_reply | manual
            $table->string('reason', 20);
            $table->string('source', 300)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        // The leads in Monthly Emails, as a list (read live).
        DB::table('txn_bulk_lists')->insert([
            'name' => 'Monthly Emails leads',
            'source' => 'stage',
            'stage_role' => 'monthly-emails',
            'notes' => 'Every lead now in the Monthly Emails stage, with an email address. Updated live.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // A first template to edit (nothing is sent until bulk email is switched on).
        DB::table('txn_bulk_templates')->insert([
            'name' => 'Monthly email',
            'subject' => 'News from {company}',
            'body' => "Hi {first_name},\n\nThis is {company}. We are still here for your home: repairs, replacements and free estimates.\n\nIf there is anything we can help with, reply to this email or call us at {office_phone}.\n\nThanks,\n{rep_name}\n{company}",
            'button_label' => null,
            'button_url' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('txn_email_suppressions');
        Schema::dropIfExists('txn_bulk_send_items');
        Schema::dropIfExists('txn_bulk_sends');
        Schema::dropIfExists('txn_bulk_templates');
        Schema::dropIfExists('txn_bulk_list_members');
        Schema::dropIfExists('txn_bulk_lists');
    }
};
