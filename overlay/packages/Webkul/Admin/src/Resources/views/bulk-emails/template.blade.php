{{-- Leads > Bulk emails > template (BulkEmailsController::editTemplate). Live preview in a frame
     (the form is posted to the preview route with target="bulk-preview"). Styles: settings/txn/partials/tc-styles (.tc). --}}
<x-admin::layouts>
    <x-slot:title>
        {{ $template ? $template->name : 'New template' }}
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    <div class="flex flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'pen', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Bulk emails · Template</span>
                <h1>{{ $template ? $template->name : 'New template' }}</h1>
                <p>The wording of one bulk email. The footer (Unsubscribe link, "reply STOP", postal address) is added under it automatically; change it on Settings &gt; TXN Settings &gt; Bulk emails.</p>
            </div>
            @if ($isMonthly)
                <span class="tc-status is-on">Monthly email template</span>
            @endif
            <a href="{{ route('admin.leads.bulk_emails') }}" class="secondary-button">Back to Bulk emails</a>
        </div>

        <div class="tc tc-split">
            <form id="bulk-template-form" method="POST" action="{{ $template ? route('admin.leads.bulk_emails.template.update', $template->id) : route('admin.leads.bulk_emails.template.store') }}" class="tc-card is-plain">
                @csrf
                @if ($template)
                    @method('PUT')
                @endif
                @include('admin::settings.txn.partials.card-head', ['icon' => 'mail', 'title' => 'Wording'])
                <div class="tc-body">
                    <div class="tc-field">
                        <label class="tc-label" for="t-name">Name (only staff see it)</label>
                        <input id="t-name" name="name" maxlength="150" required value="{{ old('name', $template->name ?? '') }}" class="tc-input" @disabled(! $canEdit)>
                    </div>
                    <div class="tc-field">
                        <label class="tc-label" for="t-subject">Subject</label>
                        <input id="t-subject" name="subject" maxlength="250" required value="{{ old('subject', $template->subject ?? '') }}" class="tc-input" data-preview @disabled(! $canEdit)>
                    </div>
                    <div class="tc-field">
                        <label class="tc-label" for="t-body">Email text</label>
                        <textarea id="t-body" name="body" rows="14" maxlength="20000" required class="tc-input" data-preview @disabled(! $canEdit)>{{ old('body', $template->body ?? "Hi {first_name},\n\n") }}</textarea>
                        <p class="tc-help">Placeholders:
                            @foreach ($placeholders as $name => $label)
                                <code title="{{ $label }}">{{ '{'.$name.'}' }}</code>
                            @endforeach
                            · <strong>**bold**</strong> for bold.
                        </p>
                    </div>
                    <div class="tc-grid">
                        <div class="tc-field">
                            <label class="tc-label" for="t-button_label">Button text (optional)</label>
                            <input id="t-button_label" name="button_label" maxlength="100" value="{{ old('button_label', $template->button_label ?? '') }}" class="tc-input" data-preview placeholder="Learn more" @disabled(! $canEdit)>
                        </div>
                        <div class="tc-field">
                            <label class="tc-label" for="t-button_url">Button link (optional)</label>
                            <input id="t-button_url" type="url" name="button_url" maxlength="500" value="{{ old('button_url', $template->button_url ?? '') }}" class="tc-input" data-preview placeholder="https://" @disabled(! $canEdit)>
                            <p class="tc-help">No link = no button.</p>
                        </div>
                    </div>
                    @if ($canEdit)
                        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                            <button type="submit" class="primary-button">Save template</button>
                        </div>
                    @endif
                </div>
            </form>

            <div class="tc-card is-plain tc-sticky">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'eye', 'title' => 'Preview', 'text' => 'As a customer called Jane sees it. Updates while you type.'])
                <div class="tc-body">
                    <iframe name="bulk-preview" title="Email preview" style="width: 100%; height: 620px; border: 1px solid var(--tc-line); border-radius: 10px; background: #F3F5F7;" src="{{ route('admin.leads.bulk_emails.template.preview', $template->id ?? null) }}"></iframe>

                    @if ($template && $canSend)
                        <form method="POST" action="{{ route('admin.leads.bulk_emails.template.test', $template->id) }}" style="display: flex; gap: 8px; align-items: end; flex-wrap: wrap;">
                            @csrf
                            <div class="tc-field" style="flex: 1 1 200px;">
                                <label class="tc-label" for="t-to">Send a test (saved version) to</label>
                                <input id="t-to" type="email" name="to" required class="tc-input" list="t-to-list" value="{{ $testTo[0] ?? '' }}">
                                <datalist id="t-to-list">
                                    @foreach ($testTo as $address)
                                        <option value="{{ $address }}">
                                    @endforeach
                                </datalist>
                            </div>
                            <button type="submit" class="secondary-button">Send test</button>
                        </form>
                        <p class="tc-help">While the email guard is on, only the allowed test addresses (Safety) receive it.</p>
                    @endif

                    @if ($template && $canEdit)
                        <form method="POST" action="{{ route('admin.leads.bulk_emails.template.delete', $template->id) }}" onsubmit="return confirm('Delete this template? Past sends stay in the history.')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="tc-btn is-danger">Delete template</button>
                        </form>
                    @endif
                </div>
            </div>
        </div>

        {{-- Hidden form that posts the unsaved text to the preview frame. --}}
        <form id="bulk-preview-form" method="POST" action="{{ route('admin.leads.bulk_emails.template.preview', $template->id ?? null) }}" target="bulk-preview" style="display: none;">
            @csrf
            <input type="hidden" name="subject"><input type="hidden" name="body"><input type="hidden" name="button_label"><input type="hidden" name="button_url">
        </form>
    </div>

    @pushOnce('scripts')
        <script>
            (() => {
                // Started after Krayin's Vue has re-rendered the page on "load" (elements found earlier are replaced).
                const start = () => {
                    const form = document.getElementById('bulk-template-form');
                    const preview = document.getElementById('bulk-preview-form');
                    let timer = null;

                    if (! form || ! preview) {
                        return;
                    }

                    const refresh = () => {
                        ['subject', 'body', 'button_label', 'button_url'].forEach((name) => {
                            preview.querySelector(`[name="${name}"]`).value = form.querySelector(`[name="${name}"]`)?.value ?? '';
                        });
                        preview.submit();
                    };

                    form.addEventListener('input', (event) => {
                        if (event.target.matches('[data-preview]')) {
                            clearTimeout(timer);
                            timer = setTimeout(refresh, 500);
                        }
                    });
                };

                if (document.readyState === 'complete') { setTimeout(start, 0); } else { window.addEventListener('load', () => setTimeout(start, 0)); }
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
