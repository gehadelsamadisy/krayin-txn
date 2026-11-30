<?php

namespace Webkul\Admin\Http\Controllers\Contact;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Portal\WorkerPortal;
use Webkul\User\Models\UserProxy;

/**
 * The "Login account" card on Contacts > Workers > Edit
 * (contacts/workers/partials/login-account): gives a worker a Krayin login
 * for My work. Link an existing user, create a new one with the Worker role,
 * or unlink. Nothing is emailed: the admin tells the worker the password.
 * Permission: contacts.workers.login.
 */
class WorkerLoginController extends Controller
{
    public function link(Request $request, Worker $worker): RedirectResponse
    {
        $validated = $request->validateWithBag('login', [
            'user_id' => [
                'required', 'integer',
                Rule::exists('users', 'id'),
                Rule::unique('workers', 'user_id')->ignore($worker->id),
            ],
        ], [
            'user_id.unique' => 'That user is already the login of another worker.',
            'user_id.required' => 'Choose a user to link.',
        ], ['user_id' => 'user']);

        $worker->forceFill(['user_id' => (int) $validated['user_id']])->save();
        $user = UserProxy::modelClass()::query()->find($validated['user_id']);

        return $this->back($worker, "{$worker->name} now logs in as {$user->email}.");
    }

    public function create(Request $request, Worker $worker): RedirectResponse
    {
        if ($worker->user_id) {
            return $this->back($worker, null, ['login' => 'This worker already has a login. Unlink it first.']);
        }

        $validated = $request->validateWithBag('login', [
            'login_email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'login_password' => ['required', 'string', 'min:8', 'max:255'],
        ], [
            'login_email.unique' => 'A Krayin user with this email already exists. Link that user instead.',
        ], ['login_email' => 'email', 'login_password' => 'password']);

        DB::transaction(function () use ($worker, $validated) {
            $user = UserProxy::modelClass()::query()->forceCreate([
                'name' => $worker->name,
                'email' => mb_strtolower(trim($validated['login_email'])),
                'password' => Hash::make($validated['login_password']),
                'status' => 1,
                'role_id' => WorkerPortal::roleId(),
                'view_permission' => 'individual',
            ]);

            $worker->forceFill(['user_id' => $user->id])->save();
        });

        return $this->back($worker, "Login created for {$worker->name}. Tell them their email and password; they will see only My work.");
    }

    /** The user account stays (Settings > Users); the worker just has no login any more. */
    public function unlink(Worker $worker): RedirectResponse
    {
        $worker->forceFill(['user_id' => null])->save();

        return $this->back($worker, "{$worker->name} no longer has a login. The user account itself is kept in Settings > Users.");
    }

    private function back(Worker $worker, ?string $message, array $errors = []): RedirectResponse
    {
        $redirect = redirect()->to(route('admin.contacts.workers.edit', $worker->id).'#login-account');

        return $errors ? $redirect->withErrors($errors, 'login') : $redirect->with('success', $message);
    }
}
