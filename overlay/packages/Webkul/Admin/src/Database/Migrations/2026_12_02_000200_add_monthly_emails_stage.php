<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-ups no longer mark leads Lost (2026-12-02). At the hand-over hour
 * (default 96 h) an unbooked lead moves from Contacted to the new stage
 * "Monthly Emails" (stage role monthly-emails), where the monthly bulk email
 * will reach it; a lead becomes Lost only when the customer unsubscribes.
 *
 * - every pipeline with a Contacted stage gets a "Monthly Emails" stage just
 *   before Lost, holding the role monthly-emails (renamable in Krayin);
 * - txn_follow_ups.monthly_at: when the lead was handed over;
 * - pending "Mark Lost" schedule rows become "Move to Monthly emails" rows at
 *   the same time (their queued jobs still fire them);
 * - saved settings keep their values under the new keys
 *   (follow_ups.lost_after_hours -> monthly_after_hours,
 *   automation.email.lost -> automation.email.monthly);
 * - staff notifications: "A customer reply needs a human" is ticked in a
 *   saved list too (asked for 2026-12-02).
 *
 * Leads already Lost stay Lost. down() puts it all back (leads in Monthly
 * Emails go back to Contacted).
 */
return new class extends Migration
{
    private const ROLE = 'monthly-emails';

    private const CODE = 'monthly-emails';

    private const NAME = 'Monthly Emails';

    private const KEYS = [
        'follow_ups.lost_after_hours' => 'follow_ups.monthly_after_hours',
        'automation.email.lost' => 'automation.email.monthly',
    ];

    private const STAFF_EVENT = 'ai_review_needed';

    public function up(): void
    {
        if (Schema::hasTable('txn_follow_ups') && ! Schema::hasColumn('txn_follow_ups', 'monthly_at')) {
            Schema::table('txn_follow_ups', fn (Blueprint $table) => $table->timestamp('monthly_at')->nullable()->after('final_sent_at'));
        }

        DB::transaction(function () {
            if (Schema::hasTable('txn_stage_roles')) {
                foreach ($this->pipelinesWithContacted() as $pipelineId => $contactedId) {
                    $this->addStage((int) $pipelineId, (int) $contactedId);
                }
            }

            if (Schema::hasTable('txn_scheduled_messages')) {
                DB::table('txn_scheduled_messages')->where('kind', 'lost')->where('status', 'pending')
                    ->update(['kind' => 'monthly', 'updated_at' => now()]);
            }

            if (Schema::hasTable('txn_settings')) {
                foreach (self::KEYS as $old => $new) {
                    $this->renameSetting($old, $new);
                }

                $this->staffEvent(true);
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            if (Schema::hasTable('txn_settings')) {
                foreach (self::KEYS as $old => $new) {
                    $this->renameSetting($new, $old);
                }

                $this->staffEvent(false);
            }

            if (Schema::hasTable('txn_scheduled_messages')) {
                DB::table('txn_scheduled_messages')->where('kind', 'monthly')->where('status', 'pending')
                    ->update(['kind' => 'lost', 'updated_at' => now()]);
            }

            if (Schema::hasTable('txn_stage_roles')) {
                $contacted = $this->pipelinesWithContacted();

                foreach (DB::table('txn_stage_roles as r')->join('lead_pipeline_stages as s', 's.id', '=', 'r.lead_pipeline_stage_id')
                    ->where('r.role', self::ROLE)->get(['s.id', 's.code', 's.lead_pipeline_id', 's.sort_order']) as $stage) {
                    if (isset($contacted[$stage->lead_pipeline_id])) {
                        DB::table('leads')->where('lead_pipeline_stage_id', $stage->id)->update(['lead_pipeline_stage_id' => $contacted[$stage->lead_pipeline_id]]);
                    }

                    DB::table('txn_stage_roles')->where('lead_pipeline_stage_id', $stage->id)->delete();

                    // Only the stage this migration made (staff may have given the role to their own stage).
                    if ($stage->code === self::CODE && DB::table('leads')->where('lead_pipeline_stage_id', $stage->id)->doesntExist()) {
                        DB::table('lead_pipeline_stages')->where('id', $stage->id)->delete();
                        DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $stage->lead_pipeline_id)->where('sort_order', '>', $stage->sort_order)->decrement('sort_order');
                    }
                }
            }
        });

        if (Schema::hasTable('txn_follow_ups') && Schema::hasColumn('txn_follow_ups', 'monthly_at')) {
            Schema::table('txn_follow_ups', fn (Blueprint $table) => $table->dropColumn('monthly_at'));
        }
    }

    /** pipeline id => its Contacted stage id. */
    private function pipelinesWithContacted(): array
    {
        return DB::table('txn_stage_roles as r')
            ->join('lead_pipeline_stages as s', 's.id', '=', 'r.lead_pipeline_stage_id')
            ->where('r.role', 'contacted')
            ->pluck('s.id', 's.lead_pipeline_id')
            ->mapWithKeys(fn ($stageId, $pipelineId) => [(int) $pipelineId => (int) $stageId])
            ->all();
    }

    /** "Monthly Emails" just before Lost (or at the end), with the role; skipped if the pipeline already has the role. */
    private function addStage(int $pipelineId, int $contactedId): void
    {
        $hasRole = DB::table('txn_stage_roles as r')->join('lead_pipeline_stages as s', 's.id', '=', 'r.lead_pipeline_stage_id')
            ->where('s.lead_pipeline_id', $pipelineId)->where('r.role', self::ROLE)->exists();

        if ($hasRole) {
            return;
        }

        $stageId = DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipelineId)->where('code', self::CODE)->value('id');

        if (! $stageId) {
            $lostOrder = DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipelineId)->where('code', 'lost')->value('sort_order');
            $order = $lostOrder !== null
                ? (int) $lostOrder
                : (int) DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipelineId)->max('sort_order') + 1;

            // Make room: Lost (and anything after it) moves one place on.
            DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipelineId)->where('sort_order', '>=', $order)->increment('sort_order');

            $stageId = DB::table('lead_pipeline_stages')->insertGetId([
                'code' => self::CODE,
                'name' => self::NAME,
                'probability' => (int) (DB::table('lead_pipeline_stages')->where('id', $contactedId)->value('probability') ?? 0),
                'sort_order' => $order,
                'lead_pipeline_id' => $pipelineId,
            ]);
        }

        DB::table('txn_stage_roles')->insert([
            'lead_pipeline_stage_id' => $stageId,
            'role' => self::ROLE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function renameSetting(string $from, string $to): void
    {
        $value = DB::table('txn_settings')->where('key', $from)->value('value');

        if ($value === null) {
            return;
        }

        if (DB::table('txn_settings')->where('key', $to)->doesntExist()) {
            DB::table('txn_settings')->insert(['key' => $to, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }

        DB::table('txn_settings')->where('key', $from)->delete();
    }

    /** Adds (or, on down, removes) the staff event in a saved "Notify about" list. */
    private function staffEvent(bool $add): void
    {
        $json = DB::table('txn_settings')->where('key', 'automation.staff.events')->value('value');

        if ($json === null) {
            return;
        }

        $events = array_values(array_filter((array) json_decode((string) $json, true), 'is_string'));
        $has = in_array(self::STAFF_EVENT, $events, true);

        if ($add === $has) {
            return;
        }

        $events = $add ? [...$events, self::STAFF_EVENT] : array_values(array_diff($events, [self::STAFF_EVENT]));
        DB::table('txn_settings')->where('key', 'automation.staff.events')->update(['value' => json_encode($events), 'updated_at' => now()]);
    }
};
