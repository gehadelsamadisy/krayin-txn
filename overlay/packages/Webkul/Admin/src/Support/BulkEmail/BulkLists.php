<?php

namespace Webkul\Admin\Support\BulkEmail;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Support\Contact\StageRoles;

/**
 * The lists a bulk email goes to (txn_bulk_lists):
 *  - import: emails pasted or uploaded (an event's sign-up sheet), kept in
 *    txn_bulk_list_members. These people are NOT contacts or leads;
 *  - stage: the leads now in a stage (Monthly Emails), read live, so a lead
 *    that moves in or out is in or out of the next send.
 */
final class BulkLists
{
    /** Placeholder addresses Krayin gives contacts without a real email (never emailed). */
    private const FAKE_DOMAINS = ['test.invalid', 'example.invalid'];

    public static function find(int $id): ?object
    {
        return DB::table('txn_bulk_lists')->find($id);
    }

    /** The list of the leads in Monthly Emails (made by the migration). */
    public static function monthlyList(): ?object
    {
        return DB::table('txn_bulk_lists')->where('source', 'stage')->where('stage_role', StageRoles::MONTHLY_EMAILS)->orderBy('id')->first();
    }

    /** A clean address (lower case), or null when it is not a usable email. */
    public static function email(?string $value): ?string
    {
        $value = strtolower(trim((string) $value, " \t\r\n<>\"'"));
        $value = preg_replace('/^mailto:/', '', $value);

        if ($value === '' || mb_strlen($value) > 191 || ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $domain = substr(strrchr($value, '@'), 1);

        return in_array($domain, self::FAKE_DOMAINS, true) || str_starts_with($value, 'pending-') ? null : $value;
    }

    /**
     * Pasted text or an uploaded CSV -> rows. One person per line:
     * "email", "email, first name", "first name, email", "Name <email>",
     * separated by commas, semicolons or tabs. A first line with an "email"
     * column is read as a header (columns "first name" / "name" give the name).
     *
     * @return array{rows: list<array{email: string, first_name: ?string}>, invalid: list<string>, duplicates: int}
     */
    public static function parse(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', str_replace(["\r\n", "\r"], "\n", $text));
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($line) => $line !== ''));
        $delimiter = self::delimiter($lines[0] ?? '');
        $emailColumn = $nameColumn = null;

        // Header row: a cell that says "email" (and is not an address).
        if ($lines) {
            $cells = array_map(fn ($cell) => strtolower(trim($cell)), str_getcsv($lines[0], $delimiter));

            foreach ($cells as $index => $cell) {
                if ($emailColumn === null && str_contains($cell, 'mail') && ! self::email($cell)) {
                    $emailColumn = $index;
                }
            }

            if ($emailColumn !== null) {
                foreach ($cells as $index => $cell) {
                    if (preg_match('/^first[\s_-]*name$/', $cell)) {
                        $nameColumn = $index;
                    }
                }

                if ($nameColumn === null) {
                    foreach ($cells as $index => $cell) {
                        if ($nameColumn === null && preg_match('/name/', $cell)) {
                            $nameColumn = $index;
                        }
                    }
                }

                array_shift($lines);
            }
        }

        $rows = [];
        $invalid = [];
        $duplicates = 0;

        foreach ($lines as $line) {
            $email = $name = null;

            // "Jane Doe <jane@x.com>"
            if (preg_match('/^(.*?)<([^<>]+@[^<>]+)>/', $line, $match) && self::email($match[2])) {
                $email = self::email($match[2]);
                $name = trim($match[1], " \t,;\"'");
            } else {
                // With a header every line uses its delimiter; pasted lines may mix them.
                $cells = array_map('trim', str_getcsv($line, $emailColumn !== null ? $delimiter : self::delimiter($line)));

                if ($emailColumn !== null) {
                    $email = self::email($cells[$emailColumn] ?? '');
                    $name = $nameColumn !== null ? ($cells[$nameColumn] ?? null) : null;
                } else {
                    foreach ($cells as $cell) {
                        if (! $email && ($found = self::email($cell))) {
                            $email = $found;
                        } elseif ($name === null && $cell !== '' && ! str_contains($cell, '@')) {
                            $name = $cell;
                        }
                    }
                }
            }

            if (! $email) {
                $invalid[] = mb_substr($line, 0, 120);

                continue;
            }

            if (isset($rows[$email])) {
                $duplicates++;

                continue;
            }

            $rows[$email] = ['email' => $email, 'first_name' => self::firstName($name)];
        }

        return ['rows' => array_values($rows), 'invalid' => $invalid, 'duplicates' => $duplicates];
    }

    /** "Jane Doe" -> "Jane"; nothing usable -> null. */
    public static function firstName(?string $name): ?string
    {
        $first = trim((string) strtok(trim((string) $name), " \t"));

        return $first === '' || str_contains($first, '@') ? null : mb_substr(mb_convert_case($first, MB_CASE_TITLE), 0, 100);
    }

    /**
     * Adds rows to an imported list; an address already on it is left as it is.
     *
     * @return array{added: int, already: int}
     */
    public static function add(int $listId, array $rows): array
    {
        $added = 0;

        foreach (array_chunk($rows, 500) as $chunk) {
            $added += DB::table('txn_bulk_list_members')->insertOrIgnore(array_map(fn ($row) => [
                'list_id' => $listId,
                'email' => $row['email'],
                'first_name' => $row['first_name'] ?? null,
                'created_at' => now(),
            ], $chunk));
        }

        DB::table('txn_bulk_lists')->where('id', $listId)->update(['updated_at' => now()]);

        return ['added' => $added, 'already' => count($rows) - $added];
    }

    /**
     * Everyone on the list, one row per address:
     * email, first_name, person_id, lead_id (the last two for stage lists).
     *
     * @return Collection<int, array{email: string, first_name: ?string, person_id: ?int, lead_id: ?int}>
     */
    public static function members(object $list): Collection
    {
        if ($list->source !== 'stage') {
            return DB::table('txn_bulk_list_members')->where('list_id', $list->id)->orderBy('id')->get()
                ->map(fn ($row) => ['email' => $row->email, 'first_name' => $row->first_name, 'person_id' => null, 'lead_id' => null]);
        }

        $stageIds = app(StageRoles::class)->stageIds([(string) $list->stage_role]);

        if (! $stageIds) {
            return collect();
        }

        $members = [];

        $rows = DB::table('leads as l')
            ->join('persons as p', 'p.id', '=', 'l.person_id')
            ->whereIn('l.lead_pipeline_stage_id', $stageIds)
            ->orderBy('l.id')
            ->get(['l.id as lead_id', 'p.id as person_id', 'p.name', 'p.emails']);

        foreach ($rows as $row) {
            $email = collect(json_decode((string) $row->emails, true) ?: [])
                ->map(fn ($item) => self::email(is_array($item) ? ($item['value'] ?? '') : (string) $item))
                ->filter()
                ->first();

            if ($email && ! isset($members[$email])) {
                $members[$email] = ['email' => $email, 'first_name' => self::firstName($row->name), 'person_id' => (int) $row->person_id, 'lead_id' => (int) $row->lead_id];
            }
        }

        return collect(array_values($members));
    }

    /** How many on the list (stage lists: leads with a usable email). */
    public static function count(object $list): int
    {
        return $list->source === 'stage'
            ? self::members($list)->count()
            : DB::table('txn_bulk_list_members')->where('list_id', $list->id)->count();
    }

    /** For the stage list: leads in the stage without a usable email (they can't get it). */
    public static function withoutEmail(object $list): int
    {
        if ($list->source !== 'stage') {
            return 0;
        }

        $stageIds = app(StageRoles::class)->stageIds([(string) $list->stage_role]);

        return $stageIds ? max(0, DB::table('leads')->whereIn('lead_pipeline_stage_id', $stageIds)->count() - self::members($list)->count()) : 0;
    }

    private static function delimiter(string $line): string
    {
        $counts = ["\t" => substr_count($line, "\t"), ';' => substr_count($line, ';'), ',' => substr_count($line, ',')];
        arsort($counts);

        return reset($counts) > 0 ? array_key_first($counts) : ',';
    }
}
