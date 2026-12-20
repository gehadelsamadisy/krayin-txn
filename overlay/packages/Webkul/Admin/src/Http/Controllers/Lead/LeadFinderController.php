<?php

namespace Webkul\Admin\Http\Controllers\Lead;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Support\BulkEmail\BulkLists;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Search\LeadFinder;

/**
 * Leads > Find & export (Support\Search\LeadFinder).
 *
 *   GET  leads/find               the search: conditions, free text, columns, results
 *   POST leads/find/export        CSV of the selection or of every match, columns chosen
 *   POST leads/find/emails        the selection's email addresses (Copy emails)
 *   POST leads/find/add-to-list   the selection's addresses into a bulk email list (new or existing)
 *
 * Permissions (acl.php): leads.find (search and see), leads.find.export
 * (export, copy, add to a list); adding to a list also needs bulk_emails.edit.
 * The actions post the search back as "query" (the page's query string) plus
 * mode=all, or mode=selected with ids[]. Every export and list addition is in
 * the Event log.
 */
class LeadFinderController extends Controller
{
    public function __construct(private LeadFinder $finder) {}

    public function index(Request $request): View
    {
        $input = $request->query();
        $criteria = $this->finder->criteria($input);
        $criteria['cols'] = $this->columns($criteria['cols'], $request->has('cols'));

        $results = $this->finder->query($criteria)->paginate($criteria['per_page'])->withQueryString();
        $summary = $results->total() <= LeadFinder::MAX_ROWS ? $this->finder->emails($this->finder->query($criteria)) : null;

        return view('admin::leads.find', [
            'fields' => $this->finder->fields(),
            'criteria' => $criteria,
            // A first visit starts with an empty ZIP condition, ready to paste into.
            'conditions' => $criteria['searched'] ? $criteria['conditions'] : $this->finder->starterConditions(),
            'results' => $results,
            'rows' => $this->finder->present($results->items(), $criteria['cols']),
            'summary' => $summary,
            'queryString' => http_build_query($input),
            'lists' => DB::table('txn_bulk_lists')->where('source', 'import')->orderByDesc('id')->get(['id', 'name']),
            'canExport' => bouncer()->hasPermission('leads.find.export'),
            'canList' => bouncer()->hasPermission('leads.find.export') && bouncer()->hasPermission('bulk_emails.edit'),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$criteria, $ids] = $this->posted($request);
        $fields = $this->finder->fields();
        $cols = array_values(array_intersect((array) $request->input('cols', []), array_keys($fields))) ?: $criteria['cols'];
        $perEmail = $request->input('rows') === 'email';
        $query = $this->finder->selection($criteria, $ids)->limit(LeadFinder::MAX_ROWS);
        $name = 'txn-leads-'.now(config('slot_finder.timezone'))->format('Y-m-d-His').'.csv';
        $response = response()->streamDownload(function () use ($query, $cols, $fields, $perEmail) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel reads the names' accents right
            fputcsv($out, array_map(fn ($key) => $fields[$key]['label'], $cols), escape: '');
            $seen = [];

            foreach ($query->cursor()->chunk(500) as $chunk) {
                foreach ($this->finder->present($chunk, $cols) as $row) {
                    if ($perEmail) {
                        // One row per address: the contact's main address, first lead found.
                        $email = $row['emails'][0] ?? null;

                        if (! $email || isset($seen[$email])) {
                            continue;
                        }

                        $seen[$email] = true;

                        if (in_array('person.email', $cols, true)) {
                            $row['values']['person.email'] = $email;
                        }
                    }

                    fputcsv($out, array_map(fn ($key) => self::cell($row['values'][$key] ?? ''), $cols), escape: '');
                }
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);

        PipelineEvents::record('leads_exported', 'Exported '.($ids === null ? 'every lead matching a search' : count($ids).' selected '.(count($ids) === 1 ? 'lead' : 'leads'))
            .' to CSV ('.($perEmail ? 'one row per email' : 'one row per lead').'; columns: '.implode(', ', array_map(fn ($key) => $fields[$key]['label'], $cols)).')', [
                'mode' => $ids === null ? 'all' : 'selected', 'selected' => $ids === null ? null : count($ids), 'rows' => $perEmail ? 'email' : 'lead', 'columns' => $cols, 'query' => (string) $request->input('query', ''),
            ]);

        return $response;
    }

    public function emails(Request $request): JsonResponse
    {
        [$criteria, $ids] = $this->posted($request);
        $found = $this->finder->emails($this->finder->selection($criteria, $ids));

        PipelineEvents::record('leads_exported', 'Copied '.count($found['rows']).' email '.(count($found['rows']) === 1 ? 'address' : 'addresses').' from '.$found['leads'].' '.($found['leads'] === 1 ? 'lead' : 'leads').' (Find & export)', [
            'mode' => $ids === null ? 'all' : 'selected', 'emails' => count($found['rows']), 'query' => (string) $request->input('query', ''),
        ]);

        return response()->json([
            'emails' => array_column($found['rows'], 'email'),
            'leads' => $found['leads'],
            'no_email' => $found['no_email'],
            'unsubscribed' => count($found['unsubscribed']),
        ]);
    }

    public function addToList(Request $request): RedirectResponse
    {
        abort_unless(bouncer()->hasPermission('bulk_emails.edit'), 403, 'Adding to a bulk email list needs the Bulk emails > Edit permission.');

        $request->validate([
            'list_id' => 'nullable|integer',
            'new_name' => 'nullable|string|max:150',
        ]);

        [$criteria, $ids] = $this->posted($request);
        $newName = trim((string) $request->input('new_name', ''));
        $listId = (int) $request->input('list_id');

        if ($newName === '' && ! $listId) {
            return back()->with('error', 'Choose a list, or type a name for a new one.');
        }

        if ($newName === '') {
            $list = BulkLists::find($listId);

            if (! $list || $list->source !== 'import') {
                return back()->with('error', 'That list can\'t take addresses (only lists you made, not the Monthly Emails list).');
            }
        }

        $found = $this->finder->emails($this->finder->selection($criteria, $ids));

        if (! $found['rows']) {
            return back()->with('error', 'None of these leads has a usable email address'.($found['unsubscribed'] ? ' that isn\'t unsubscribed' : '').'. Nothing was added.');
        }

        if ($newName !== '') {
            $listId = (int) DB::table('txn_bulk_lists')->insertGetId([
                'name' => $newName,
                'source' => 'import',
                'notes' => mb_substr('From Leads > Find & export, '.now(config('slot_finder.timezone'))->format('M j, Y g:i A').'.', 0, 500),
                'created_by' => auth()->guard('user')->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $result = BulkLists::add($listId, array_map(fn ($row) => ['email' => $row['email'], 'first_name' => $row['first_name']], $found['rows']));
        $list = BulkLists::find($listId);

        $parts = array_filter([
            "{$result['added']} added",
            $result['already'] ? "{$result['already']} already on the list" : null,
            $found['unsubscribed'] ? count($found['unsubscribed']).' skipped (unsubscribed)' : null,
            $found['no_email'] ? "{$found['no_email']} ".($found['no_email'] === 1 ? 'lead' : 'leads').' without an email' : null,
        ]);
        $message = ($newName !== '' ? "List \"{$list->name}\" created: " : "Added to \"{$list->name}\": ").implode(', ', $parts).'.';

        PipelineEvents::record('leads_added_to_list', $message.' (from '.$found['leads'].' '.($found['leads'] === 1 ? 'lead' : 'leads').', Find & export)', [
            'list_id' => $listId, 'added' => $result['added'], 'already' => $result['already'], 'unsubscribed' => count($found['unsubscribed']),
            'no_email' => $found['no_email'], 'mode' => $ids === null ? 'all' : 'selected', 'query' => (string) $request->input('query', ''),
        ]);

        return redirect()->route('admin.leads.bulk_emails.list', $listId)->with('success', $message);
    }

    /**
     * The search the page posted back (its query string) and the selection:
     * null = every match, else the ticked lead ids.
     *
     * @return array{0: array, 1: ?list<int>}
     */
    private function posted(Request $request): array
    {
        parse_str((string) $request->input('query', ''), $input);
        $criteria = $this->finder->criteria($input);
        $criteria['cols'] = $this->columns($criteria['cols'], false);

        $ids = $request->input('mode') === 'all'
            ? null
            : array_slice(array_values(array_unique(array_filter(array_map('intval', (array) $request->input('ids', []))))), 0, LeadFinder::MAX_ROWS);

        return [$criteria, $ids];
    }

    /** The columns to show: the ones chosen now (remembered for this user), else the last ones, else the defaults. */
    private function columns(array $chosen, bool $choosing): array
    {
        $code = 'txn.leads.find.columns.'.(int) auth()->guard('user')->id();

        if ($choosing && $chosen) {
            DB::table('core_config')->updateOrInsert(['code' => $code], ['value' => json_encode($chosen), 'updated_at' => now(), 'created_at' => now()]);

            return $chosen;
        }

        if ($chosen) {
            return $chosen;
        }

        $saved = json_decode((string) DB::table('core_config')->where('code', $code)->value('value'), true);
        $saved = is_array($saved) ? array_values(array_intersect($saved, array_keys($this->finder->fields()))) : [];

        return $saved ?: $this->finder->defaultColumns();
    }

    /** A cell a spreadsheet won't run as a formula. */
    private static function cell(string $value): string
    {
        return preg_match('/^[=@\t\r]/', $value) ? "'".$value : $value;
    }
}
