<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Notifications inside Krayin (the bell in the top bar, Support\Portal\Notifications):
 * one row per person per notification. Visits booked / moved / cancelled, "Can't
 * finish" reports and "problem handled" answers. The texts and emails still go out.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('txn_notifications')) {
            Schema::create('txn_notifications', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('user_id');
                $table->string('kind', 20);                       // booked | moved | removed | cancelled | problem | handled
                $table->string('title', 200);
                $table->string('body', 500)->nullable();
                $table->unsignedInteger('activity_id')->nullable();
                $table->string('link', 500)->nullable();          // set when the visit isn't theirs to open (e.g. their Day page)
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'read_at']);
                $table->index(['user_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('txn_notifications');
    }
};
