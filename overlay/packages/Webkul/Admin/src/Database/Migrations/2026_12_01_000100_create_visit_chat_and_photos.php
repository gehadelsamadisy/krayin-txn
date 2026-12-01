<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Field visits, Support\Portal\VisitThread: photos a worker added to a visit.
 * The files are on the local disk (storage/app/txn/visit-photos), never public.
 * (The chat is one thread per worker: 2026_12_01_000200_create_worker_messages.)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('txn_visit_photos')) {
            Schema::create('txn_visit_photos', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('activity_id')->index();
                $table->unsignedInteger('worker_id')->nullable();
                $table->unsignedInteger('user_id')->nullable();
                $table->string('uploaded_by', 120);
                $table->string('path', 255);
                $table->string('original_name', 255)->nullable();
                $table->string('mime', 80);
                $table->unsignedInteger('size');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('txn_visit_photos');
    }
};
