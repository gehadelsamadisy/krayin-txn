<?php

namespace Webkul\Admin\Http\Controllers\Lead;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Support\BulkEmail\BulkLists;
use Webkul\Admin\Support\BulkEmail\BulkSender;
use Webkul\Admin\Support\BulkEmail\Unsubscribes;
use Webkul\Admin\Support\Contact\PipelineEvents;

/**
 * Leads > Bulk emails (Support\BulkEmail): one template to a whole list.
 *   Overview   monthly email card, new send, recent sends, lists, templates
 *   Lists      the Monthly Emails leads (live) and imported event lists
 *   Templates  the emails' wording, with preview and a test send
 *   Sends      one send's progress; stop / resume
 *   Unsubscribed  who never gets bulk email; staff can add or remove
 * Permissions: bulk_emails (see), bulk_emails.send, bulk_emails.edit.
 */
class BulkEmailsController extends Controller
{
    public function __construct(private BulkSender $sender) {}

    public function index(): View
    {
        $lists = DB::table('txn_bulk_lists')->orderByRaw("source = 'stage' DESC")->orderByDesc('id')->get()
            ->each(function ($list) {
                $list->count = BulkLists::count($list);
            });
        $monthlyList = BulkLists::monthlyList();

        return view('admin::bulk-emails.index', [
            'lists' => $lists,
            'templates' => DB::table('txn_bulk_templates')->orderBy('name')->get(),
            'sends' => DB::table('txn_bulk_sends')->orderByDesc('id')->limit(20)->get(),
            'problems' => BulkSender::problems(),
            'monthlyList' => $monthlyList,
            'monthlyCount' => $monthlyList ? BulkLists::count($monthlyList) : 0,
            'monthlyNoEmail' => $monthlyList ? BulkLists::withoutEmail($monthlyList) : 0,
            'monthlyTemplate' => BulkSender::monthlyTemplate(),
            'monthlyLast' => DB::table('txn_bulk_sends')->where('kind', 'monthly')->orderByDesc('id')->first(),
            'monthlyThisMonth' => BulkSender::monthlySentThisMonth(),
            'monthlyAuto' => \Webkul\Admin\Support\Automation\Automation::on('bulk'),
            'monthlyDueAt' => BulkSender::monthlyDueAt(),
            'suppressedCount' => DB::table('txn_email_suppressions')->count(),
            'canSend' => bouncer()->hasPermission('bulk_emails.send'),
            'canEdit' => bouncer()->hasPermission('bulk_emails.edit'),
        ]);
    }

    // ------------------------------------------------------------------ lists

    public function showList(Request $request, int $id): View
    {
        $list = BulkLists::find($id);
        abort_unless($list, 404);
        $q = strtolower(trim((string) $request->query('q', '')));

        if ($list->source === 'stage') {
            $all = BulkLists::members($list)->when($q !== '', fn ($rows) => $rows->filter(fn ($row) => str_contains($row['email'], $q) || str_contains(strtolower((string) $row['first_name']), $q)));
            $page = max(1, (int) $request->query('page', 1));
            $members = new \Illuminate\Pagination\LengthAwarePaginator($all->forPage($page, 100)->values(), $all->count(), 100, $page, ['path' => $request->url(), 'query' => $request->query()]);
        } else {
            $members = DB::table('txn_bulk_list_members')->where('list_id', $id)
                ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('email', 'like', "%{$q}%")->orWhere('first_name', 'like', "%{$q}%")))
                ->orderByDesc('id')->paginate(100)->withQueryString()
                ->through(fn ($row) => ['id' => $row->id, 'email' => $row->email, 'first_name' => $row->first_name, 'person_id' => null, 'lead_id' => null]);
        }

        return view('admin::bulk-emails.list', [
            'list' => $list,
            'members' => $members,
            'q' => $q,
            'total' => BulkLists::count($list),
            'noEmail' => BulkLists::withoutEmail($list),
            'suppressed' => Unsubscribes::set(),
            'canEdit' => bouncer()->hasPermission('bulk_emails.edit'),
        ]);
    }

    public function storeList(Request $request): RedirectResponse
    {
        $request->validate(['name' => 'required|string|max:150', 'notes' => 'nullable|string|max:500']);

        $id = DB::table('txn_bulk_lists')->insertGetId([
            'name' => trim($request->input('name')),
            'source' => 'import',
            'notes' => $request->input('notes'),
            'created_by' => auth()->guard('user')->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $message = $this->import($request, $id);

        return redirect()->route('admin.leads.bulk_emails.list', $id)->with('success', 'List created. '.$message);
    }

    public function addToList(Request $request, int $id): RedirectResponse
    {
        $list = BulkLists::find($id);
        abort_unless($list && $list->source === 'import', 404);

        return back()->with('success', $this->import($request, $id));
    }

    public function updateList(Request $request, int $id): RedirectResponse
    {
        $list = BulkLists::find($id);
        abort_unless($list && $list->source === 'import', 404);
        $request->validate(['name' => 'required|string|max:150', 'notes' => 'nullable|string|max:500']);

        DB::table('txn_bulk_lists')->where('id', $id)->update(['name' => trim($request->input('name')), 'notes' => $request->input('notes'), 'updated_at' => now()]);

        return back()->with('success', 'List saved.');
    }

    public function destroyList(int $id): RedirectResponse
    {
        $list = BulkLists::find($id);
        abort_unless($list && $list->source === 'import', 404);

        if (DB::table('txn_bulk_sends')->where('list_id', $id)->whereIn('status', ['queued', 'sending', 'paused'])->exists()) {
            return back()->with('error', 'A send to this list is still running. Stop it first.');
        }

        DB::table('txn_bulk_lists')->where('id', $id)->delete();

        return redirect()->route('admin.leads.bulk_emails')->with('success', "List \"{$list->name}\" deleted (the people on it were never contacts or leads).");
    }

    public function removeMember(int $id, int $memberId): RedirectResponse
    {
        DB::table('txn_bulk_list_members')->where('list_id', $id)->where('id', $memberId)->delete();

        return back()->with('success', 'Removed from the list.');
    }

    /** Pasted text and/or an uploaded CSV/text file -> members of list $id. */
    private function import(Request $request, int $id): string
    {
        $request->validate(['emails' => 'nullable|string|max:2000000', 'file' => 'nullable|file|max:10240|mimes:csv,txt,tsv']);

        $text = (string) $request->input('emails', '');

        if ($request->hasFile('file')) {
            $text .= "\n".file_get_contents($request->file('file')->getRealPath());
        }

        if (trim($text) === '') {
            return 'No emails added (paste them or choose a file).';
        }

        $parsed = BulkLists::parse($text);
        $result = BulkLists::add($id, $parsed['rows']);
        $parts = ["{$result['added']} added"];

        if ($result['already'] || $parsed['duplicates']) {
            $parts[] = ($result['already'] + $parsed['duplicates']).' already on the list';
        }

        if ($parsed['invalid']) {
            $parts[] = count($parsed['invalid']).' not an email ('.implode('; ', array_slice($parsed['invalid'], 0, 3)).(count($parsed['invalid']) > 3 ? '; …' : '').')';
        }

        return implode(', ', $parts).'.';
    }

    // -------------------------------------------------------------- templates

    public function editTemplate(?int $id = null): View
    {
        $template = $id ? BulkSender::template($id) : null;
        abort_if($id && ! $template, 404);

        return view('admin::bulk-emails.template', [
            'template' => $template,
            'placeholders' => BulkSender::PLACEHOLDERS,
            'testTo' => (array) config('mail_guard.allowed_recipients', []),
            'isMonthly' => $template && BulkSender::monthlyTemplate()?->id === $template->id,
            'canEdit' => bouncer()->hasPermission('bulk_emails.edit'),
            'canSend' => bouncer()->hasPermission('bulk_emails.send'),
        ]);
    }

    public function saveTemplate(Request $request, ?int $id = null): RedirectResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'subject' => 'required|string|max:250',
            'body' => 'required|string|max:20000',
            'button_label' => 'nullable|string|max:100',
            'button_url' => 'nullable|url|max:500',
        ]);
        $data['updated_by'] = auth()->guard('user')->id();
        $data['updated_at'] = now();

        if ($id) {
            abort_unless(BulkSender::template($id), 404);
            DB::table('txn_bulk_templates')->where('id', $id)->update($data);
        } else {
            $id = DB::table('txn_bulk_templates')->insertGetId($data + ['created_at' => now()]);
        }

        return redirect()->route('admin.leads.bulk_emails.template', $id)->with('success', 'Template saved.');
    }

    public function destroyTemplate(int $id): RedirectResponse
    {
        if (DB::table('txn_bulk_sends')->where('template_id', $id)->whereIn('status', ['queued', 'sending', 'paused'])->exists()) {
            return back()->with('error', 'A send with this template is still running. Stop it first.');
        }

        if (DB::table('txn_bulk_templates')->count() <= 1) {
            return back()->with('error', 'Keep at least one template.');
        }

        DB::table('txn_bulk_templates')->where('id', $id)->delete();

        return redirect()->route('admin.leads.bulk_emails')->with('success', 'Template deleted.');
    }

    /** The email as it will look (opened in the preview frame), with the form's unsaved text when posted. */
    public function preview(Request $request, ?int $id = null): Response
    {
        $template = (object) array_merge(
            (array) ($id ? BulkSender::template($id) : null) ?: ['subject' => '', 'body' => '', 'button_label' => null, 'button_url' => null],
            array_filter($request->only(['subject', 'body', 'button_label', 'button_url']), fn ($value) => $value !== null)
        );
        $view = $this->sender->render($template, 'Jane', url('txn/unsubscribe/preview'));

        return response()->view('admin::emails.bulk', $view);
    }

    public function test(Request $request, int $id): RedirectResponse
    {
        $request->validate(['to' => 'required|email']);
        $result = $this->sender->test($id, (string) $request->input('to'));

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    // ------------------------------------------------------------------ sends

    /** "Check before sending": who gets it, who is skipped. */
    public function confirm(Request $request): View|RedirectResponse
    {
        $list = BulkLists::find((int) $request->query('list_id'));
        $template = BulkSender::template((int) $request->query('template_id'));

        if (! $list || ! $template) {
            return redirect()->route('admin.leads.bulk_emails')->with('error', 'Choose a list and a template.');
        }

        $members = BulkLists::members($list);
        $suppressed = Unsubscribes::set();
        $skipped = $members->filter(fn ($member) => isset($suppressed[$member['email']]))->count();

        return view('admin::bulk-emails.confirm', [
            'list' => $list,
            'template' => $template,
            'total' => $members->count(),
            'skipped' => $skipped,
            'toSend' => $members->count() - $skipped,
            'sample' => $members->take(8),
            'problems' => BulkSender::problems(),
            'perMinute' => max(1, (int) config('bulk_mail.per_minute', 15)),
            'guardOn' => (bool) config('txn.guard_email', true),
            'kind' => $request->query('kind') === 'monthly' ? 'monthly' : 'manual',
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        $request->validate(['list_id' => 'required|integer', 'template_id' => 'required|integer']);
        $kind = $request->input('kind') === 'monthly' ? 'monthly' : 'manual';

        $result = PipelineEvents::as($this->who(), 'button', fn () => $this->sender->start((int) $request->input('list_id'), (int) $request->input('template_id'), $kind, $this->who()));

        return $result['ok']
            ? redirect()->route('admin.leads.bulk_emails.send', $result['send_id'])->with('success', $result['message'])
            : redirect()->route('admin.leads.bulk_emails')->with('error', $result['message']);
    }

    /** "Send monthly email" button: to the confirm page with the monthly list and template. */
    public function monthly(): RedirectResponse
    {
        $list = BulkLists::monthlyList();
        $template = BulkSender::monthlyTemplate();

        if (! $list || ! $template) {
            return back()->with('error', 'No Monthly Emails list or no template.');
        }

        return redirect()->route('admin.leads.bulk_emails.confirm', ['list_id' => $list->id, 'template_id' => $template->id, 'kind' => 'monthly']);
    }

    public function showSend(Request $request, int $id): View
    {
        $send = DB::table('txn_bulk_sends')->find($id);
        abort_unless($send, 404);
        $status = in_array($request->query('status'), ['pending', 'sent', 'skipped', 'failed'], true) ? $request->query('status') : null;

        return view('admin::bulk-emails.send', [
            'send' => $send,
            'status' => $status,
            'pending' => DB::table('txn_bulk_send_items')->where('send_id', $id)->where('status', 'pending')->count(),
            'items' => DB::table('txn_bulk_send_items')->where('send_id', $id)
                ->when($status, fn ($query) => $query->where('status', $status))
                ->orderByRaw("FIELD(status, 'failed', 'pending', 'skipped', 'sent')")->orderBy('id')
                ->paginate(100)->withQueryString(),
            'canSend' => bouncer()->hasPermission('bulk_emails.send'),
        ]);
    }

    public function cancel(int $id): RedirectResponse
    {
        return back()->with(...PipelineEvents::as($this->who(), 'button', fn () => $this->sender->cancel($id, $this->who()))
            ? ['success', 'Stopped. Nobody else gets this send.']
            : ['warning', 'This send was already finished.']);
    }

    public function resume(int $id): RedirectResponse
    {
        $result = $this->sender->resume($id);

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    // ----------------------------------------------------------- unsubscribed

    public function unsubscribed(Request $request): View
    {
        $q = strtolower(trim((string) $request->query('q', '')));

        return view('admin::bulk-emails.unsubscribed', [
            'rows' => DB::table('txn_email_suppressions')
                ->when($q !== '', fn ($query) => $query->where('email', 'like', "%{$q}%"))
                ->orderByDesc('id')->paginate(100)->withQueryString(),
            'q' => $q,
            'reasons' => Unsubscribes::REASONS,
            'canEdit' => bouncer()->hasPermission('bulk_emails.edit'),
        ]);
    }

    public function block(Request $request): RedirectResponse
    {
        $request->validate(['emails' => 'required|string|max:200000']);
        $parsed = BulkLists::parse((string) $request->input('emails'));
        $added = 0;

        PipelineEvents::as($this->who(), 'button', function () use ($parsed, &$added) {
            foreach ($parsed['rows'] as $row) {
                $added += Unsubscribes::suppress($row['email'], 'manual', 'Added by '.$this->who(), false) ? 1 : 0;
            }
        });

        return back()->with('success', "{$added} address(es) added to the unsubscribed list.".($parsed['invalid'] ? ' '.count($parsed['invalid']).' not an email.' : ''));
    }

    public function unblock(Request $request): RedirectResponse
    {
        $email = (string) $request->input('email', '');

        return back()->with(...PipelineEvents::as($this->who(), 'button', fn () => Unsubscribes::remove($email))
            ? ['success', "{$email} gets bulk emails again."]
            : ['warning', 'Not on the list.']);
    }

    private function who(): string
    {
        return (string) (auth()->guard('user')->user()?->name ?? 'Staff');
    }
}
