{{-- Leads > Bulk emails > one list (BulkEmailsController::showList). Styles: settings/txn/partials/tc-styles (.tc). --}}
<x-admin::layouts>
    <x-slot:title>
        {{ $list->name }}
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @php $isStage = $list->source === 'stage'; @endphp

    <div class="flex flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => $isStage ? 'layers' : 'list', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Bulk emails · List</span>
                <h1>{{ $list->name }}</h1>
                <p>{{ $isStage
                    ? 'Every lead now in the Monthly Emails stage that has an email address. Read live from the leads: a lead that moves into or out of the stage is in or out of the next send.'
                    : ($list->notes ?: 'Emails imported by hand. These people are not contacts or leads in Krayin.') }}</p>
                <div class="tc-stats">
                    <span class="tc-stat"><b>{{ $total }}</b> {{ $total === 1 ? 'address' : 'addresses' }}</span>
                    @if ($isStage && $noEmail)
                        <span class="tc-stat"><b>{{ $noEmail }}</b> leads without an email</span>
                    @endif
                </div>
            </div>
            <a href="{{ route('admin.leads.bulk_emails') }}" class="secondary-button">Back to Bulk emails</a>
        </div>

        @if ($canEdit && ! $isStage)
            <div class="tc tc-split">
                <form method="POST" action="{{ route('admin.leads.bulk_emails.lists.add', $list->id) }}" enctype="multipart/form-data" class="tc-card is-plain">
                    @csrf
                    @include('admin::settings.txn.partials.card-head', ['icon' => 'plus', 'title' => 'Add emails', 'text' => 'An address already on the list is left as it is.'])
                    <div class="tc-body">
                        <div class="tc-field">
                            <label class="tc-label" for="a-emails">Paste emails</label>
                            <textarea id="a-emails" name="emails" rows="6" class="tc-input" placeholder="jane@example.com, Jane&#10;John Smith &lt;john@example.com&gt;"></textarea>
                            <p class="tc-help">One person per line: an email, optionally with a name. A header row "Email" / "First name" is understood.</p>
                        </div>
                        <div class="tc-field">
                            <label class="tc-label" for="a-file">…or upload a CSV / text file</label>
                            <input id="a-file" type="file" name="file" accept=".csv,.txt,.tsv" class="tc-input">
                        </div>
                        <div><button type="submit" class="primary-button">Add to list</button></div>
                    </div>
                </form>

                <div class="tc-card is-plain">
                    @include('admin::settings.txn.partials.card-head', ['icon' => 'pen', 'title' => 'Name and notes'])
                    <form method="POST" action="{{ route('admin.leads.bulk_emails.lists.update', $list->id) }}" class="tc-body">
                        @csrf
                        @method('PUT')
                        <div class="tc-field">
                            <label class="tc-label" for="u-name">Name</label>
                            <input id="u-name" name="name" maxlength="150" required value="{{ $list->name }}" class="tc-input">
                        </div>
                        <div class="tc-field">
                            <label class="tc-label" for="u-notes">Notes</label>
                            <input id="u-notes" name="notes" maxlength="500" value="{{ $list->notes }}" class="tc-input">
                        </div>
                        <div><button type="submit" class="secondary-button">Save</button></div>
                    </form>
                    <form method="POST" action="{{ route('admin.leads.bulk_emails.lists.delete', $list->id) }}" class="tc-body" style="padding-top: 0;" onsubmit="return confirm('Delete this list and every email on it? Past sends stay in the history.')">
                        @csrf
                        @method('DELETE')
                        <div><button type="submit" class="tc-btn is-danger">Delete list</button></div>
                    </form>
                </div>
            </div>
        @endif

        <section class="tc tc-card is-plain">
            <form method="GET" class="tc-body" style="flex-direction: row; align-items: center; gap: 10px;">
                <input type="search" name="q" value="{{ $q }}" placeholder="Search email or name" class="tc-input" style="max-width: 280px;">
                <button type="submit" class="secondary-button">Search</button>
            </form>

            @if ($members->isEmpty())
                <div class="tc-empty-state">
                    @include('admin::settings.txn.partials.icon', ['name' => 'users', 'size' => 34])
                    <strong>Nobody here</strong>
                    {{ $isStage ? 'No lead in Monthly Emails has an email address.' : 'Paste emails or upload a file above.' }}
                </div>
            @else
                <div class="tc-table-wrap">
                    <table class="tc-table">
                        <thead><tr><th>Email</th><th>First name</th>@if ($isStage)<th>Lead</th>@endif<th></th></tr></thead>
                        <tbody>
                            @foreach ($members as $member)
                                <tr>
                                    <td>{{ $member['email'] }}</td>
                                    <td>{{ $member['first_name'] ?: '—' }}</td>
                                    @if ($isStage)
                                        <td>@if ($member['lead_id'])<a class="tc-link" href="{{ route('admin.leads.view', $member['lead_id']) }}">Lead #{{ $member['lead_id'] }}</a>@endif</td>
                                    @endif
                                    <td style="text-align: right;">
                                        @if (isset($suppressed[$member['email']]))
                                            <span class="tc-status is-warn">Unsubscribed</span>
                                        @endif
                                        @if ($canEdit && ! $isStage)
                                            <form method="POST" action="{{ route('admin.leads.bulk_emails.lists.remove_member', [$list->id, $member['id']]) }}" style="display: inline;">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="tc-btn">Remove</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div>{{ $members->links() }}</div>
    </div>
</x-admin::layouts>
