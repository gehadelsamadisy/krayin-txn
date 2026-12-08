<?php

namespace Webkul\Admin\Support\Contact;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;
use Webkul\Contact\Models\Person;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Models\Lead;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Tag\Models\TagProxy;

/**
 * One-time import of the old TXN lead sheet (`php artisan txn:import-sheet`).
 *
 * Input: leads-cleaned.csv made by the cleanup script (sheet-import/clean_sheet.py,
 * kept outside this public repo with the customer data). Each row already says
 * its pipeline (standard | roof) and target stage (monthly-emails | needs-review
 * | won | lost); stages are found through Stage rules roles, Won/Lost by code.
 *
 * - Sets the stage directly: no lead check, no booking links, no follow-ups,
 *   no emails or texts, no participants. Krayin's lead.create.after event
 *   (workflows) is fired by its controllers only, never by this import.
 * - Every lead gets the "Old lead sheet" tag; rows a person must fix also get
 *   "Fix data", with a "What to fix:" line at the top of the description.
 * - A lead is found again by its "[TXN-SHEET-<row>]" title tag: running the
 *   same file twice creates nothing new, and leads already imported are left
 *   as staff edited them.
 * - All or nothing: one failing row rolls the whole import back. --dry-run
 *   runs everything and then rolls back.
 * - Emails: same rule as the CSV import (storableEmail): a real address only
 *   when real emails are stored, otherwise a test.invalid placeholder. Leads
 *   without an email always get the placeholder, so nothing can reach them.
 */
class SheetImportService
{
    public const REQUIRED_COLUMNS = [
        'sheet_rows', 'name', 'phone', 'phone2', 'email', 'address', 'city', 'state', 'zip', 'zone', 'service',
        'source', 'source_detail', 'date_entered', 'appointment_date', 'sheet_stage', 'sold_amount',
        'pipeline', 'target_stage', 'fix_data', 'what_to_fix', 'own_contact', 'notes', 'contact_log',
    ];

    public const SHEET_TAG = ['name' => 'Old lead sheet', 'color' => '#6B7280'];

    public const FIX_TAG = ['name' => 'Fix data', 'color' => '#D97706'];

    private const TARGET_ROLES = [
        'monthly-emails' => StageRoles::MONTHLY_EMAILS,
        'needs-review' => StageRoles::NEEDS_REVIEW,
    ];

    private array $stageCache = [];

    private array $sourceCache = [];

    private array $tagCache = [];

    public function __construct(
        private LeadRepository $leads,
        private PersonRepository $persons,
        private PipelineRepository $pipelines,
        private StageRoles $roles,
    ) {}

    /**
     * @return array{rows: int, created: int, existing: int, contacts_new: int, contacts_matched: int,
     *               emails_real: int, emails_placeholder: int, fix_data: int, by_stage: array<string, int>, errors: list<string>, dry_run: bool}
     */
    public function import(string $path, bool $dryRun = false): array
    {
        $result = [
            'rows' => 0, 'created' => 0, 'existing' => 0, 'contacts_new' => 0, 'contacts_matched' => 0,
            'emails_real' => 0, 'emails_placeholder' => 0,
            'fix_data' => 0, 'by_stage' => [], 'errors' => [], 'dry_run' => $dryRun,
        ];

        [$rows, $errors] = $this->read($path);
        $result['rows'] = count($rows);

        if ($errors || ($errors = $this->preflight($rows))) {
            $result['errors'] = $errors;

            return $result;
        }

        DB::beginTransaction();

        try {
            foreach ($rows as $row) {
                try {
                    $this->importRow($row, $result);
                } catch (Throwable $exception) {
                    $reason = $exception->errorInfo[2] ?? $exception->getMessage();

                    throw new RuntimeException("Sheet row {$row['marker']}: {$reason}", 0, $exception);
                }
            }
        } catch (Throwable $exception) {
            DB::rollBack();
            $result['errors'][] = $exception->getMessage().' Nothing was saved.';

            return $result;
        }

        if ($dryRun) {
            DB::rollBack();

            return $result;
        }

        DB::commit();

        PipelineEvents::record('leads_imported', "Imported {$result['created']} leads from the old lead sheet"
            .($result['existing'] ? " ({$result['existing']} already there)" : ''), array_intersect_key($result, array_flip(['rows', 'created', 'existing', 'fix_data', 'by_stage'])));

        ksort($result['by_stage']);

        return $result;
    }

    // ---------------------------------------------------------------------
    // Read and check
    // ---------------------------------------------------------------------

    /** @return array{0: list<array>, 1: list<string>} */
    private function read(string $path): array
    {
        $handle = @fopen($path, 'r');

        if (! $handle) {
            return [[], ["The file {$path} could not be read."]];
        }

        try {
            $header = fgetcsv($handle, escape: '');

            if (! $header || $header === [null]) {
                return [[], ['The file is empty.']];
            }

            $header = array_map(fn ($name) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $name))), $header);

            if ($missing = array_diff(self::REQUIRED_COLUMNS, $header)) {
                return [[], ['This is not the cleaned lead sheet (leads-cleaned.csv): missing columns '.implode(', ', $missing).'.']];
            }

            $rows = $errors = $seen = [];
            $line = 1;

            while (($values = fgetcsv($handle, escape: '')) !== false) {
                $line++;

                if ($values === [null]) {
                    continue;
                }

                $row = [];

                foreach ($header as $index => $name) {
                    $row[$name] = trim((string) ($values[$index] ?? ''));
                }

                $first = (int) strtok($row['sheet_rows'], ' ');

                if ($first < 1) {
                    $errors[] = "Line {$line}: sheet_rows is empty.";

                    continue;
                }

                if ($row['name'] === '') {
                    $errors[] = "Line {$line}: name is empty.";
                }

                if (! in_array($row['target_stage'], ['monthly-emails', 'needs-review', 'won', 'lost'], true)) {
                    $errors[] = "Line {$line}: unknown target_stage \"{$row['target_stage']}\".";
                }

                if (! in_array($row['pipeline'], ['standard', 'roof'], true)) {
                    $errors[] = "Line {$line}: unknown pipeline \"{$row['pipeline']}\".";
                }

                $row['marker'] = "[TXN-SHEET-{$first}]";

                if (isset($seen[$row['marker']])) {
                    $errors[] = "Line {$line}: sheet row {$first} appears twice.";
                }

                $seen[$row['marker']] = true;
                $row['phone_clean'] = ContactDataNormalizer::phone($row['phone']);
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        if (! $rows && ! $errors) {
            $errors[] = 'The file has no lead rows.';
        }

        return [$rows, $errors];
    }

    /** Every pipeline/stage the file needs must exist before anything is saved. */
    private function preflight(array $rows): array
    {
        $errors = [];

        foreach (collect($rows)->map(fn ($row) => $row['pipeline'].'|'.$row['target_stage'])->unique() as $key) {
            [$pipeline, $target] = explode('|', $key);

            try {
                $this->stage($pipeline, $target);
            } catch (RuntimeException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        return $errors;
    }

    /** @return array{0: int, 1: int, 2: string} pipeline id, stage id, label */
    private function stage(string $pipeline, string $target): array
    {
        return $this->stageCache["{$pipeline}|{$target}"] ??= (function () use ($pipeline, $target) {
            $pipelineId = $pipeline === 'roof'
                ? $this->roles->pipelineWith(StageRoles::WAITING_ROOF_REPORT)
                : (int) $this->pipelines->getDefaultPipeline()?->id;

            if (! $pipelineId) {
                throw new RuntimeException($pipeline === 'roof'
                    ? 'No roof pipeline: no stage has the "Waiting for roof report" role (Settings > TXN Settings > Stage rules).'
                    : 'Krayin has no default pipeline.');
            }

            $stageId = isset(self::TARGET_ROLES[$target])
                ? $this->roles->stageId($pipelineId, self::TARGET_ROLES[$target])
                : (int) DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipelineId)->where('code', $target)->value('id');

            $pipelineName = DB::table('lead_pipelines')->where('id', $pipelineId)->value('name');

            if (! $stageId) {
                throw new RuntimeException(isset(self::TARGET_ROLES[$target])
                    ? "Pipeline \"{$pipelineName}\" has no stage with the \"".StageRoles::label(self::TARGET_ROLES[$target]).'" role (Settings > TXN Settings > Stage rules).'
                    : "Pipeline \"{$pipelineName}\" has no \"{$target}\" stage.");
            }

            $stageName = DB::table('lead_pipeline_stages')->where('id', $stageId)->value('name');

            return [$pipelineId, (int) $stageId, "{$pipelineName} > {$stageName}"];
        })();
    }

    // ---------------------------------------------------------------------
    // Import one lead
    // ---------------------------------------------------------------------

    private function importRow(array $row, array &$result): void
    {
        $escaped = addcslashes($row['marker'], '%_\\');
        $exists = Lead::query()->where('title', 'like', "%{$escaped}%")->exists();

        if ($exists) {
            $result['existing']++;

            return;
        }

        [$pipelineId, $stageId, $label] = $this->stage($row['pipeline'], $row['target_stage']);
        $settings = config('lead_triage.import');
        $closed = in_array($row['target_stage'], ['won', 'lost'], true);

        $person = $this->person($row, $result);

        $prefix = implode(' - ', array_filter([$row['service'], $row['name']]));
        $title = trim(mb_substr($prefix, 0, 255 - strlen($row['marker']) - 1).' '.$row['marker']);
        $value = is_numeric($row['sold_amount']) ? (float) $row['sold_amount'] : 0;

        $lead = $this->leads->create(array_filter([
            'entity_type' => 'leads',
            'title' => $title,
            'description' => $this->description($row),
            'lead_value' => $value,
            'status' => 1,
            'lead_source_id' => $this->sourceId($row['source']),
            'lead_type_id' => $settings['type_id'],
            'user_id' => $settings['owner_id'],
            'lead_pipeline_id' => $pipelineId,
            'lead_pipeline_stage_id' => $stageId,
            'person' => ['id' => $person->id],
            'closed_at' => $closed ? now() : null,
            'lost_reason' => $row['target_stage'] === 'lost'
                ? ($row['sheet_stage'] === 'Lost' ? 'Lost (old lead sheet)' : 'Do not call (old lead sheet)')
                : null,
            'csv_service_name' => $row['service'] ?: null,
            'csv_received_at' => $row['date_entered'] ? $row['date_entered'].' 00:00:00' : null,
        ], fn ($v) => $v !== null));

        $tags = [$this->tagId(self::SHEET_TAG)];

        if ($row['fix_data'] === '1') {
            $tags[] = $this->tagId(self::FIX_TAG);
            $result['fix_data']++;
        }

        $lead->tags()->syncWithoutDetaching($tags);

        $result['created']++;
        $key = $label.($row['fix_data'] === '1' ? ' (Fix data)' : '');
        $result['by_stage'][$key] = ($result['by_stage'][$key] ?? 0) + 1;
    }

    private function person(array $row, array &$result): Person
    {
        $email = $row['email'] !== '' ? $this->storableEmail($row['email']) : null;

        // Real email on the sheet, but stored as a placeholder (email guard on,
        // store_real_emails off): the monthly email could not reach this lead.
        if ($row['email'] !== '') {
            $result[$email === null ? 'emails_placeholder' : 'emails_real']++;
        }

        if ($row['own_contact'] !== '1') {
            $person = $this->personWithPhone($row['phone_clean']) ?? $this->personWithEmail($email);

            if ($person) {
                $result['contacts_matched']++;

                return $person;
            }
        }

        $numbers = [];

        foreach (array_filter([$row['phone'], ...explode(' | ', $row['phone2'])]) as $number) {
            $clean = ContactDataNormalizer::phone($number) ?? $number;

            if (! in_array($clean, array_column($numbers, 'value'), true)) {
                $numbers[] = ['value' => $clean, 'label' => $numbers ? 'Other' : 'Work'];
            }
        }

        $person = $this->persons->create(array_filter([
            'entity_type' => 'persons',
            'name' => $row['name'],
            'emails' => [['value' => $email ?? 'pending-'.bin2hex(random_bytes(8)).'@test.invalid', 'label' => 'Work']],
            'contact_numbers' => $numbers ?: null,
            'user_id' => config('lead_triage.import.owner_id'),
            'csv_address' => $row['address'],
            'csv_city' => $row['city'],
            'csv_state_province' => $row['state'],
            'csv_postal_code' => $row['zip'],
        ], fn ($value) => $value !== null && $value !== ''));

        if ($email === null) {
            $person->emails = [['value' => "contact{$person->id}@test.invalid", 'label' => 'Work']];
            $person->unique_id = LeadCsvImportService::uniqueId($person);
            $person->save();
        }

        $result['contacts_new']++;

        return $person;
    }

    private function personWithPhone(?string $phone): ?Person
    {
        if ($phone === null) {
            return null;
        }

        return Person::query()
            ->where('contact_numbers', 'like', '%'.addcslashes($phone, '%_\\').'%')
            ->orderBy('id')
            ->get()
            ->first(fn (Person $person) => collect($person->contact_numbers ?? [])
                ->contains(fn ($entry) => ContactDataNormalizer::phone($entry['value'] ?? null) === $phone));
    }

    private function personWithEmail(?string $email): ?Person
    {
        if ($email === null) {
            return null;
        }

        return Person::query()
            ->where('emails', 'like', '%'.addcslashes($email, '%_\\').'%')
            ->orderBy('id')
            ->get()
            ->first(fn (Person $person) => collect($person->emails ?? [])
                ->contains(fn ($entry) => strtolower(trim($entry['value'] ?? '')) === $email));
    }

    /** Same rule as LeadCsvImportService::storableEmail. */
    private function storableEmail(string $email): ?string
    {
        $email = strtolower($email);
        $allowed = array_map('strtolower', config('mail_guard.allowed_recipients', []));

        return ! config('txn.guard_email', true) || config('lead_triage.import.store_real_emails') || in_array($email, $allowed, true) ? $email : null;
    }

    /** Krayin lead source by name (Settings > Sources); added when missing. */
    private function sourceId(string $name): int
    {
        $name = $name !== '' && $name !== 'Unknown' ? $name : 'Old lead sheet';

        return $this->sourceCache[$name] ??= (int) (DB::table('lead_sources')->where('name', $name)->value('id')
            ?: DB::table('lead_sources')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]));
    }

    private function tagId(array $tag): int
    {
        return $this->tagCache[$tag['name']] ??= (function () use ($tag) {
            $class = TagProxy::modelClass();

            return (int) ($class::query()->where('name', $tag['name'])->value('id')
                ?: $class::create($tag + ['user_id' => config('lead_triage.import.owner_id', 1)])->id);
        })();
    }

    private function description(array $row): string
    {
        $lines = [];

        if ($row['what_to_fix'] !== '') {
            array_push($lines, "What to fix: {$row['what_to_fix']}", '');
        }

        $lines[] = 'From the old TXN lead sheet (row '.str_replace(' ', ', ', $row['sheet_rows']).')';

        foreach ([
            'Source' => trim($row['source'].($row['source_detail'] !== '' ? " - {$row['source_detail']}" : '')),
            'Service requested' => $row['service'],
            'Date entered' => $row['date_entered'],
            'Appointment date' => $row['appointment_date'],
            'First contact' => $row['first_contact'] ?? '',
            'Last contact' => $row['last_contact'] ?? '',
            'Next follow-up' => $row['next_follow_up'] ?? '',
            'Stage on the sheet' => $row['sheet_stage'],
            'Sold amount' => $row['sold_amount'] !== '' ? '$'.$row['sold_amount'] : '',
            'Service zone' => $row['zone'],
            'Other phone' => $row['phone2'],
            'Address' => implode(', ', array_filter([$row['address'], $row['city'], trim($row['state'].' '.$row['zip'])])),
        ] as $label => $value) {
            if ($value !== '') {
                $lines[] = "{$label}: {$value}";
            }
        }

        if ($row['notes'] !== '') {
            array_push($lines, '', 'Notes:', $row['notes']);
        }

        if ($row['contact_log'] !== '') {
            array_push($lines, '', 'Contact log:', $row['contact_log']);
        }

        return implode("\n", $lines);
    }
}
