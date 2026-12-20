<?php

namespace Webkul\Admin\Support\Search;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;
use Webkul\Admin\Support\BulkEmail\BulkLists;
use Webkul\Admin\Support\BulkEmail\Unsubscribes;
use Webkul\Contact\Models\Person;

/**
 * Leads > Find & export (LeadFinderController): search leads by any of their
 * fields or their contact's fields, show the columns staff choose, and hand
 * the matches (or a selection) to the CSV export, "Copy emails" or a bulk
 * email list.
 *
 * Fields (fields()): the lead's own columns (title, stage, pipeline, owner,
 * dates, ...), the contact's (name, emails, phones, organization), a few
 * derived ones (Marketplace from the [TXN-YELP-…] / [TXN-ANGI-…] title tag,
 * tags) and EVERY custom field of leads and contacts from Krayin's
 * attributes table (ZIP, city, address, service, ...), so a field added in
 * Settings > Attributes is searchable without a code change.
 *
 * A search (criteria()) is a list of conditions "field · operator · value",
 * matched all together or any of them, plus an optional free text searched in
 * the fields staff tick. One row per lead; a lead without a contact has empty
 * contact columns. Leads staff may not see (Krayin's user permissions) are
 * never returned.
 *
 * Read-only: nothing here changes a lead or a contact.
 */
final class LeadFinder
{
    public const OPERATORS = [
        'contains' => 'contains',
        'any_of' => 'is any of (a list)',
        'is' => 'is exactly',
        'starts' => 'starts with',
        'not_contains' => 'does not contain',
        'eq' => 'is',
        'gte' => 'is at least',
        'lte' => 'is at most',
        'between' => 'is between',
        'on' => 'is on',
        'after' => 'is on or after',
        'before' => 'is on or before',
        'last_days' => 'is in the last … days',
        'in' => 'is any of',
        'not_in' => 'is none of',
        'yes' => 'is Yes',
        'no' => 'is No',
        'empty' => 'is empty',
        'filled' => 'is not empty',
    ];

    /** Operators offered per field type, the first one is the default. */
    public const TYPE_OPERATORS = [
        'text' => ['contains', 'any_of', 'is', 'starts', 'not_contains', 'empty', 'filled'],
        'number' => ['eq', 'gte', 'lte', 'between', 'empty', 'filled'],
        'date' => ['on', 'after', 'before', 'between', 'last_days', 'empty', 'filled'],
        'choice' => ['in', 'not_in', 'empty', 'filled'],
        'bool' => ['yes', 'no'],
    ];

    /** One line under the value box, per operator (the field's own help comes first). */
    public const OPERATOR_HELP = [
        'contains' => 'Finds the text anywhere in the field. Capitals don\'t matter.',
        'any_of' => 'Paste as many as you like, separated by commas or new lines. A value ending in * matches everything starting with it.',
        'is' => 'The whole field must be exactly this (capitals don\'t matter).',
        'starts' => 'The field must begin with this.',
        'not_contains' => 'Leaves out every lead whose field contains this. Empty fields are kept.',
        'between' => 'Both ends are included.',
        'last_days' => 'Counts back from today: 7 = this week and the 6 days before.',
        'in' => 'Tick one or more: a lead matches if it has any of them.',
        'not_in' => 'Tick one or more: leads with any of them are left out.',
        'empty' => 'The field has no value.',
        'filled' => 'The field has any value.',
    ];

    public const SORTS = [
        'newest' => 'Newest lead first',
        'oldest' => 'Oldest lead first',
        'name' => 'Contact name A → Z',
        'name_desc' => 'Contact name Z → A',
    ];

    public const PER_PAGE = [50, 100, 250, 500];

    /** Most leads one export, copy or list action handles. */
    public const MAX_ROWS = 50000;

    /** Most conditions in one search. */
    private const MAX_CONDITIONS = 25;

    private ?array $fields = null;

    /** Select-attribute options, attribute id => [option id => name]. */
    private array $options = [];

    // =========================================================================
    // Fields
    // =========================================================================

    /**
     * key => [label, group, type (text|number|date|choice|bool), help,
     *         kind (column|json|attr|marketplace|tags|virtual), expr, options,
     *         filter (searchable by a condition), search (free text),
     *         flags: zip, phone, utc, multi, entity, attribute_id, value_column, attribute_type, code].
     */
    public function fields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        $f = [];
        $add = function (string $key, array $field) use (&$f) {
            $f[$key] = $field + ['options' => [], 'filter' => true, 'search' => false, 'zip' => false, 'phone' => false, 'utc' => false, 'multi' => false, 'expr' => null];
        };

        $pick = fn (string $table, string $label = 'name') => $this->safe(fn () => DB::table($table)->orderBy($label)->pluck($label, 'id')->map(fn ($v) => (string) $v)->all(), []);

        // ---- The lead ----
        $add('lead.id', ['label' => 'Lead ID', 'group' => 'Lead', 'type' => 'number', 'kind' => 'column', 'expr' => 'l.id',
            'help' => 'Lead ID: the number at the end of the lead\'s address (…/leads/view/123).']);
        $add('lead.title', ['label' => 'Lead title', 'group' => 'Lead', 'type' => 'text', 'kind' => 'column', 'expr' => 'l.title', 'search' => true,
            'help' => 'Lead title: usually the service and the customer\'s name, e.g. "Gutter cleaning - Jane Doe".']);
        $add('lead.description', ['label' => 'Description', 'group' => 'Lead', 'type' => 'text', 'kind' => 'column', 'expr' => 'l.description', 'search' => true,
            'help' => 'Description: the lead\'s description text in Krayin.']);
        $add('lead.received', ['label' => 'Received (added to Krayin)', 'group' => 'Lead', 'type' => 'date', 'kind' => 'column', 'expr' => 'l.created_at', 'utc' => true,
            'help' => 'Received: the day the lead was added to Krayin, in '.self::timezoneLabel().'.']);
        $add('lead.marketplace', ['label' => 'Marketplace (Yelp / Angi)', 'group' => 'Lead', 'type' => 'choice', 'kind' => 'marketplace',
            'options' => ['yelp' => 'Yelp', 'angi' => 'Angi', 'other' => 'Other (added by hand)'],
            'help' => 'Marketplace: where the lead came from, read from the lead\'s [TXN-YELP-…] / [TXN-ANGI-…] tag. Other = added in Krayin by hand.']);
        $add('lead.pipeline', ['label' => 'Pipeline', 'group' => 'Lead', 'type' => 'choice', 'kind' => 'column', 'expr' => 'l.lead_pipeline_id',
            'options' => $pick('lead_pipelines'),
            'help' => 'Pipeline: the main pipeline or Roof Replacement.']);
        $add('lead.stage', ['label' => 'Stage', 'group' => 'Lead', 'type' => 'choice', 'kind' => 'column', 'expr' => 'l.lead_pipeline_stage_id',
            'options' => $this->stageOptions(),
            'help' => 'Stage: tick the stages to include (each pipeline\'s stages are listed with its name).']);
        $add('lead.value', ['label' => 'Lead value', 'group' => 'Lead', 'type' => 'number', 'kind' => 'column', 'expr' => 'l.lead_value',
            'help' => 'Lead value: the amount on the lead, a number like 2500.']);
        $add('lead.source', ['label' => 'Source', 'group' => 'Lead', 'type' => 'choice', 'kind' => 'column', 'expr' => 'l.lead_source_id',
            'options' => $pick('lead_sources'),
            'help' => 'Source: Krayin\'s source of the lead (for Yelp or Angi use Marketplace).']);
        $add('lead.type', ['label' => 'Type', 'group' => 'Lead', 'type' => 'choice', 'kind' => 'column', 'expr' => 'l.lead_type_id',
            'options' => $pick('lead_types'),
            'help' => 'Type: Krayin\'s lead type.']);
        $add('lead.owner', ['label' => 'Sales owner', 'group' => 'Lead', 'type' => 'choice', 'kind' => 'column', 'expr' => 'l.user_id',
            'options' => $pick('users'),
            'help' => 'Sales owner: the Krayin user the lead belongs to.']);
        $add('lead.tags', ['label' => 'Tags', 'group' => 'Lead', 'type' => 'choice', 'kind' => 'tags',
            'options' => $pick('tags'),
            'help' => 'Tags: tick one or more tags, e.g. "Needs review".']);
        $add('lead.link', ['label' => 'Link to the lead', 'group' => 'Lead', 'type' => 'text', 'kind' => 'virtual', 'filter' => false,
            'help' => 'The lead\'s address in Krayin (column only).']);

        // ---- The contact ----
        $add('person.name', ['label' => 'Contact name', 'group' => 'Contact', 'type' => 'text', 'kind' => 'column', 'expr' => 'p.name', 'search' => true,
            'help' => 'Contact name: part of a name finds it ("Jane" finds Jane Doe and Mary Jane).']);
        $add('person.first_name', ['label' => 'First name', 'group' => 'Contact', 'type' => 'text', 'kind' => 'virtual', 'filter' => false,
            'help' => 'The first word of the contact\'s name, for "Hi Jane" in emails (column only).']);
        $add('person.email', ['label' => 'Email', 'group' => 'Contact', 'type' => 'text', 'kind' => 'json', 'expr' => 'p.emails', 'search' => true,
            'help' => 'Email: part of an address finds it ("@gmail.com" finds every Gmail address). A contact with several addresses matches on any of them.']);
        $add('person.phone', ['label' => 'Phone', 'group' => 'Contact', 'type' => 'text', 'kind' => 'json', 'expr' => 'p.contact_numbers', 'search' => true, 'phone' => true,
            'help' => 'Phone: type the digits in any format; "713 555" and "(713) 555-" find the same numbers.']);
        $add('person.job_title', ['label' => 'Job title', 'group' => 'Contact', 'type' => 'text', 'kind' => 'column', 'expr' => 'p.job_title', 'search' => true,
            'help' => 'Job title: the contact\'s job title in Krayin.']);
        $add('person.organization', ['label' => 'Organization', 'group' => 'Contact', 'type' => 'text', 'kind' => 'column', 'expr' => 'o.name', 'search' => true,
            'help' => 'Organization: the company the contact belongs to in Krayin.']);
        $add('person.unsubscribed', ['label' => 'Unsubscribed', 'group' => 'Contact', 'type' => 'text', 'kind' => 'virtual', 'filter' => false,
            'help' => '"Yes" when the contact\'s email is on the unsubscribed list (column only).']);

        // ---- Every custom field of leads and contacts (Settings > Attributes) ----
        foreach (['leads' => ['la', 'Lead field'], 'persons' => ['pa', 'Contact field']] as $entity => [$prefix, $group]) {
            foreach ($this->customAttributes($entity) as $attribute) {
                $type = match ($attribute->type) {
                    'text', 'textarea', 'email', 'phone', 'address' => 'text',
                    'price' => 'number',
                    'boolean' => 'bool',
                    'select', 'multiselect', 'checkbox' => 'choice',
                    'date', 'datetime' => 'date',
                    default => null,
                };
                $column = Person::$attributeTypeFields[$attribute->type] ?? null;

                if (! $type || ! $column) {
                    continue;
                }

                $code = mb_strtolower((string) $attribute->code.' '.(string) $attribute->name);
                $zip = (bool) preg_match('/postal|zip/', $code);
                $phone = $attribute->type === 'phone' || (bool) preg_match('/phone|mobile|cell/', $code);

                $add("{$prefix}.{$attribute->id}", [
                    'label' => (string) $attribute->name,
                    'group' => $group,
                    'type' => $type,
                    'kind' => 'attr',
                    'entity' => $entity,
                    'attribute_id' => (int) $attribute->id,
                    'attribute_type' => (string) $attribute->type,
                    'code' => (string) $attribute->code,
                    'value_column' => $column,
                    'multi' => in_array($attribute->type, ['multiselect', 'checkbox'], true),
                    'options' => $type === 'choice' ? $this->attributeOptions((int) $attribute->id) : [],
                    'search' => $type === 'text',
                    'zip' => $zip,
                    'phone' => $phone,
                    'help' => $this->attributeHelp((string) $attribute->name, $code, $type, $zip, $phone),
                ]);
            }
        }

        return $this->fields = $f;
    }

    /** The help line for a custom field, by what it holds. */
    private function attributeHelp(string $name, string $code, string $type, bool $zip, bool $phone): string
    {
        return match (true) {
            $zip => 'ZIP codes: paste as many as you like, separated by commas or new lines. A prefix like 770* matches every ZIP starting with 770.',
            $phone => "{$name}: type the digits in any format; \"713 555\" and \"(713) 555-\" find the same numbers.",
            (bool) preg_match('/city|town/', $code) => 'Cities: type one, or choose "is any of" and paste several, separated by commas or new lines. Spelling must match; capitals don\'t matter.',
            (bool) preg_match('/state|province/', $code) => 'States: "TX" or "Texas", as stored on the contact. Paste several with "is any of".',
            (bool) preg_match('/address|street/', $code) => 'Address: part of the street finds it ("Oak St" finds 12 Oak St and 400 Oak St).',
            (bool) preg_match('/service/', $code) => 'Service: what the customer asked for, e.g. "gutter" finds Gutter cleaning and Gutter repair.',
            $type === 'date' => "{$name}: pick a day. \"in the last … days\" counts back from today.",
            $type === 'number' => "{$name}: a number; \"is between\" takes two.",
            $type === 'choice' => "{$name}: tick one or more values.",
            $type === 'bool' => "{$name}: Yes or No.",
            default => "{$name}: \"contains\" finds the text anywhere; \"is any of\" takes a list separated by commas or new lines (a value ending in * matches everything starting with it).",
        };
    }

    private function customAttributes(string $entity): array
    {
        return $this->safe(fn () => DB::table('attributes')
            ->where('entity_type', $entity)
            ->where('is_user_defined', true)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name', 'code', 'type'])
            ->all(), []);
    }

    private function attributeOptions(int $attributeId): array
    {
        return $this->options[$attributeId] ??= $this->safe(fn () => DB::table('attribute_options')->where('attribute_id', $attributeId)
            ->orderBy('sort_order')->orderBy('id')->pluck('name', 'id')->map(fn ($v) => (string) $v)->all(), []);
    }

    /** Stage id => "Pipeline › Stage", in board order. */
    private function stageOptions(): array
    {
        return $this->safe(fn () => DB::table('lead_pipeline_stages as s')
            ->join('lead_pipelines as p', 'p.id', '=', 's.lead_pipeline_id')
            ->orderBy('p.id')->orderBy('s.sort_order')
            ->get(['s.id', 's.name', 'p.name as pipeline'])
            ->mapWithKeys(fn ($s) => [$s->id => "{$s->pipeline} › {$s->name}"])
            ->all(), []);
    }

    /** The first custom field whose code matches $pattern ("la.12"), or null. */
    public function fieldByCode(string $prefix, string $pattern): ?string
    {
        foreach ($this->fields() as $key => $field) {
            if (str_starts_with($key, "{$prefix}.") && $field['kind'] === 'attr' && preg_match($pattern, mb_strtolower($field['code'].' '.$field['label']))) {
                return $key;
            }
        }

        return null;
    }

    /** Columns shown when staff haven't chosen any: name, email, phone, ZIP, city, service, stage, received. */
    public function defaultColumns(): array
    {
        return array_values(array_filter([
            'person.name', 'person.email', 'person.phone',
            $this->fieldByCode('pa', '/postal|zip/'),
            $this->fieldByCode('pa', '/city/'),
            $this->fieldByCode('la', '/service_name|service/'),
            'lead.stage', 'lead.received',
        ]));
    }

    /** What a new search starts with: one ZIP condition (when a ZIP field exists). */
    public function starterConditions(): array
    {
        $zip = $this->fieldByCode('pa', '/postal|zip/') ?? $this->fieldByCode('la', '/postal|zip/');

        return $zip ? [['field' => $zip, 'op' => 'any_of', 'v' => '', 'v2' => '', 'vs' => []]] : [];
    }

    // =========================================================================
    // Reading a search from the request
    // =========================================================================

    /**
     * The search in $input (query string or a posted copy of it):
     *   f[i][field|op|v|v2|vs[]]  conditions; match = all|any
     *   q, in[]                    free text and the fields to search it in
     *   cols[], sort, per_page
     * Unknown fields, operators and empty values are dropped (listed in "ignored").
     *
     * @return array{conditions: list<array>, match: string, q: string, in: list<string>, cols: list<string>, sort: string, per_page: int, ignored: list<string>, searched: bool}
     */
    public function criteria(array $input): array
    {
        $fields = $this->fields();
        $conditions = [];
        $ignored = [];

        foreach (array_slice(array_values(array_filter((array) ($input['f'] ?? []), 'is_array')), 0, self::MAX_CONDITIONS) as $row) {
            $key = (string) ($row['field'] ?? '');
            $field = $fields[$key] ?? null;

            if (! $field || ! $field['filter']) {
                $key !== '' && $ignored[] = "unknown field \"{$key}\"";

                continue;
            }

            $op = (string) ($row['op'] ?? '');
            $op = in_array($op, self::TYPE_OPERATORS[$field['type']], true) ? $op : self::TYPE_OPERATORS[$field['type']][0];
            $condition = [
                'field' => $key,
                'op' => $op,
                'v' => trim((string) ($row['v'] ?? '')),
                'v2' => trim((string) ($row['v2'] ?? '')),
                'vs' => array_values(array_filter(array_map('strval', (array) ($row['vs'] ?? [])), fn ($v) => $v !== '')),
            ];

            if (! $this->complete($field, $condition)) {
                // Left empty (e.g. the starter ZIP row): simply not used. Half-filled: say so.
                if ($condition['v'] !== '' || $condition['v2'] !== '') {
                    $ignored[] = "\"{$field['label']}\" needs a complete value";
                }

                continue;
            }

            $conditions[] = $condition;
        }

        $searchable = array_keys(array_filter($fields, fn ($f) => $f['search']));
        $in = array_values(array_intersect((array) ($input['in'] ?? []), $searchable));
        $cols = array_values(array_unique(array_intersect((array) ($input['cols'] ?? []), array_keys($fields))));
        $perPage = (int) ($input['per_page'] ?? 50);

        return [
            'conditions' => $conditions,
            'match' => ($input['match'] ?? 'all') === 'any' ? 'any' : 'all',
            'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 200),
            // No field ticked = every searchable field.
            'in' => $in ?: $searchable,
            'cols' => $cols,
            'sort' => isset(self::SORTS[$input['sort'] ?? '']) ? (string) $input['sort'] : 'newest',
            'per_page' => in_array($perPage, self::PER_PAGE, true) ? $perPage : 50,
            'ignored' => $ignored,
            'searched' => array_key_exists('f', $input) || array_key_exists('q', $input),
        ];
    }

    /** A condition with what its operator needs. */
    private function complete(array $field, array $c): bool
    {
        return match ($c['op']) {
            'empty', 'filled', 'yes', 'no' => true,
            'in', 'not_in' => (bool) $c['vs'],
            'between' => $field['type'] === 'date'
                ? $this->date($c['v']) !== null && $this->date($c['v2']) !== null
                : is_numeric($c['v']) && is_numeric($c['v2']),
            'last_days' => ctype_digit($c['v']) && (int) $c['v'] > 0,
            'on', 'after', 'before' => $this->date($c['v']) !== null,
            'eq', 'gte', 'lte' => is_numeric($c['v']),
            'any_of' => (bool) self::listValues($c['v']),
            default => $c['v'] !== '',
        };
    }

    /** "77002, 77003\n770*" -> ["77002", "77003", "770*"] (commas, semicolons, new lines). */
    public static function listValues(string $text): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $text) ?: []), fn ($v) => $v !== '' && $v !== '*')));
    }

    // =========================================================================
    // The query
    // =========================================================================

    /** Every matching lead, one row each, with the lead and contact columns. */
    public function query(array $criteria): Builder
    {
        $query = DB::table('leads as l')
            ->leftJoin('persons as p', 'p.id', '=', 'l.person_id')
            ->leftJoin('organizations as o', 'o.id', '=', 'p.organization_id')
            ->leftJoin('lead_pipeline_stages as s', 's.id', '=', 'l.lead_pipeline_stage_id')
            ->leftJoin('lead_pipelines as pl', 'pl.id', '=', 'l.lead_pipeline_id')
            ->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->leftJoin('lead_sources as src', 'src.id', '=', 'l.lead_source_id')
            ->leftJoin('lead_types as lt', 'lt.id', '=', 'l.lead_type_id')
            ->select(
                'l.id', 'l.title', 'l.description', 'l.lead_value', 'l.created_at', 'l.person_id',
                'p.name as person_name', 'p.emails', 'p.contact_numbers', 'p.job_title',
                'o.name as organization_name', 's.name as stage_name', 'pl.name as pipeline_name',
                'u.name as owner_name', 'src.name as source_name', 'lt.name as type_name'
            );

        // Krayin's "view only own / group" permission.
        if ($userIds = $this->safe(fn () => bouncer()->getAuthorizedUserIds(), null)) {
            $query->whereIn('l.user_id', $userIds);
        }

        $fields = $this->fields();
        $closures = [];

        foreach ($criteria['conditions'] as $c) {
            $field = $fields[$c['field']];
            $closures[] = fn (Builder $w) => $this->condition($w, $field, $c);
        }

        if ($closures) {
            $query->where(function (Builder $group) use ($closures, $criteria) {
                foreach ($closures as $closure) {
                    $criteria['match'] === 'any' ? $group->orWhere($closure) : $group->where($closure);
                }
            });
        }

        if ($criteria['q'] !== '') {
            $query->where(function (Builder $group) use ($criteria, $fields) {
                foreach ($criteria['in'] as $key) {
                    $group->orWhere(fn (Builder $w) => $this->freeText($w, $fields[$key], $criteria['q']));
                }
            });
        }

        match ($criteria['sort']) {
            'oldest' => $query->orderBy('l.id'),
            'name' => $query->orderByRaw('p.name IS NULL')->orderBy('p.name')->orderByDesc('l.id'),
            'name_desc' => $query->orderByRaw('p.name IS NULL')->orderByDesc('p.name')->orderByDesc('l.id'),
            default => $query->orderByDesc('l.id'),
        };

        return $query;
    }

    /** The matching leads limited to $ids (a selection), or all of them. */
    public function selection(array $criteria, ?array $ids): Builder
    {
        $query = $this->query($criteria);

        if ($ids !== null) {
            $query->whereIn('l.id', $ids ?: [0]);
        }

        return $query;
    }

    private function freeText(Builder $w, array $field, string $q): void
    {
        $digits = preg_replace('/\D/', '', $q);

        if ($field['phone'] && strlen($digits) < 3) {
            $w->whereRaw('1 = 0'); // a phone number is only searched by its digits

            return;
        }

        $this->condition($w, $field, ['op' => 'contains', 'v' => $q, 'v2' => '', 'vs' => []]);
    }

    /** One condition, added to $w. */
    private function condition(Builder $w, array $field, array $c): void
    {
        if ($field['kind'] === 'attr') {
            $this->attributeCondition($w, $field, $c);

            return;
        }

        if ($field['kind'] === 'marketplace') {
            $this->marketplaceCondition($w, $c);

            return;
        }

        if ($field['kind'] === 'tags') {
            $has = fn (Builder $x, ?array $ids) => $x->whereExists(fn ($s) => $s->select(DB::raw(1))->from('lead_tags as lt2')
                ->whereColumn('lt2.lead_id', 'l.id')->when($ids !== null, fn ($s) => $s->whereIn('lt2.tag_id', $ids)));

            match ($c['op']) {
                'in' => $has($w, $c['vs']),
                'not_in' => $w->whereNot(fn ($x) => $has($x, $c['vs'])),
                'empty' => $w->whereNot(fn ($x) => $has($x, null)),
                'filled' => $has($w, null),
                default => null,
            };

            return;
        }

        $json = $field['kind'] === 'json';
        $target = $json ? "LOWER(CAST({$field['expr']} AS CHAR))" : $field['expr'];

        match ($field['type']) {
            'text' => $this->textCondition($w, $target, $json, $field, $c),
            'number' => $this->numberCondition($w, $field['expr'], $c),
            'date' => $this->dateCondition($w, $field['expr'], $field['utc'], $c),
            'choice' => match ($c['op']) {
                'in' => $w->whereIn($field['expr'], $c['vs']),
                'not_in' => $w->where(fn ($x) => $x->whereNotIn($field['expr'], $c['vs'])->orWhereNull($field['expr'])),
                'empty' => $w->whereNull($field['expr']),
                'filled' => $w->whereNotNull($field['expr']),
                default => null,
            },
            default => null,
        };
    }

    /**
     * Text conditions on a column (MySQL compares without capitals) or on
     * JSON text ($json: lower-cased, a list item is matched between quotes).
     */
    private function textCondition(Builder $w, string $target, bool $json, array $field, array $c): void
    {
        $value = $c['v'];
        $raw = $json || str_contains($target, '(');

        // Phone numbers: digits against digits, whatever the format.
        $digits = preg_replace('/\D/', '', $value);
        if ($field['phone'] && $digits !== '' && in_array($c['op'], ['contains', 'starts', 'is', 'not_contains', 'any_of'], true)) {
            $target = "REGEXP_REPLACE(COALESCE({$target}, ''), '[^0-9]', '')";
            $raw = true;
            $json = false;
            $value = $c['op'] === 'any_of' ? $value : $digits;
        }

        $lower = fn (string $text) => $raw ? mb_strtolower($text) : $text;
        $like = function (Builder $x, string $pattern, string $boolean = 'and', bool $not = false) use ($target, $raw) {
            $operator = $not ? 'NOT LIKE' : 'LIKE';
            $raw
                ? $x->whereRaw("{$target} {$operator} ?", [$pattern], $boolean)
                : $x->where($target, $not ? 'not like' : 'like', $pattern, $boolean);
        };
        $escape = fn (string $text) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);

        switch ($c['op']) {
            case 'contains':
                $like($w, '%'.$escape($lower($value)).'%');
                break;

            case 'not_contains':
                $w->where(function ($x) use ($like, $escape, $lower, $value, $target, $raw) {
                    $raw ? $x->whereRaw("{$target} IS NULL") : $x->whereNull($target);
                    $like($x, '%'.$escape($lower($value)).'%', 'or', true);
                });
                break;

            case 'is':
                $json
                    ? $like($w, '%"'.$escape($lower($value)).'"%')
                    : ($raw ? $w->whereRaw("{$target} = ?", [$lower($value)]) : $w->where($target, $value));
                break;

            case 'starts':
                $like($w, ($json ? '%"' : '').$escape($lower($value)).'%');
                break;

            case 'any_of':
                $values = self::listValues($value);
                $w->where(function ($x) use ($values, $like, $escape, $lower, $json, $raw, $target, $field) {
                    foreach ($values as $item) {
                        if ($field['phone'] && ! $json && str_contains($target, 'REGEXP_REPLACE')) {
                            $item = preg_replace('/[^\d*]/', '', $item);
                        }

                        if (trim($item, '*') === '') {
                            continue; // nothing left to match (e.g. a "phone" without digits)
                        }

                        if (str_ends_with($item, '*')) {
                            $like($x, ($json ? '%"' : '').$escape($lower(rtrim($item, '*'))).'%', 'or');
                        } elseif ($json) {
                            $like($x, '%"'.$escape($lower($item)).'"%', 'or');
                        } else {
                            $raw ? $x->orWhereRaw("{$target} = ?", [$lower($item)]) : $x->orWhere($target, $item);

                            // A 5-digit ZIP also matches its ZIP+4 ("77002" -> "77002-1234").
                            if ($field['zip']) {
                                $like($x, $escape($lower($item)).'-%', 'or');
                            }
                        }
                    }
                });
                break;

            case 'empty':
                $json
                    ? $w->whereRaw("COALESCE({$target}, '') NOT REGEXP ?", [self::jsonFilledPattern($field)])
                    : $w->where(fn ($x) => $x->whereNull($target)->orWhere($target, ''));
                break;

            case 'filled':
                $json
                    ? $w->whereRaw("COALESCE({$target}, '') REGEXP ?", [self::jsonFilledPattern($field)])
                    : $w->whereNotNull($target)->where($target, '<>', '');
                break;
        }
    }

    /**
     * "Has a value" in JSON text: a list of {"label", "value"} (emails, phones)
     * needs a non-empty "value" (its "label" doesn't count); an address any
     * non-empty part.
     */
    private static function jsonFilledPattern(array $field): string
    {
        return ($field['attribute_type'] ?? '') === 'address' ? ': "[^"]+"' : '"value": "[^"]+"';
    }

    private function numberCondition(Builder $w, string $expr, array $c): void
    {
        match ($c['op']) {
            'eq' => $w->where($expr, '=', (float) $c['v']),
            'gte' => $w->where($expr, '>=', (float) $c['v']),
            'lte' => $w->where($expr, '<=', (float) $c['v']),
            'between' => $w->whereBetween($expr, [min((float) $c['v'], (float) $c['v2']), max((float) $c['v'], (float) $c['v2'])]),
            'empty' => $w->whereNull($expr),
            'filled' => $w->whereNotNull($expr),
            default => null,
        };
    }

    /**
     * Days are company-time-zone days. $utc: the column holds app (UTC) times
     * (Krayin's created_at), so the day's bounds are converted.
     */
    private function dateCondition(Builder $w, string $expr, bool $utc, array $c): void
    {
        $tz = (string) config('slot_finder.timezone', 'America/Chicago');
        $start = fn (string $day) => $utc ? CarbonImmutable::parse($day, $tz)->startOfDay()->utc()->toDateTimeString() : "{$day} 00:00:00";
        $end = fn (string $day) => $utc ? CarbonImmutable::parse($day, $tz)->endOfDay()->utc()->toDateTimeString() : "{$day} 23:59:59";
        $v = $this->date($c['v']);
        $v2 = $this->date($c['v2']);

        match ($c['op']) {
            'on' => $w->whereBetween($expr, [$start($v), $end($v)]),
            'after' => $w->where($expr, '>=', $start($v)),
            'before' => $w->where($expr, '<=', $end($v)),
            'between' => $w->whereBetween($expr, [$start(min($v, $v2)), $end(max($v, $v2))]),
            'last_days' => $w->where($expr, '>=', $start(CarbonImmutable::now($tz)->subDays(max(1, (int) $c['v']) - 1)->toDateString())),
            'empty' => $w->whereNull($expr),
            'filled' => $w->whereNotNull($expr),
            default => null,
        };
    }

    private function marketplaceCondition(Builder $w, array $c): void
    {
        $one = function (Builder $x, string $value) {
            match ($value) {
                'yelp' => $x->orWhere('l.title', 'like', '%[TXN-YELP-%'),
                'angi' => $x->orWhere('l.title', 'like', '%[TXN-ANGI-%'),
                'other' => $x->orWhere(fn ($y) => $y->where('l.title', 'not like', '%[TXN-YELP-%')->where('l.title', 'not like', '%[TXN-ANGI-%')),
                default => null,
            };
        };
        $any = fn (Builder $x, array $values) => $x->where(function ($y) use ($values, $one) {
            foreach ($values as $value) {
                $one($y, $value);
            }
        });

        match ($c['op']) {
            'in' => $any($w, $c['vs']),
            'not_in' => $w->whereNot(fn ($x) => $any($x, $c['vs'])),
            'empty' => $any($w, ['other']),
            'filled' => $any($w, ['yelp', 'angi']),
            default => null,
        };
    }

    /** A condition on a custom field: a matching row in attribute_values (or none, for "empty" and the negations). */
    private function attributeCondition(Builder $w, array $field, array $c): void
    {
        $column = 'av.'.$field['value_column'];
        $json = $field['value_column'] === 'json_value';
        $owner = $field['entity'] === 'leads' ? 'l.id' : 'p.id';

        $exists = function (Builder $x, ?\Closure $where, bool $not = false) use ($field, $owner) {
            $sub = function ($s) use ($field, $owner, $where) {
                $s->select(DB::raw(1))->from('attribute_values as av')
                    ->where('av.entity_type', $field['entity'])
                    ->where('av.attribute_id', $field['attribute_id'])
                    ->whereColumn('av.entity_id', $owner);
                $where && $where($s);
            };
            $not ? $x->whereNotExists($sub) : $x->whereExists($sub);
        };
        $filled = function ($s) use ($column, $json, $field) {
            if ($json) {
                $s->whereRaw("COALESCE(LOWER(CAST({$column} AS CHAR)), '') REGEXP ?", [self::jsonFilledPattern($field)]);
            } elseif ($field['value_column'] === 'text_value') {
                $s->whereNotNull($column)->where($column, '<>', '');
            } else {
                $s->whereNotNull($column);
            }
        };

        switch ($c['op']) {
            case 'empty':
                $exists($w, $filled, true);

                return;
            case 'filled':
                $exists($w, $filled);

                return;
            case 'yes':
                $exists($w, fn ($s) => $s->where($column, 1));

                return;
            case 'no':
                $exists($w, fn ($s) => $s->where($column, 1), true);

                return;
            case 'not_contains':
                // No value containing it (an empty field is kept).
                $exists($w, function ($s) use ($field, $column, $json, $c) {
                    $this->textCondition($s, $json ? "LOWER(CAST({$column} AS CHAR))" : $column, $json, $field, ['op' => 'contains'] + $c);
                }, true);

                return;
            case 'not_in':
                $exists($w, fn ($s) => $this->choiceIn($s, $field, $column, $c['vs']), true);

                return;
        }

        $exists($w, function ($s) use ($field, $column, $json, $c) {
            match ($field['type']) {
                'text' => $this->textCondition($s, $json ? "LOWER(CAST({$column} AS CHAR))" : $column, $json, $field, $c),
                'number' => $this->numberCondition($s, $column, $c),
                'date' => $this->dateCondition($s, $column, false, $c),
                'choice' => $this->choiceIn($s, $field, $column, $c['vs']),
                default => null,
            };
        });
    }

    /** Select: the option id; multiselect / checkbox: one of the ids in the comma list. */
    private function choiceIn(Builder $s, array $field, string $column, array $values): void
    {
        if (! $field['multi']) {
            $s->whereIn($column, $values);

            return;
        }

        $s->where(function ($x) use ($column, $values) {
            foreach ($values as $value) {
                $x->orWhereRaw("FIND_IN_SET(?, REPLACE({$column}, ' ', ''))", [(string) $value]);
            }
        });
    }

    // =========================================================================
    // Values for the table and the export
    // =========================================================================

    /**
     * $rows (from query()) with the $cols values filled in, as label => text
     * per row (in $cols order). Custom fields are read for the whole batch at once.
     *
     * @return list<array{id: int, person_id: ?int, values: array<string, string>, emails: list<string>}>
     */
    public function present(iterable $rows, array $cols): array
    {
        $rows = collect($rows)->values();
        $fields = $this->fields();
        $attrs = $this->attributeValues($rows, array_filter($cols, fn ($key) => ($fields[$key]['kind'] ?? '') === 'attr'));
        $tags = in_array('lead.tags', $cols, true) ? $this->tagsFor($rows->pluck('id')->all()) : [];
        $suppressed = in_array('person.unsubscribed', $cols, true) ? Unsubscribes::set() : [];

        return $rows->map(function ($row) use ($cols, $fields, $attrs, $tags, $suppressed) {
            $emails = self::emailsOf($row->emails ?? null);
            $values = [];

            foreach ($cols as $key) {
                $values[$key] = $this->value($row, $key, $fields[$key], $attrs, $tags, $suppressed, $emails);
            }

            return ['id' => (int) $row->id, 'person_id' => $row->person_id ? (int) $row->person_id : null, 'values' => $values, 'emails' => $emails];
        })->all();
    }

    private function value(object $row, string $key, array $field, array $attrs, array $tags, array $suppressed, array $emails): string
    {
        if ($field['kind'] === 'attr') {
            $id = $field['entity'] === 'leads' ? $row->id : $row->person_id;

            return $id ? ($attrs[$field['entity']][$id][$field['attribute_id']] ?? '') : '';
        }

        $tz = (string) config('slot_finder.timezone', 'America/Chicago');

        return (string) match ($key) {
            'lead.id' => $row->id,
            'lead.title' => $row->title,
            'lead.description' => trim(strip_tags((string) $row->description)),
            'lead.received' => $row->created_at ? CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone($tz)->format('Y-m-d H:i') : '',
            'lead.marketplace' => str_contains((string) $row->title, '[TXN-YELP-') ? 'Yelp' : (str_contains((string) $row->title, '[TXN-ANGI-') ? 'Angi' : 'Other'),
            'lead.pipeline' => $row->pipeline_name,
            'lead.stage' => $row->stage_name,
            'lead.value' => $row->lead_value !== null ? rtrim(rtrim(number_format((float) $row->lead_value, 2, '.', ''), '0'), '.') : '',
            'lead.source' => $row->source_name,
            'lead.type' => $row->type_name,
            'lead.owner' => $row->owner_name,
            'lead.tags' => implode(', ', $tags[$row->id] ?? []),
            'lead.link' => $this->safe(fn () => route('admin.leads.view', $row->id), ''),
            'person.name' => $row->person_name,
            'person.first_name' => BulkLists::firstName($row->person_name) ?? '',
            'person.email' => implode(', ', self::rawValues($row->emails ?? null)),
            'person.phone' => implode(', ', self::rawValues($row->contact_numbers ?? null)),
            'person.job_title' => $row->job_title,
            'person.organization' => $row->organization_name,
            'person.unsubscribed' => $emails && isset($suppressed[$emails[0]]) ? 'Yes' : ($emails ? 'No' : ''),
            default => '',
        };
    }

    /** entity => entity id => attribute id => readable value, for the custom-field columns of $rows. */
    private function attributeValues($rows, array $keys): array
    {
        if (! $keys || $rows->isEmpty()) {
            return [];
        }

        $fields = $this->fields();
        $byEntity = ['leads' => [], 'persons' => []];

        foreach ($keys as $key) {
            $byEntity[$fields[$key]['entity']][$fields[$key]['attribute_id']] = $fields[$key];
        }

        $ids = ['leads' => $rows->pluck('id')->filter()->unique()->all(), 'persons' => $rows->pluck('person_id')->filter()->unique()->all()];
        $out = [];

        foreach ($byEntity as $entity => $attributes) {
            if (! $attributes || ! $ids[$entity]) {
                continue;
            }

            $values = DB::table('attribute_values')
                ->where('entity_type', $entity)
                ->whereIn('attribute_id', array_keys($attributes))
                ->whereIn('entity_id', $ids[$entity])
                ->get();

            foreach ($values as $value) {
                $field = $attributes[$value->attribute_id];
                $out[$entity][$value->entity_id][$value->attribute_id] = $this->readable($field, $value->{$field['value_column']} ?? null);
            }
        }

        return $out;
    }

    private function readable(array $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match (true) {
            $field['attribute_type'] === 'boolean' => $value ? 'Yes' : 'No',
            $field['attribute_type'] === 'select' => $field['options'][$value] ?? (string) $value,
            $field['multi'] => collect(explode(',', (string) $value))->map(fn ($id) => $field['options'][trim($id)] ?? trim($id))->filter()->implode(', '),
            $field['value_column'] === 'json_value' => implode(', ', self::rawValues($value)),
            $field['attribute_type'] === 'date' => substr((string) $value, 0, 10),
            $field['attribute_type'] === 'datetime' => substr((string) $value, 0, 16),
            $field['attribute_type'] === 'price' => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'),
            default => trim((string) $value),
        };
    }

    /** lead id => tag names. */
    private function tagsFor(array $leadIds): array
    {
        if (! $leadIds) {
            return [];
        }

        return $this->safe(fn () => DB::table('lead_tags as lt')->join('tags as t', 't.id', '=', 'lt.tag_id')
            ->whereIn('lt.lead_id', $leadIds)->orderBy('t.name')->get(['lt.lead_id', 't.name'])
            ->groupBy('lead_id')->map(fn ($g) => $g->pluck('name')->all())->all(), []);
    }

    /** Krayin's [{"value": …, "label": …}] list (or an address object) -> its values. */
    public static function rawValues(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true) : $json;

        if (! is_array($data)) {
            return is_scalar($json) && trim((string) $json) !== '' ? [trim((string) $json)] : [];
        }

        $values = [];

        foreach ($data as $item) {
            $value = is_array($item) ? ($item['value'] ?? implode(' ', array_filter($item, 'is_scalar'))) : $item;

            if (is_scalar($value) && trim((string) $value) !== '') {
                $values[] = trim((string) $value);
            }
        }

        return $values;
    }

    /** The contact's usable email addresses, lower case (placeholders left out), first = main. */
    public static function emailsOf(mixed $json): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($v) => BulkLists::email($v), self::rawValues($json)))));
    }

    // =========================================================================
    // Emails of a selection (counts, Copy emails, bulk list)
    // =========================================================================

    /**
     * One entry per email address (the contact's main address), in the
     * search's order, plus the counts.
     *
     * @return array{leads: int, rows: list<array{email: string, first_name: ?string, lead_id: int, person_id: ?int}>, unsubscribed: list<string>, no_email: int}
     */
    public function emails(Builder $query): array
    {
        $suppressed = Unsubscribes::ready() ? Unsubscribes::set() : [];
        $seen = [];
        $rows = [];
        $unsubscribed = [];
        $leads = 0;
        $noEmail = 0;

        foreach ((clone $query)->limit(self::MAX_ROWS)->cursor() as $row) {
            $leads++;
            $email = self::emailsOf($row->emails ?? null)[0] ?? null;

            if (! $email) {
                $noEmail++;

                continue;
            }

            if (isset($seen[$email])) {
                continue;
            }

            $seen[$email] = true;

            if (isset($suppressed[$email])) {
                $unsubscribed[] = $email;

                continue;
            }

            $rows[] = ['email' => $email, 'first_name' => BulkLists::firstName($row->person_name), 'lead_id' => (int) $row->id, 'person_id' => $row->person_id ? (int) $row->person_id : null];
        }

        return ['leads' => $leads, 'rows' => $rows, 'unsubscribed' => $unsubscribed, 'no_email' => $noEmail];
    }

    // =========================================================================

    public static function timezoneLabel(): string
    {
        return \Webkul\Admin\Support\Contact\TxnSettings::timezoneLabel();
    }

    private function date(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false ? $value : null;
    }

    private function safe(\Closure $callback, mixed $default): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return $default;
        }
    }
}
