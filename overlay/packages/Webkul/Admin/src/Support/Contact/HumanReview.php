<?php

namespace Webkul\Admin\Support\Contact;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What waits for a person on "Human Review Needed" (sidebar; AiReviewsController):
 *
 *  - customer replies the AI handed over (txn_ai_reviews, status pending);
 *  - new leads with a problem: open leads in a stage with the Needs review
 *    role (out of area, missing service, address not found ...), with the
 *    lead check's "Next Action" as the reason.
 *
 * Used for the page, the sidebar count and the "Needs reply" tag on the
 * Leads board. Never throws: a missing table counts as nothing waiting.
 */
final class HumanReview
{
    /** Pending replies + Needs review leads (the sidebar badge). */
    public static function count(): int
    {
        return self::pendingReplies() + self::problemLeadCount();
    }

    public static function pendingReplies(): int
    {
        try {
            return Schema::hasTable('txn_ai_reviews') ? DB::table('txn_ai_reviews')->where('status', 'pending')->count() : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    public static function problemLeadCount(): int
    {
        try {
            $stageIds = self::needsReviewStageIds();

            return $stageIds ? DB::table('leads')->whereIn('lead_pipeline_stage_id', $stageIds)->count() : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Newest first: id, title, person, stage name, created_at and reason (the
     * lead check's Next Action, or a plain fallback).
     */
    public static function problemLeads(int $limit = 100)
    {
        try {
            $stageIds = self::needsReviewStageIds();

            if (! $stageIds) {
                return collect();
            }

            $attributeId = DB::table('attributes')->where('entity_type', 'leads')->where('code', 'txn_next_action')->value('id');

            return DB::table('leads as l')
                ->leftJoin('persons as p', 'p.id', '=', 'l.person_id')
                ->leftJoin('lead_pipeline_stages as s', 's.id', '=', 'l.lead_pipeline_stage_id')
                ->when($attributeId, fn ($q) => $q->leftJoin('attribute_values as a', fn ($join) => $join->on('a.entity_id', '=', 'l.id')
                    ->where('a.entity_type', 'leads')->where('a.attribute_id', $attributeId)))
                ->whereIn('l.lead_pipeline_stage_id', $stageIds)
                ->select('l.id', 'l.title', 'l.created_at', 'p.name as person_name', 's.name as stage_name')
                ->when($attributeId, fn ($q) => $q->addSelect('a.text_value as reason'))
                ->orderByDesc('l.id')
                ->limit($limit)
                ->get()
                ->map(function ($lead) {
                    $lead->reason = trim((string) ($lead->reason ?? '')) ?: 'The lead check found something a person has to fix.';

                    return $lead;
                });
        } catch (Throwable) {
            return collect();
        }
    }

    /** Lead ids (of $leadIds) with a customer reply waiting for a person: the "Needs reply" tag. */
    public static function leadsWithPendingReply(array $leadIds): array
    {
        try {
            return $leadIds && Schema::hasTable('txn_ai_reviews')
                ? DB::table('txn_ai_reviews')->where('status', 'pending')->whereIn('lead_id', $leadIds)->distinct()->pluck('lead_id')->map(fn ($id) => (int) $id)->all()
                : [];
        } catch (Throwable) {
            return [];
        }
    }

    private static function needsReviewStageIds(): array
    {
        return Schema::hasTable('txn_stage_roles') ? app(StageRoles::class)->stageIds([StageRoles::NEEDS_REVIEW]) : [];
    }
}
