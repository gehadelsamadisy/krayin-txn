<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Field visits (My work <-> admins), Support\Portal\VisitThread:
 *
 *   txn_visit_messages  the chat on one visit (activity): worker or admin,
 *                       plain messages and "Can't finish" reports (kind = problem)
 *   txn_visit_photos    photos a worker added to a visit; the files are on the
 *                       local disk (storage/app/txn/visit-photos), never public
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('txn_visit_messages')) {
            Schema::create('txn_visit_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('activity_id')->index();
                $table->string('sender', 10);                 // worker | admin
                $table->unsignedInteger('user_id')->nullable();
                $table->unsignedInteger('worker_id')->nullable();
                $table->string('sender_name', 120);
                $table->string('kind', 12)->default('message'); // message | problem | resolved
                $table->text('body');
                $table->timestamp('read_by_admin_at')->nullable();
                $table->timestamp('read_by_worker_at')->nullable();
                $table->timestamps();
            });
        }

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
        Schema::dropIfExists('txn_visit_messages');
    }
};
