<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "We're coming" reminder before a visit (Support\Automation\VisitReminder):
 * its scheduled entries live in txn_scheduled_messages (kind visit_reminder)
 * next to the follow-ups, so Scheduled Follow Ups shows them and the same
 * queue job sends them. Such an entry belongs to an appointment, not to a
 * follow-up: follow_up_id becomes optional and activity_id is added.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('txn_scheduled_messages')) {
            return;
        }

        if (! Schema::hasColumn('txn_scheduled_messages', 'activity_id')) {
            Schema::table('txn_scheduled_messages', function (Blueprint $table) {
                $table->unsignedInteger('activity_id')->nullable()->after('lead_id');
                $table->index('activity_id');
            });
        }

        // Plain SQL, so no extra package (doctrine/dbal) is needed to change the column.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE txn_scheduled_messages MODIFY follow_up_id INT UNSIGNED NULL');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('txn_scheduled_messages')) {
            return;
        }

        DB::table('txn_scheduled_messages')->whereNull('follow_up_id')->delete();

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE txn_scheduled_messages MODIFY follow_up_id INT UNSIGNED NOT NULL');
        }

        if (Schema::hasColumn('txn_scheduled_messages', 'activity_id')) {
            Schema::table('txn_scheduled_messages', function (Blueprint $table) {
                $table->dropIndex(['activity_id']);
                $table->dropColumn('activity_id');
            });
        }
    }
};
