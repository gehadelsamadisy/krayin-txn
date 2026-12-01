<?php

namespace Webkul\Admin\Http\Controllers\Contact;

use Illuminate\Http\Request;
use Illuminate\View\View;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Portal\LiveStream;
use Webkul\Admin\Support\Portal\WorkerChat;

/**
 * Workers chat (sidebar item; permission workers_chat): the workers on the
 * left, one worker's conversation on the right. Opening it marks that
 * worker's messages read; an answer is texted to the worker
 * (Support\Portal\WorkerChat). New messages appear without a reload.
 */
class WorkersChatController extends Controller
{
    public function index(Request $request): View
    {
        $conversations = WorkerChat::conversations();
        $chosenId = (int) $request->query('worker', 0);
        $chosen = $conversations->firstWhere('worker.id', $chosenId)['worker'] ?? ($conversations->first()['worker'] ?? null);

        if ($chosen) {
            WorkerChat::markRead($chosen->id, 'admin');
            $conversations = WorkerChat::conversations();
        }

        return view('admin::contacts.workers-chat.index', [
            'conversations' => $conversations,
            'chosen' => $chosen,
            'messages' => $chosen ? WorkerChat::thread($chosen->id) : collect(),
            'live' => (bool) config('automation.visits.live_chat', true),
        ]);
    }

    /** An answer to the worker (texted to them). JSON for the page's own fetch, else back to the chat. */
    public function send(Request $request, int $worker)
    {
        $worker = Worker::query()->findOrFail($worker);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ], ['body.required' => 'Write a message first.']);

        $id = WorkerChat::post($worker, 'admin', trim($validated['body']), 'message', null, auth()->guard('user')->user());

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['id' => $id]);
        }

        return redirect()->route('admin.workers_chat.index', ['worker' => $worker->id])->with('success', 'Sent to '.$worker->name.'.');
    }

    /** Live connection for this page and the sidebar badge. */
    public function stream()
    {
        return LiveStream::response(
            fn () => ['version' => WorkerChat::version(), 'unread' => WorkerChat::unreadForAdmins()],
            max(0, (int) config('automation.visits.stream_seconds', 120))
        );
    }
}
