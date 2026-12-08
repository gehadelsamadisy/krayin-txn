<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage role "visit-done" (2026-12-08): when a worker presses "Mark done" on
 * a visit in My work, the visit's lead moves to the stage holding this role
 * (LeadStageService::visitDone). Given to each pipeline's existing
 * "Visit Done" stage (code `prospect`), unless that stage already has a role
 * or the pipeline already has a visit-done stage. Staff can move the role to
 * another stage, or take it away (= the move is off), in Settings > TXN
 * Settings > Stage rules. down() removes the role; no lead is moved.
 */
return new class extends Migration
{
    private const ROLE = 'visit-done';

    private const CODE = 'prospect';

    public function up(): void
    {
        if (! Schema::hasTable('txn_stage_roles')) {
            return;
        }

        $stages = DB::table('lead_pipeline_stages')->where('code', self::CODE)->get(['id', 'lead_pipeline_id']);

        foreach ($stages as $stage) {
            $taken = DB::table('txn_stage_roles')->where('lead_pipeline_stage_id', $stage->id)->exists()
                || DB::table('txn_stage_roles as r')->join('lead_pipeline_stages as s', 's.id', '=', 'r.lead_pipeline_stage_id')
                    ->where('s.lead_pipeline_id', $stage->lead_pipeline_id)->where('r.role', self::ROLE)->exists();

            if ($taken) {
                continue;
            }

            DB::table('txn_stage_roles')->insert([
                'lead_pipeline_stage_id' => $stage->id,
                'role' => self::ROLE,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('txn_stage_roles')) {
            DB::table('txn_stage_roles')->where('role', self::ROLE)->delete();
        }
    }
};
