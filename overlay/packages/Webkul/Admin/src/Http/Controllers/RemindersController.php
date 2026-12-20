<?php

namespace Webkul\Admin\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Webkul\Admin\Support\Reminders\Reminders;
use Webkul\Admin\Support\Reminders\ReminderSchedule;

/**
 * Reminders (Support\Reminders): each office user's own. The page (Upcoming,
 * Repeating, Done, the composer), the form actions, and the small JSON calls
 * of the popup that every page shows (ringing, act) and of the composer's
 * live summary (preview).
 *
 * Open to every logged-in office user (no role permission needed, like the
 * bell); worker-only logins get 403. The sidebar shortcut has its own
 * permission "reminders" (route admin.reminders.go).
 */
class RemindersController extends Controller
{
    public function __construct(private Reminders $reminders) {}

    public function index(Request $request): View
    {
        $userId = $this->userId();
        $tz = ReminderSchedule::timezone();
        $now = CarbonImmutable::now($tz);

        // Ring what is due first, so the page and the popup agree.
        $this->reminders->due($userId);

        $rows = DB::table('txn_reminders')->where('user_id', $userId)->orderBy('id')->get();
        $all = $rows->map(fn ($row) => $this->reminders->present($row) + ['row' => $row]);
        $active = $all->where('done', false);
        $ringing = $active->where('ringing', true)->values();
        $upcoming = $active->where('ringing', false)->filter(fn ($r) => $r['next'])->sortBy('sort')->values();
        $done = $all->where('done', true)->sortByDesc(fn ($r) => (string) $r['row']->done_at)->take(50)->values();

        $dayLabel = function (string $day) use ($now, $tz) {
            $date = CarbonImmutable::parse($day, $tz);

            return match (true) {
                $date->isSameDay($now) => 'Today',
                $date->isSameDay($now->addDay()) => 'Tomorrow',
                $date->year === $now->year => $date->format('l, M j'),
                default => $date->format('l, M j, Y'),
            };
        };

        // Composer: editing one, or a new one (possibly linked to a lead / contact).
        $editing = $request->filled('edit') ? $this->reminders->find($userId, (int) $request->query('edit')) : null;
        $linkLead = (int) ($editing->lead_id ?? $request->query('lead', 0)) ?: null;
        $linkPerson = $linkLead ? null : ((int) ($editing->person_id ?? $request->query('person', 0)) ?: null);
        $link = $this->reminders->link((object) ['lead_id' => $linkLead, 'person_id' => $linkPerson]);

        return view('admin::reminders.index', [
            'ringing' => $ringing,
            'upcoming' => $upcoming,
            'groups' => $upcoming->groupBy('next_day')->mapWithKeys(fn ($items, $day) => [$day => ['label' => $dayLabel($day), 'items' => $items]]),
            'repeating' => $active->where('repeating', true)->sortBy('sort')->values(),
            'done' => $done,
            'hero' => $ringing->first() ?? $upcoming->first(),
            'stats' => [
                'ringing' => $ringing->count(),
                'today' => $upcoming->filter(fn ($r) => $r['next_day'] === $now->toDateString())->count(),
                'week' => $upcoming->filter(fn ($r) => $r['next_day'] <= $now->addDays(6)->toDateString())->count(),
                'repeating' => $active->where('repeating', true)->count(),
            ],
            'editing' => $editing ? $this->formValues($editing) : null,
            'composerOpen' => $editing || $linkLead || $linkPerson || $request->boolean('new') || $request->session()->has('errors'),
            'link' => $link ? $link + ['lead_id' => $linkLead, 'person_id' => $linkPerson] : null,
            'today' => $now->toDateString(),
            'nextHour' => $now->addHour()->startOfHour()->format('H:i'),
            'tab' => in_array($request->query('tab'), ['upcoming', 'repeating', 'done'], true) ? $request->query('tab') : 'upcoming',
        ]);
    }

    /** Sidebar shortcut (permission "reminders"): straight to the page. */
    public function go(): RedirectResponse
    {
        return redirect()->route('admin.reminders.index');
    }

    public function store(Request $request): RedirectResponse
    {
        [, $next] = $this->reminders->save($this->userId(), $request->all());

        return redirect()->route('admin.reminders.index')->with('success', 'Reminder set. It rings '.$this->when($next).'.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $row = $this->reminders->find($this->userId(), $id) ?? abort(404);
        [, $next] = $this->reminders->save($this->userId(), $request->all(), $row);

        return redirect()->route('admin.reminders.index')->with('success', 'Reminder saved. It rings '.$this->when($next).'.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $this->reminders->delete($this->userId(), $id) || abort(404);

        return back()->with('success', 'Reminder deleted.');
    }

    public function done(int $id): RedirectResponse
    {
        $row = $this->reminders->find($this->userId(), $id) ?? abort(404);
        $this->reminders->done($this->userId(), $id);
        $after = $this->reminders->find($this->userId(), $id);

        return back()->with('success', $after && ! $after->done_at && $after->next_at
            ? ($row->ringing_at || $row->snooze_at ? 'Done. Next time: ' : 'Skipped this one. Next time: ').$this->when(CarbonImmutable::parse($after->next_at, 'UTC')).'.'
            : 'Done.');
    }

    public function stop(int $id): RedirectResponse
    {
        $this->reminders->stop($this->userId(), $id) || abort(404);

        return back()->with('success', 'Stopped. It won\'t ring again (it\'s under Done).');
    }

    // ---- JSON: the popup on every page ----

    /** Rings what is due and returns what is ringing (the popup and the top-bar count). */
    public function ringing(): JsonResponse
    {
        $user = auth()->guard('user')->user();

        if (! Reminders::allowed($user) || ! Reminders::ready()) {
            return response()->json(['count' => 0, 'reminders' => []]);
        }

        $ringing = $this->reminders->due((int) $user->id)->map(fn ($row) => $this->reminders->present($row))->values();

        return response()->json(['count' => $ringing->count(), 'reminders' => $ringing])->header('Cache-Control', 'no-store');
    }

    /** Popup buttons: done, snooze (minutes), stop. */
    public function act(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId();
        $this->reminders->find($userId, $id) ?? abort(404);

        $message = match ($request->input('action')) {
            'snooze' => ($at = $this->reminders->snooze($userId, $id, (int) $request->input('minutes', Reminders::DEFAULT_SNOOZE)))
                ? 'Snoozed until '.$at->setTimezone(ReminderSchedule::timezone())->format('g:i A').'.' : 'Could not snooze.',
            'stop' => $this->reminders->stop($userId, $id) ? 'Stopped.' : 'Could not stop.',
            default => $this->reminders->done($userId, $id) ? 'Done.' : 'Already done.',
        };

        return response()->json(['ok' => true, 'message' => $message]);
    }

    // ---- JSON: the composer's live summary ----

    public function preview(Request $request): JsonResponse
    {
        $this->userId();
        $input = $request->all();
        $input['title'] = $input['title'] ?? '' ?: 'Preview';

        try {
            [$data] = $this->reminders->check($input);
        } catch (ValidationException $exception) {
            return response()->json(['ok' => false, 'error' => collect($exception->errors())->flatten()->first()]);
        }

        $rule = ReminderSchedule::normalize($input);
        $next = ReminderSchedule::upcoming($rule, CarbonImmutable::now(ReminderSchedule::timezone()), 5);

        return response()->json([
            'ok' => true,
            'summary' => ReminderSchedule::describe($rule),
            'next' => array_map(fn ($at) => ReminderSchedule::label($at), $next),
        ]);
    }

    // =========================================================================

    private function userId(): int
    {
        $user = auth()->guard('user')->user();
        abort_unless(Reminders::allowed($user), 403, 'Reminders are for office staff.');
        abort_unless(Reminders::ready(), 503, 'Reminders are being set up (run the migrations).');

        return (int) $user->id;
    }

    /** "today at 9:00 AM" / "on Mon, Dec 22 at 9:00 AM". */
    private function when(CarbonImmutable $at): string
    {
        $label = ReminderSchedule::label($at);
        [$day, $time] = array_pad(explode(', ', $label, 2), 2, '');

        if (in_array($day, ['Today', 'Tomorrow'], true)) {
            return strtolower($day).' at '.$time;
        }

        // "Mon, Dec 22, 9:00 AM" -> "on Mon, Dec 22 at 9:00 AM"
        $parts = explode(', ', $label);
        $time = array_pop($parts);

        return 'on '.implode(', ', $parts).' at '.$time;
    }

    /** A saved reminder as the composer's fields. */
    private function formValues(object $row): array
    {
        $rule = Reminders::rule($row);

        return [
            'id' => (int) $row->id,
            'title' => $row->title,
            'note' => $row->note,
            'repeat' => $rule['repeat'],
            'every' => (int) $rule['every'],
            'days' => $rule['days'],
            'times' => $rule['times'],
            'starts_on' => $rule['starts_on'],
            'ends' => $rule['ends'],
            'ends_on' => $rule['ends_on'],
            'ends_after' => $rule['ends_after'],
        ];
    }
}
