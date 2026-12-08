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

            $leads = DB::table('leads as l')
                ->leftJoin('persons as p', 'p.id', '=', 'l.person_id')
                ->leftJoin('lead_pipeline_stages as s', 's.id', '=', 'l.lead_pipeline_stage_id')
                ->whereIn('l.lead_pipeline_stage_id', $stageIds)
                ->select('l.id', 'l.title', 'l.created_at', 'p.name as person_name', 's.name as stage_name')
                ->orderByDesc('l.id')
                ->limit($limit)
                ->get();

            // The lead check's saved results: code => [lead id => text].
            $saved = DB::table('attribute_values as v')
                ->join('attributes as a', 'a.id', '=', 'v.attribute_id')
                ->where('v.entity_type', 'leads')
                ->whereIn('v.entity_id', $leads->pluck('id'))
                ->whereIn('a.code', ['txn_next_action', 'txn_location', 'txn_missing'])
                ->get(['a.code', 'v.entity_id', 'v.text_value'])
                ->groupBy('code')
                ->map(fn ($rows) => $rows->pluck('text_value', 'entity_id'));

            return $leads->map(function ($lead) use ($saved) {
                [$lead->summary, $lead->reason] = self::reasonFor(
                    (int) $lead->id,
                    trim((string) ($saved['txn_next_action'][$lead->id] ?? '')),
                    trim((string) ($saved['txn_location'][$lead->id] ?? '')),
                    trim((string) ($saved['txn_missing'][$lead->id] ?? '')),
                );

                return $lead;
            });
        } catch (Throwable) {
            return collect();
        }
    }

    /**
     * [short reason, details] for one lead in Needs review. The short reason
     * names the problems ("Missing email", "Missing several fields: email,
     * phone", "Out of service area" ...); the details are the lead check's
     * full Next Action. A lead the check never ran on is judged from its own
     * data (LeadTriageService::quickProblems: no address lookup).
     */
    private static function reasonFor(int $leadId, string $next, string $location, string $missingText): array
    {
        if ($next === '') {
            try {
                $lead = \Webkul\Lead\Models\Lead::with('person')->find($leadId);
                $quick = $lead ? app(LeadTriageService::class)->quickProblems($lead) : ['missing' => [], 'service' => null];
            } catch (Throwable) {
                return ['Not checked yet', 'The lead check has not run on this lead yet. Open the lead and press "Re-check lead".'];
            }

            $labels = self::labels($quick['missing'], $quick['service'] !== null ? "Service not recognised: \"{$quick['service']}\"" : null, null, ! $lead?->person);

            return $labels
                ? [implode(' · ', $labels), 'The lead check has not run on this lead yet, so the location is not checked. Open the lead and press "Re-check lead".']
                : ['Nothing missing in the lead\'s data', 'The lead check has not run on this lead yet (it may have been moved here by hand). Open the lead and press "Re-check lead".'];
        }

        if (! str_starts_with($next, 'Review:')) {
            return ['The lead check found nothing wrong', "Probably moved here by hand. Last check: {$next}"];
        }

        $missing = $missingText === '' || strcasecmp($missingText, 'None') === 0
            ? []
            : array_map(fn ($item) => mb_strtolower(trim($item)), explode(',', $missingText));

        $service = null;
        if (preg_match('/Unrecognised service "([^"]*)"/', $next, $match)) {
            $service = "Service not recognised: \"{$match[1]}\"";
            $missing = array_values(array_diff($missing, ['service']));
        }

        if (str_contains($next, 'No email address')) {
            $missing[] = 'email';
        }

        $place = match (true) {
            str_starts_with($location, 'Out of area') => 'Out of service area'.(preg_match('/: (\d+) mi/', $location, $m) ? " ({$m[1]} mi)" : ''),
            str_starts_with($location, 'Unknown') && ! in_array('street address', $missing, true) => 'Address not found on the map',
            str_starts_with($location, 'Not checked') => 'Location could not be checked (try again later)',
            default => null,
        };

        $labels = self::labels($missing, $service, $place, str_contains($next, 'No contact on this lead'));

        return [$labels ? implode(' · ', $labels) : 'Needs a person', $next];
    }

    /** @param  string[]  $missing  lower-case field names */
    private static function labels(array $missing, ?string $service, ?string $place, bool $noContact): array
    {
        if ($noContact) {
            return array_values(array_filter(['No contact on the lead', $service]));
        }

        $missing = array_values(array_unique($missing));
        $missingLabel = match (count($missing)) {
            0 => null,
            1 => 'Missing '.$missing[0],
            default => 'Missing several fields: '.implode(', ', $missing),
        };

        return array_values(array_filter([$place, $missingLabel, $service]));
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
