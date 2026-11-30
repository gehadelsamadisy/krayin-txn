{{-- Contacts > Workers > Edit: the worker's login for My work (WorkerLoginController). Needs $worker; tc styles come from the form. --}}
@php
    $loginUser = $worker->user_id
        ? \Webkul\User\Models\User::query()->with('role')->find($worker->user_id)
        : null;
    $linkable = $loginUser ? collect() : \Illuminate\Support\Facades\DB::table('users')
        ->leftJoin('workers', 'workers.user_id', '=', 'users.id')
        ->whereNull('workers.id')
        ->orderBy('users.name')
        ->get(['users.id', 'users.name', 'users.email']);
    $loginErrors = $errors->getBag('login');
    $isWorkerRole = $loginUser && \Webkul\Admin\Support\Portal\WorkerPortal::isPortalOnly($loginUser);
@endphp

<section class="tc tc-card is-plain" id="login-account" v-pre>
    @include('admin::settings.txn.partials.card-head', [
        'icon' => 'key',
        'title' => 'Login account',
        'text' => 'Lets the worker sign in to Krayin and see only their own visits, route and customer details (My work).',
        'aside' => $loginUser
            ? '<span class="tc-status '.($loginUser->status ? 'is-on' : 'is-warn').'">'.($loginUser->status ? 'Can log in' : 'User is inactive').'</span>'
            : '<span class="tc-status is-off">No login</span>',
    ])

    <div class="tc-body">
        @if ($loginErrors->any())
            <p class="tc-problem is-failed" role="alert" style="margin: 0;"><strong>Not saved.</strong> {{ $loginErrors->first() }}</p>
        @endif

        @if ($loginUser)
            <div class="wl-row">
                <span class="tc-avatar">{{ mb_strtoupper(mb_substr($loginUser->name, 0, 1)) }}</span>
                <div class="wl-who">
                    <strong>{{ $loginUser->email }}</strong>
                    <span>{{ $loginUser->name }} · Role: {{ $loginUser->role?->name ?? 'none' }}</span>
                </div>
                <form method="POST" action="{{ route('admin.contacts.workers.login.unlink', $worker->id) }}"
                    onsubmit="return confirm(@js('Unlink this login from '.$worker->name.'? The user account stays in Settings > Users.'))">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="tc-btn is-danger">Unlink</button>
                </form>
            </div>
            <p class="tc-help" style="margin: 0;">
                @if ($isWorkerRole)
                    They sign in with this email and see only My work.
                @else
                    This user's role gives more than My work; they see My work plus whatever their role allows.
                @endif
                To change the password or switch the user off, use Settings &gt; Users.
            </p>
        @else
            <div class="tc-grid">
                <form method="POST" action="{{ route('admin.contacts.workers.login.create', $worker->id) }}" class="wl-box">
                    @csrf
                    <strong class="wl-box-title">Create a login</strong>
                    <div class="tc-field">
                        <label for="login_email" class="tc-label">Email</label>
                        <input id="login_email" name="login_email" type="email" required maxlength="255" class="tc-input"
                            value="{{ old('login_email', $worker->email) }}" autocomplete="off" placeholder="name@company.com">
                    </div>
                    <div class="tc-field">
                        <label for="login_password" class="tc-label">Password <span class="tc-sublabel">(at least 8 characters)</span></label>
                        <input id="login_password" name="login_password" type="password" required minlength="8" maxlength="255" class="tc-input" autocomplete="new-password">
                        <label class="tc-help" style="display: inline-flex; gap: 6px; align-items: center;">
                            <input type="checkbox" onchange="document.getElementById('login_password').type = this.checked ? 'text' : 'password'"> Show password
                        </label>
                    </div>
                    <p class="tc-help" style="margin: 0;">Role "Worker": only My work. Nothing is emailed; tell the worker their email and password.</p>
                    <div><button type="submit" class="primary-button">Create login</button></div>
                </form>

                <form method="POST" action="{{ route('admin.contacts.workers.login.link', $worker->id) }}" class="wl-box">
                    @csrf
                    <strong class="wl-box-title">Or link an existing user</strong>
                    @if ($linkable->isEmpty())
                        <p class="tc-empty">Every Krayin user is already linked to a worker.</p>
                    @else
                        <div class="tc-field">
                            <label for="login_user_id" class="tc-label">User</label>
                            <select id="login_user_id" name="user_id" required class="tc-input">
                                <option value="">Choose a user</option>
                                @foreach ($linkable as $option)
                                    <option value="{{ $option->id }}" @selected((int) old('user_id') === (int) $option->id)>{{ $option->name }} ({{ $option->email }})</option>
                                @endforeach
                            </select>
                        </div>
                        <p class="tc-help" style="margin: 0;">The user keeps their role. Only users not linked to another worker are listed.</p>
                        <div><button type="submit" class="secondary-button">Link user</button></div>
                    @endif
                </form>
            </div>
        @endif
    </div>
</section>

@pushOnce('styles')
<style>
    .wl-row { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    .wl-who { flex: 1 1 200px; min-width: 0; display: flex; flex-direction: column; line-height: 1.35; }
    .wl-who strong { font-weight: 600; overflow-wrap: anywhere; }
    .wl-who span { color: var(--tc-muted); font-size: 13px; }
    .wl-box { display: flex; flex-direction: column; gap: 12px; padding: 14px 16px; border: 1px solid var(--tc-line); border-radius: 10px; }
    .wl-box-title { font-size: 14px; font-weight: 600; }
</style>
@endPushOnce
