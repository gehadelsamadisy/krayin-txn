<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A booking link replaced by a newer one (Support\Contact\LinkRenewer) is
 * shut off: its Cal.com event type and schedule are deleted, so the old URL
 * no longer opens. expired_at = when, replaced_by = the newer link's id.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('calcom_booking_links') || Schema::hasColumn('calcom_booking_links', 'expired_at')) {
            return;
        }

        Schema::table('calcom_booking_links', function (Blueprint $table) {
            $table->timestamp('expired_at')->nullable();
            $table->unsignedInteger('replaced_by')->nullable();
            $table->index('expired_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('calcom_booking_links', 'expired_at')) {
            Schema::table('calcom_booking_links', function (Blueprint $table) {
                $table->dropIndex(['expired_at']);
                $table->dropColumn(['expired_at', 'replaced_by']);
            });
        }
    }
};
