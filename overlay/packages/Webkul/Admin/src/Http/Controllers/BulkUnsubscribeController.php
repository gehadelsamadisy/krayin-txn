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
    public function show(string $token): Response
    {
        $email = Unsubscribes::ready() ? Unsubscribes::emailFromToken($token) : null;

        return $this->page($email, $email && Unsubscribes::isSuppressed($email), $token);
    }

    public function unsubscribe(Request $request, string $token): Response
    {
        $email = Unsubscribes::ready() ? Unsubscribes::emailFromToken($token) : null;

        if ($email) {
            Unsubscribes::suppress($email, 'unsubscribed', $request->has('List-Unsubscribe') ? 'One-click unsubscribe (mail app)' : 'Unsubscribe page');
        }

        return $this->page($email, (bool) $email, $token);
    }

    private function page(?string $email, bool $done, string $token): Response
    {
        $vars = ['company' => (string) config('lead_messages.company')];

        return response()->view('admin::bulk-emails.unsubscribe', [
            'email' => $email,
            'done' => $done,
            'token' => $token,
            'title' => BookingEmail::fill((string) config('bulk_mail.page_title'), $vars),
            'text' => BookingEmail::fill((string) config('bulk_mail.page_text'), $vars),
            'doneText' => BookingEmail::fill((string) config('bulk_mail.page_done'), $vars),
            'accent' => (string) config('lead_messages.accent', '#0B84C6'),
            'company' => $vars['company'],
        ], $email ? 200 : 404)->header('X-Robots-Tag', 'noindex');
    }
}
