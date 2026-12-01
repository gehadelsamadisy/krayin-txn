<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Workers chat (Support\Portal\WorkerChat): one conversation per worker with
 * the office. A message can point at a visit (activity_id), e.g. a "Can't
 * finish" report. Replaces the short-lived per-visit table txn_visit_messages
 * (its rows are moved here when it exists).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('txn_worker_messages')) {
            Schema::create('txn_worker_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('worker_id');
                $table->unsignedInteger('activity_id')->nullable();
                $table->string('sender', 10);                   // worker | admin
                $table->unsignedInteger('user_id')->nullable();
                $table->string('sender_name', 120);
                $table->string('kind', 12)->default('message'); // message | problem | resolved
                $table->text('body');
                $table->timestamp('read_by_admin_at')->nullable();
                $table->timestamp('read_by_worker_at')->nullable();
                $table->timestamps();
                $table->index(['worker_id', 'id']);
            });
        }

        if (Schema::hasTable('txn_visit_messages')) {
            foreach (DB::table('txn_visit_messages')->orderBy('id')->get() as $row) {
                $workerId = $row->worker_id
                    ?: DB::table('activity_workers')->where('activity_id', $row->activity_id)->value('worker_id')
                    ?: DB::table('activities')->where('id', $row->activity_id)->value('worker_id');

                if ($workerId) {
                    DB::table('txn_worker_messages')->insert([
                        'worker_id' => $workerId, 'activity_id' => $row->activity_id, 'sender' => $row->sender,
                        'user_id' => $row->user_id, 'sender_name' => $row->sender_name, 'kind' => $row->kind, 'body' => $row->body,
                        'read_by_admin_at' => $row->read_by_admin_at, 'read_by_worker_at' => $row->read_by_worker_at,
                        'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                    ]);
                }
            }

            Schema::drop('txn_visit_messages');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('txn_worker_messages');
    }
};
