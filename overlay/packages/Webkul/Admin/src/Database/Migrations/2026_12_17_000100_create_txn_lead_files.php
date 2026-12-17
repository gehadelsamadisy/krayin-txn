<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Files on a lead (Support\Portal\LeadFiles): any file type, added by the
 * office on the lead page or by a worker on their visit page. A worker's file
 * keeps its visit (activity_id) and, when the visit belongs to a lead, the
 * lead too, so it shows on the lead page.
 *
 * The visit photos saved before (txn_visit_photos) are copied over with the
 * same ids and paths; the files themselves stay where they are. The old table
 * is kept, no longer used.
 *
 * Files are on the local disk (storage/app/txn/...), never public.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('txn_lead_files')) {
            Schema::create('txn_lead_files', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('lead_id')->nullable()->index();
                $table->unsignedInteger('activity_id')->nullable()->index();
                $table->unsignedInteger('worker_id')->nullable();
                $table->unsignedInteger('user_id')->nullable();
                $table->string('uploaded_by', 120);
                $table->string('path', 255);
                $table->string('original_name', 255)->nullable();
                $table->string('mime', 120);
                $table->unsignedBigInteger('size');
                $table->timestamps();
            });
        }

        if (Schema::hasTable('txn_visit_photos') && DB::table('txn_lead_files')->doesntExist()) {
            DB::table('txn_visit_photos')->orderBy('id')->chunk(200, function ($photos) {
                $leads = DB::table('lead_activities')->whereIn('activity_id', $photos->pluck('activity_id'))->pluck('lead_id', 'activity_id');

                DB::table('txn_lead_files')->insert($photos->map(fn ($photo) => [
                    'id' => $photo->id,
                    'lead_id' => $leads[$photo->activity_id] ?? null,
                    'activity_id' => $photo->activity_id,
                    'worker_id' => $photo->worker_id,
                    'user_id' => $photo->user_id,
                    'uploaded_by' => $photo->uploaded_by,
                    'path' => $photo->path,
                    'original_name' => $photo->original_name,
                    'mime' => $photo->mime,
                    'size' => $photo->size,
                    'created_at' => $photo->created_at,
                    'updated_at' => $photo->updated_at,
                ])->all());
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('txn_lead_files');
    }
};
