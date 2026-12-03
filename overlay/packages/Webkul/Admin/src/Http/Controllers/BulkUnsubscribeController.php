<?php

namespace Webkul\Admin\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller as BaseController;
use Webkul\Admin\Support\BulkEmail\Unsubscribes;
use Webkul\Admin\Support\Contact\BookingEmail;

/**
 * The public unsubscribe page of the bulk emails (no login):
 *   GET  /txn/unsubscribe/{token}  the page with one button
 *   POST /txn/unsubscribe/{token}  the button, and the one-click unsubscribe
 *                                  Gmail and Outlook send (List-Unsubscribe-Post)
 * The token carries the address and a signature (Unsubscribes::token()).
 * Registered in AppServiceProvider with the "api" group (no session, no CSRF).
 */
class BulkUnsubscribeController extends BaseController
{
    /** The question "Are you sure?" with Yes / Cancel (already unsubscribed: says so). */
    public function show(string $token): Response
    {
        $email = Unsubscribes::ready() ? Unsubscribes::emailFromToken($token) : null;

        return $this->page($email, $email && Unsubscribes::isSuppressed($email) ? 'done' : 'ask', $token);
    }

    /**
     * "Yes, unsubscribe" (and the mail apps' one-click POST) unsubscribes;
     * "Cancel" (answer=cancel) changes nothing and says so.
     */
    public function unsubscribe(Request $request, string $token): Response
    {
        $email = Unsubscribes::ready() ? Unsubscribes::emailFromToken($token) : null;

        if (! $email) {
            return $this->page(null, 'ask', $token);
        }

        if ($request->input('answer') === 'cancel') {
            return $this->page($email, Unsubscribes::isSuppressed($email) ? 'done' : 'cancelled', $token);
        }

        Unsubscribes::suppress($email, 'unsubscribed', $request->has('List-Unsubscribe') ? 'One-click unsubscribe (mail app)' : 'Unsubscribe page');

        return $this->page($email, 'done', $token);
    }

    /** $state: ask | done | cancelled. */
    private function page(?string $email, string $state, string $token): Response
    {
        $vars = ['company' => (string) config('lead_messages.company')];

        return response()->view('admin::bulk-emails.unsubscribe', [
            'email' => $email,
            'state' => $state,
            'token' => $token,
            'title' => BookingEmail::fill((string) config('bulk_mail.page_title'), $vars),
            'text' => BookingEmail::fill((string) config('bulk_mail.page_text'), $vars),
            'doneText' => BookingEmail::fill((string) config('bulk_mail.page_done'), $vars),
            'cancelledText' => BookingEmail::fill((string) config('bulk_mail.page_cancelled', "Great, you're still subscribed. Nothing has changed."), $vars),
            'accent' => (string) config('lead_messages.accent', '#0B84C6'),
            'company' => $vars['company'],
        ], $email ? 200 : 404)->header('X-Robots-Tag', 'noindex');
    }
}
