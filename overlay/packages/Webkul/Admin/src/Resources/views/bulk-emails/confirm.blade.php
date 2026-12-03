{{-- Leads > Bulk emails > check before sending (BulkEmailsController::confirm). Styles: settings/txn/partials/tc-styles (.tc). --}}
<x-admin::layouts>
    <x-slot:title>
        Check before sending
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @php $minutes = (int) ceil(max(1, $toSend) / $perMinute); @endphp

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'check', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Bulk emails</span>
                <h1>{{ $kind === 'monthly' ? 'Send the monthly email' : 'Check before sending' }}</h1>
                <p>Nothing has been sent yet.</p>
            </div>
            <a href="{{ route('admin.leads.bulk_emails') }}" class="secondary-button">Back</a>
        </div>

        @if ($problems)
            <div class="tc tc-alert" role="alert">
                @include('admin::settings.txn.partials.icon', ['name' => 'alert'])
                <div>
                    <strong>Can't send</strong>
                    @foreach ($problems as $problem)
                        <div>{{ $problem }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        <section class="tc tc-card is-plain">
            @include('admin::settings.txn.partials.card-head', ['icon' => 'mail', 'title' => '"'.$template->subject.'"', 'text' => 'Template "'.$template->name.'" to the list "'.$list->name.'".'])
            <div class="tc-body">
                <div class="tc tc-statgrid" style="grid-template-columns: repeat(3, minmax(0, 1fr));">
                    <div class="tc-statcard"><b>{{ $toSend }}</b><span>will get it</span></div>
                    <div class="tc-statcard"><b>{{ $skipped }}</b><span>skipped (unsubscribed)</span></div>
                    <div class="tc-statcard"><b>~{{ $minutes }} min</b><span>at {{ $perMinute }} a minute</span></div>
                </div>

                @if ($guardOn)
                    <p class="tc-note">@include('admin::settings.txn.partials.icon', ['name' => 'shield', 'size' => 15]) <span>The email guard is on: only the allowed test addresses really receive it; the others are marked "skipped (guard)". Turn the guard off on Safety to reach customers.</span></p>
                @endif

                @if ($sample->isNotEmpty())
                    <p class="tc-help">First on the list: {{ $sample->pluck('email')->implode(', ') }}{{ $total > $sample->count() ? ' …' : '' }}</p>
                @endif

                <iframe title="Email preview" style="width: 100%; height: 480px; border: 1px solid var(--tc-line); border-radius: 10px; background: #F3F5F7;" src="{{ route('admin.leads.bulk_emails.template.preview', $template->id) }}"></iframe>

                <form method="POST" action="{{ route('admin.leads.bulk_emails.start') }}" onsubmit="return confirm(@js("Send \"{$template->subject}\" to {$toSend} people now?"))" style="display: flex; gap: 10px;">
                    @csrf
                    <input type="hidden" name="list_id" value="{{ $list->id }}">
                    <input type="hidden" name="template_id" value="{{ $template->id }}">
                    <input type="hidden" name="kind" value="{{ $kind }}">
                    <button type="submit" class="primary-button" @disabled($problems || ! $toSend)>Send to {{ $toSend }} {{ $toSend === 1 ? 'person' : 'people' }}</button>
                    <a href="{{ route('admin.leads.bulk_emails') }}" class="secondary-button">Cancel</a>
                </form>
            </div>
        </section>
    </div>
</x-admin::layouts>
