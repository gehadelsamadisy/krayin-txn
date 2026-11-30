<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Flexible schedules: which slot times each worker offers per weekday, and
 * changed hours on single dates (per worker, or company-wide special hours).
 * Weekly hours keep their json column; several windows per day are stored as
 * {isoDay: [[start, end], ...]} and the old {isoDay: [start, end]} still reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('workers', 'slot_times')) {
            Schema::table('workers', function (Blueprint $table) {
                $table->json('slot_times')->nullable()->after('work_hours');
            });
        }

        if (! Schema::hasTable('schedule_overrides')) {
            Schema::create('schedule_overrides', function (Blueprint $table) {
                $table->id();
                $table->foreignId('worker_id')->nullable()->constrained('workers')->cascadeOnDelete();
                $table->date('date');
                $table->json('ranges');
                $table->string('note', 255)->nullable();
                $table->timestamps();

                $table->unique(['worker_id', 'date']);
                $table->index('date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_overrides');

        if (Schema::hasColumn('workers', 'slot_times')) {
            Schema::table('workers', function (Blueprint $table) {
                $table->dropColumn('slot_times');
            });
        }
    }
};
