{{-- Settings > TXN Settings > Emails (TxnSettingsController). The preview is
     the real email template rendered with a sample customer; the script below
     puts the text being typed into it (same rules as BookingEmail: placeholders,
     **bold**, empty parts hidden, signature lines with empty placeholders left out).
     Styles: partials/tc-styles (.tc, scoped). --}}
<x-admin::layouts>
    <x-slot:title>{{ $title }}</x-slot>

    @php
        $groups = \Webkul\Admin\Support\Contact\TxnSettings::EMAIL_PARTS;
        $groupIcons = ['shared' => 'pen', 'link' => 'mail', 'reminder' => 'bell', 'final' => 'clock', 'cancelled' => 'alert', 'rescheduled' => 'calendar', 'confirmed' => 'calendar', 'visit_reminder' => 'home', 'review_request' => 'sparkle'];
        $smsKey = 'sms.templates.booking_link';
        $smsValue = old('sms_booking_link', $values[$smsKey]);

        // Service-specific wording (ServiceTemplates): after a refused save, the typed values come back.
        $svcHasOld = old('svc_sent') !== null;
        $svcTotal = collect($svcServices)->sum('count');
        $svcChannels = [
            'email' => ['Emails', 'Same placeholders as the emails above. A part you leave empty, or leave as the default, follows the default wording.'],
            'sms' => ['Text messages', 'Placeholders: {'.implode('} {', array_keys($smsPlaceholders)).'}. One line; the booking-link and reminder texts need {link}.'],
            'ai' => ['AI replies', 'Sent by AI reply booking (Automation). Placeholders: {'.implode('} {', array_keys($aiPlaceholders)).'}. One line.'],
        ];
    @endphp

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-4">
        @include('admin::settings.txn.partials.top')

        <section class="tc tc-card is-plain">
            @include('admin::settings.txn.partials.card-head', ['icon' => 'tag', 'title' => 'Placeholders', 'text' => 'Type these in any part; each email fills in the real values. Put **two stars** around words to make them bold. An empty part is left out of the email.'])
            <div class="tc-body">
                <div class="tc-chips">
                    @foreach ($placeholders as $name => $meaning)
                        <code class="tc-chip" title="{{ $meaning }}">{{ '{'.$name.'}' }}</code>
                    @endforeach
                </div>
                <div class="tc-grid">
                    @foreach ($placeholders as $name => $meaning)
                        <p class="tc-help"><strong>{{ '{'.$name.'}' }}</strong> {{ $meaning }}</p>
                    @endforeach
                </div>
            </div>
        </section>

        <div class="tc tc-split">
            <form method="POST" action="{{ route('admin.settings.txn.emails.update') }}" class="tc-form">
                @csrf
                @method('PUT')

                @foreach ($groups as $group => [$groupTitle, $parts])
                    @php
                        $resetButton = $canEdit
                            ? '<button type="submit" name="reset" value="emails:'.e($group).'" formnovalidate class="tc-link" onclick="return confirm(\'Put this email back to its default wording?\')">Reset this email</button>'
                            : '';
                    @endphp
                    <section class="tc-card is-plain">
                        @include('admin::settings.txn.partials.card-head', ['icon' => $groupIcons[$group] ?? 'mail', 'title' => $groupTitle, 'aside' => $resetButton])
                        <div class="tc-body">
                            @foreach ($parts as $part => [$label, $oneLine, $required])
                                @php
                                    $key = "lead_messages.templates.{$group}.{$part}";
                                    $value = old("parts.{$group}.{$part}", $values[$key]);
                                @endphp
                                <div class="tc-field">
                                    <label for="p-{{ $group }}-{{ $part }}" class="tc-label">{{ $label }} @unless ($required) <span class="tc-sublabel">(can be empty)</span> @endunless</label>
                                    @if ($oneLine)
                                        <input id="p-{{ $group }}-{{ $part }}" type="text" name="parts[{{ $group }}][{{ $part }}]" value="{{ $value }}" maxlength="300"
                                            data-group="{{ $group }}" data-part="{{ $part }}" class="txn-part tc-input" @disabled(! $canEdit)>
                                    @else
                                        <textarea id="p-{{ $group }}-{{ $part }}" name="parts[{{ $group }}][{{ $part }}]" rows="{{ $part === 'signature' ? 4 : 3 }}" maxlength="3000"
                                            data-group="{{ $group }}" data-part="{{ $part }}" class="txn-part tc-input" @disabled(! $canEdit)>{{ $value }}</textarea>
                                    @endif
                                    @include('admin::settings.txn.partials.field-meta', ['key' => $key, 'defaultText' => (string) $defaults[$key]])
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endforeach

                <section class="tc-card is-plain">
                    @include('admin::settings.txn.partials.card-head', ['icon' => 'message', 'title' => 'Text messages (SMS)', 'text' => 'Sent with the booking-link email when the customer has a phone number.'])
                    <div class="tc-body">
                        <div class="tc-chips">
                            @foreach ($smsPlaceholders as $name => $meaning)
                                <code class="tc-chip {{ $name === 'link' ? '' : 'is-muted' }}" title="{{ $meaning }}">{{ '{'.$name.'}' }}</code>
                            @endforeach
                        </div>
                        <div class="tc-field">
                            <label for="f-sms" class="tc-label">{{ $fields[$smsKey][2] }} <span class="tc-sublabel">({{ '{link}' }} is required, one line)</span></label>
                            <textarea id="f-sms" name="sms_booking_link" rows="3" maxlength="{{ $fields[$smsKey][3]['max'] }}" class="tc-input" @disabled(! $canEdit)>{{ $smsValue }}</textarea>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $smsKey, 'defaultText' => (string) $defaults[$smsKey]])
                        </div>
                        <div class="tc-phone">
                            <span class="tc-preview-label">What the customer gets</span>
                            <div class="tc-bubble" id="sms-preview"></div>
                            <div class="tc-count">
                                <span class="tc-meter" id="sms-meter"><i></i></span>
                                <span id="sms-count"></span>
                            </div>
                        </div>

                        @php
                            $moreTexts = [
                                ['sms.templates.reminder', 'sms_reminder', 'with the reminder email, when the SMS engine\'s reminder text is on; {link} required'],
                                ['sms.templates.final', 'sms_final', 'with the final email, when the SMS engine\'s final text is on'],
                                ['sms.templates.cancelled', 'sms_cancelled', 'when a visit is canceled, if the SMS engine\'s cancellation text is on'],
                                ['sms.templates.rescheduled', 'sms_rescheduled', 'when a visit is moved to a new time'],
                                ['sms.templates.confirmed', 'sms_confirmed', 'in the Yelp chat when a Yelp customer\'s visit is booked, if automatic replies in the Yelp chat are on'],
                                ['sms.templates.visit_reminder', 'sms_visit_reminder', 'the "we\'re coming" reminder: as a text when the SMS engine\'s visit reminder text is on, and in the Yelp chat for Yelp customers'],
                            ];
                        @endphp
                        @foreach ($moreTexts as [$textKey, $textName, $textHelp])
                            <div class="tc-field" style="padding-top: 14px; border-top: 1px dashed var(--tc-line);">
                                <label for="f-{{ $textName }}" class="tc-label">{{ $fields[$textKey][2] }} <span class="tc-sublabel">({{ $textHelp }})</span></label>
                                <textarea id="f-{{ $textName }}" name="{{ $textName }}" rows="2" maxlength="{{ $fields[$textKey][3]['max'] }}" class="tc-input" @disabled(! $canEdit)>{{ old($textName, $values[$textKey]) }}</textarea>
                                @include('admin::settings.txn.partials.field-meta', ['key' => $textKey, 'defaultText' => (string) $defaults[$textKey]])
                            </div>
                        @endforeach
                    </div>
                </section>

                {{-- Service-specific wording (Support\Contact\ServiceTemplates): folded, one service at a time. --}}
                @if ($svcServices)
                    <details class="tc-card is-plain" id="svc-wording" @if ($svcHasOld) open @endif>
                        <summary class="tc-head">
                            <span class="tc-mark">@include('admin::settings.txn.partials.icon', ['name' => 'layers'])</span>
                            <div class="tc-title">
                                <h2>Service-specific wording</h2>
                                <p>Give one service its own emails, texts or AI replies. Everything you don't customize uses the default wording above.</p>
                            </div>
                            @if ($svcTotal)
                                <span class="tc-badge tc-badge-saved">{{ $svcTotal }} customized</span>
                            @endif
                            <span class="tc-chevron">@include('admin::settings.txn.partials.icon', ['name' => 'chevron'])</span>
                        </summary>
                        <div class="tc-body">
                            <input type="hidden" name="svc_sent" value="1">

                            <div class="tc-svcw-pick" role="tablist" aria-label="Service">
                                @foreach (array_keys($svcServices) as $i => $category)
                                    <button type="button" role="tab" class="tc-svcw-tab {{ $i === 0 ? 'is-active' : '' }}" data-svc-tab="{{ $i }}" aria-selected="{{ $i === 0 ? 'true' : 'false' }}">
                                        {{ $category }}
                                        <span class="tc-svcw-count" data-svc-count="{{ $i }}" title="Customized messages">{{ $svcServices[$category]['count'] ?: '' }}</span>
                                    </button>
                                @endforeach
                            </div>

                            @foreach (array_keys($svcServices) as $i => $category)
                                <div class="tc-svcw-panel {{ $i === 0 ? 'is-active' : '' }}" data-svc-panel="{{ $i }}" data-svc-name="{{ $category }}" role="tabpanel">
                                    <input type="hidden" name="svc[{{ $i }}][category]" value="{{ $category }}">

                                    @foreach ($svcChannels as $channel => [$channelTitle, $channelHelp])
                                        <div class="tc-svcw-group">
                                            <div class="tc-svcw-group-head">
                                                <strong>{{ $channelTitle }}</strong>
                                                <span>{{ $channelHelp }}</span>
                                            </div>

                                            @foreach ($svcKinds[$channel] as $kind => $meta)
                                                @php
                                                    $savedWording = $svcServices[$category][$channel][$kind] ?? null;
                                                    $oldWording = $svcHasOld ? old("svc.{$i}.{$channel}.{$kind}") : null;
                                                    $custom = $svcHasOld
                                                        ? $oldWording !== null
                                                        : (is_array($savedWording) ? count(array_filter($savedWording, fn ($text) => trim((string) $text) !== '')) > 0 : trim((string) $savedWording) !== '');
                                                    $fieldId = "svc-{$i}-{$channel}-{$kind}";
                                                @endphp
                                                <div class="tc-svcw-kind {{ $custom ? 'is-custom' : '' }}" data-svc-kind>
                                                    <div class="tc-svcw-row">
                                                        <span class="tc-svcw-name">{{ $meta['label'] }}</span>
                                                        <span class="tc-svcw-state" data-svc-state>{{ $custom ? 'Customized' : 'Uses default' }}</span>
                                                        @if ($canEdit)
                                                            <button type="button" class="tc-link" data-svc-customize>Customize</button>
                                                            <button type="button" class="tc-link" data-svc-default>Back to default</button>
                                                        @endif
                                                    </div>
                                                    <div class="tc-svcw-fields">
                                                        @if ($channel === 'email')
                                                            @foreach ($meta['parts'] as $part => $partMeta)
                                                                @php
                                                                    $partValue = is_array($oldWording) && array_key_exists($part, $oldWording)
                                                                        ? $oldWording[$part]
                                                                        : (is_array($savedWording) && trim((string) ($savedWording[$part] ?? '')) !== '' ? $savedWording[$part] : $partMeta['default']);
                                                                @endphp
                                                                <div class="tc-field">
                                                                    <label for="{{ $fieldId }}-{{ $part }}" class="tc-label">{{ $partMeta['label'] }}</label>
                                                                    @if ($partMeta['one_line'])
                                                                        <input id="{{ $fieldId }}-{{ $part }}" type="text" name="svc[{{ $i }}][email][{{ $kind }}][{{ $part }}]" value="{{ $partValue }}" maxlength="300"
                                                                            data-default="{{ $partMeta['default'] }}" data-svc="{{ $i }}" data-group="{{ $kind }}" data-part="{{ $part }}"
                                                                            class="tc-input txn-svc-field txn-svc-part" @disabled(! $canEdit || ! $custom)>
                                                                    @else
                                                                        <textarea id="{{ $fieldId }}-{{ $part }}" name="svc[{{ $i }}][email][{{ $kind }}][{{ $part }}]" rows="3" maxlength="3000"
                                                                            data-default="{{ $partMeta['default'] }}" data-svc="{{ $i }}" data-group="{{ $kind }}" data-part="{{ $part }}"
                                                                            class="tc-input txn-svc-field txn-svc-part" @disabled(! $canEdit || ! $custom)>{{ $partValue }}</textarea>
                                                                    @endif
                                                                </div>
                                                            @endforeach
                                                        @else
                                                            @php
                                                                $textValue = is_string($oldWording) ? $oldWording : (trim((string) $savedWording) !== '' ? $savedWording : $meta['default']);
                                                            @endphp
                                                            <textarea id="{{ $fieldId }}" name="svc[{{ $i }}][{{ $channel }}][{{ $kind }}]" rows="2" maxlength="{{ $meta['max'] }}" aria-label="{{ $category }}: {{ $meta['label'] }}"
                                                                data-default="{{ $meta['default'] }}" class="tc-input txn-svc-field" @disabled(! $canEdit || ! $custom)>{{ $textValue }}</textarea>
                                                        @endif
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif

                @include('admin::settings.txn.partials.savebar', ['resetLabel' => 'Reset all emails', 'resetConfirm' => 'Put all emails, texts and the service-specific wording back to their default wording?'])
            </form>

            <section class="tc-card is-plain tc-sticky">
                @include('admin::settings.txn.partials.card-head', [
                    'icon' => 'eye',
                    'title' => 'Preview',
                    'text' => 'Sample customer "Jane", gutter service, sample times. Updates while you type; Save to keep it.',
                ])
                <div class="tc-body">
                    <div class="tc-label-row">
                        <select id="preview-kind" class="tc-input is-short" aria-label="Which email to preview">
                            @foreach ($previews as $id => $preview)
                                <option value="{{ $id }}">{{ $preview['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <p class="tc-help" style="font-size: 13px;">Subject: <strong id="preview-subject" style="color: var(--tc-ink);"></strong></p>
                    <p class="tc-meta" id="preview-svc" style="display: none;">
                        <span class="tc-badge tc-badge-saved" id="preview-svc-name"></span>
                        <span>wording</span>
                        <button type="button" class="tc-link" id="preview-svc-off">Show the default</button>
                    </p>
                    <iframe id="email-preview" title="Email preview" srcdoc="{{ $previews['link']['html'] }}" class="tc-frame"></iframe>
                </div>
            </section>
        </div>

        @include('admin::settings.txn.partials.log')
    </div>

    @push('styles')
        <style>
            /* Service-specific wording (scoped: the precompiled Tailwind build ignores new classes). */
            .tc-svcw-pick { display: flex; flex-wrap: wrap; gap: 6px; }
            .tc-svcw-tab { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border: 1px solid var(--tc-line); border-radius: 999px; background: var(--tc-panel); color: var(--tc-ink); font-size: 13px; font-weight: 600; cursor: pointer; }
            .tc-svcw-tab:hover { border-color: var(--tc-brand); }
            .tc-svcw-tab.is-active { border-color: var(--tc-brand); background: var(--tc-brand-soft); color: var(--tc-brand); }
            .tc-svcw-count { min-width: 18px; padding: 0 6px; border-radius: 999px; background: var(--tc-brand); color: #fff; font-size: 11px; line-height: 18px; text-align: center; }
            .tc-svcw-count:empty { display: none; }
            .tc-svcw-panel { display: flex; flex-direction: column; gap: 14px; }
            .tc-svcw-panel:not(.is-active) { display: none; }
            .tc-svcw-group { border: 1px solid var(--tc-line); border-radius: 10px; overflow: hidden; }
            .tc-svcw-group-head { display: flex; flex-direction: column; gap: 2px; padding: 9px 14px; background: var(--tc-band); }
            .tc-svcw-group-head strong { font-size: 13px; font-weight: 700; }
            .tc-svcw-group-head span { font-size: 12px; color: var(--tc-muted); line-height: 1.4; }
            .tc-svcw-kind { border-top: 1px solid var(--tc-line); }
            .tc-svcw-row { display: flex; align-items: center; gap: 12px; padding: 9px 14px; }
            .tc-svcw-name { flex: 1 1 auto; min-width: 0; font-size: 13.5px; font-weight: 600; }
            .tc-svcw-state { font-size: 12px; color: var(--tc-muted); white-space: nowrap; }
            .tc-svcw-kind.is-custom .tc-svcw-state { color: var(--tc-brand); font-weight: 600; }
            .tc-svcw-row .tc-link { align-self: center; white-space: nowrap; }
            .tc-svcw-kind:not(.is-custom) [data-svc-default], .tc-svcw-kind.is-custom [data-svc-customize] { display: none; }
            .tc-svcw-fields { display: flex; flex-direction: column; gap: 10px; padding: 2px 14px 14px; }
            .tc-svcw-kind:not(.is-custom) .tc-svcw-fields { display: none; }
        </style>
    @endpush

    @pushOnce('scripts')
        <script>
            // Krayin mounts Vue over the page on window load, which replaces these
            // elements: so nothing is looked up ahead of time and every listener
            // is on the document (delegated), working before and after the mount.
            (() => {
                const baseVars = @json($sampleVars);
                const previews = @json($previews);
                const smsVars = @json($smsSampleVars);
                const byId = (id) => document.getElementById(id);

                // Service whose wording the preview shows (its panel index), or null = the default wording.
                let previewSvc = null;
                const svcName = () => previewSvc === null ? '' : (document.querySelector(`[data-svc-panel="${previewSvc}"]`)?.dataset.svcName || '');

                // A customized service part wins over the default (ServiceTemplates::email); empty = the default.
                const value = (group, part) => {
                    if (previewSvc !== null) {
                        const own = document.querySelector(`.txn-svc-part[data-svc="${previewSvc}"][data-group="${group}"][data-part="${part}"]:not(:disabled)`);
                        if (own && own.value.trim() !== '') {
                            return own.value;
                        }
                    }
                    const field = document.querySelector(`.txn-part[data-group="${group}"][data-part="${part}"]`);
                    return field ? field.value : '';
                };

                // BookingEmail::fill ({service} = the previewed service, as in the real email)
                const fill = (template, dropEmptyLines) => {
                    const vars = previewSvc === null ? baseVars : { ...baseVars, service: svcName().toLowerCase() };
                    let text = template.replace(/\r\n/g, '\n');

                    if (dropEmptyLines) {
                        text = text.split('\n').filter((line) => {
                            const names = [...line.matchAll(/\{([a-z_]+)\}/g)].map((m) => m[1]);
                            return ! names.length || names.some((name) => String(vars[name] ?? '').trim() !== '');
                        }).join('\n');
                    }

                    return text.replace(/\{([a-z_]+)\}/g, (all, name) => (name in vars ? vars[name] : all));
                };

                // BookingEmail::html
                const html = (text) => {
                    const div = document.createElement('div');
                    div.textContent = text.trim();
                    return div.innerHTML.replace(/\n/g, '<br>').replace(/\*\*([\s\S]+?)\*\*/g, '<strong>$1</strong>');
                };

                const plain = (text) => text.trim().replace(/\*\*([\s\S]+?)\*\*/g, '$1');

                const set = (doc, id, text, hideWhenEmpty = true) => {
                    const element = doc.getElementById(id);

                    if (element) {
                        element.innerHTML = html(text);

                        if (hideWhenEmpty) {
                            element.style.display = text.trim() ? '' : 'none';
                        }
                    }
                };

                function update() {
                    const frame = byId('email-preview');
                    const select = byId('preview-kind');
                    const doc = frame ? frame.contentDocument : null;
                    const preview = select ? previews[select.value] : null;

                    if (! doc || ! doc.getElementById('txn-intro') || ! preview) {
                        return;
                    }

                    const kind = preview.kind;
                    const intro = kind === 'reminder' && ! preview.offer ? 'intro_no_times' : 'intro';

                    byId('preview-subject').textContent = plain(fill(value(kind, 'subject')));
                    set(doc, 'txn-header', fill(value('shared', 'header')));
                    set(doc, 'txn-greeting', fill(value('shared', 'greeting')));
                    set(doc, 'txn-intro', fill(value(kind, intro)), false);
                    set(doc, 'txn-closing', preview.closing ? fill(value(kind, 'closing')) : '');
                    set(doc, 'txn-fallback', fill(value('shared', 'fallback')), false);
                    set(doc, 'txn-signature', fill(value('shared', 'signature'), true));

                    const button = fill(value('shared', 'button'));
                    set(doc, 'txn-button', button, false);
                    const box = doc.getElementById('txn-button-box');
                    if (box) {
                        box.style.display = button.trim() ? '' : 'none';
                    }

                    // Google review email: its own button ("button" part of that email).
                    const reviewBox = doc.getElementById('txn-review-box');
                    if (reviewBox) {
                        const reviewButton = fill(value(kind, 'button'));
                        set(doc, 'txn-review-button', reviewButton, false);
                        reviewBox.style.display = reviewButton.trim() ? '' : 'none';
                    }

                    const badge = byId('preview-svc');
                    if (badge) {
                        badge.style.display = previewSvc === null ? 'none' : '';
                        byId('preview-svc-name').textContent = svcName();
                    }
                }

                // Shows email $kind in the preview (reloads the frame; update() runs on load).
                const showKind = (kind) => {
                    const select = byId('preview-kind');
                    if (select && previews[kind] && select.value !== kind) {
                        select.value = kind;
                        byId('email-preview').srcdoc = previews[kind].html;
                    } else {
                        update();
                    }
                };

                // Text message preview and length (one SMS = 160 plain characters;
                // longer texts go as several parts, 153 characters each).
                const updateSms = () => {
                    const smsField = byId('f-sms');
                    if (! smsField) {
                        return;
                    }

                    let text = smsField.value.replace(/\{([a-z_]+)\}/g, (all, name) => (name in smsVars ? smsVars[name] : all)).trim();
                    if (! text.includes(smsVars.link)) {
                        text = (text + ' ' + smsVars.link).trim();
                    }
                    const parts = text.length <= 160 ? 1 : Math.ceil(text.length / 153);
                    byId('sms-preview').textContent = text;
                    byId('sms-count').textContent = `${text.length} / 160 · ${parts} SMS ${parts === 1 ? 'part' : 'parts'}`
                        + (/[^\x00-\x7F]/.test(text) ? ' · special characters (emoji, curly quotes) make each part shorter (70 characters)' : '');
                    const meter = byId('sms-meter');
                    meter.querySelector('i').style.width = `${Math.min(100, text.length / 160 * 100)}%`;
                    meter.classList.toggle('is-long', parts > 1);
                };

                // ---- Service-specific wording: one service at a time; a message is
                // "Uses default" until Customize (its fields, prefilled with the
                // default, are then sent); "Back to default" clears it.
                const showPreviewOf = (field) => {
                    previewSvc = field.dataset.svc;
                    const current = byId('preview-kind') ? byId('preview-kind').value : '';
                    let wanted = field.dataset.group;
                    if (wanted === 'reminder' && (field.dataset.part === 'intro_no_times' || (field.dataset.part === 'subject' && current === 'reminder_no_times'))) {
                        wanted = 'reminder_no_times';
                    }
                    showKind(wanted);
                };

                const countCustom = (panel) => {
                    const count = panel.querySelectorAll('[data-svc-kind].is-custom').length;
                    const badge = document.querySelector(`[data-svc-count="${panel.dataset.svcPanel}"]`);
                    if (badge) {
                        badge.textContent = count ? String(count) : '';
                    }
                };

                const setCustom = (kind, on) => {
                    kind.classList.toggle('is-custom', on);
                    kind.querySelector('[data-svc-state]').textContent = on ? 'Customized' : 'Uses default';
                    kind.querySelectorAll('.txn-svc-field').forEach((field) => {
                        field.disabled = ! on;
                        if (! on) {
                            field.value = field.dataset.default || '';
                        }
                    });
                    countCustom(kind.closest('[data-svc-panel]'));
                    const form = kind.closest('form');
                    if (form) {
                        form.dispatchEvent(new Event('change', { bubbles: true })); // "Unsaved changes"
                    }
                };

                const remember = (key, value) => { try { sessionStorage.setItem(key, value); } catch (e) {} };
                const recall = (key) => { try { return sessionStorage.getItem(key); } catch (e) { return null; } };

                const pickService = (index) => {
                    document.querySelectorAll('[data-svc-tab]').forEach((tab) => {
                        const on = tab.dataset.svcTab === String(index);
                        tab.classList.toggle('is-active', on);
                        tab.setAttribute('aria-selected', on ? 'true' : 'false');
                    });
                    document.querySelectorAll('[data-svc-panel]').forEach((panel) => panel.classList.toggle('is-active', panel.dataset.svcPanel === String(index)));
                    remember('txn-svc-tab', String(index));
                };

                document.addEventListener('click', (event) => {
                    const target = event.target instanceof Element ? event.target : null;
                    if (! target) {
                        return;
                    }

                    const tab = target.closest('[data-svc-tab]');
                    if (tab) {
                        pickService(tab.dataset.svcTab);
                        return;
                    }

                    const customize = target.closest('[data-svc-customize]');
                    if (customize) {
                        const kind = customize.closest('[data-svc-kind]');
                        setCustom(kind, true);
                        const first = kind.querySelector('.txn-svc-field');
                        if (first) {
                            first.focus();
                            if (first.classList.contains('txn-svc-part')) {
                                showPreviewOf(first);
                            }
                        }
                        return;
                    }

                    const reset = target.closest('[data-svc-default]');
                    if (reset) {
                        setCustom(reset.closest('[data-svc-kind]'), false);
                        update();
                        return;
                    }

                    if (target.closest('#preview-svc-off')) {
                        previewSvc = null;
                        update();
                    }
                });

                document.addEventListener('input', (event) => {
                    const field = event.target;
                    if (! (field instanceof Element)) {
                        return;
                    }
                    if (field.classList.contains('txn-part')) {
                        previewSvc = null;
                        update();
                    } else if (field.classList.contains('txn-svc-part')) {
                        previewSvc = field.dataset.svc;
                        update();
                    } else if (field.id === 'f-sms') {
                        updateSms();
                    }
                });

                document.addEventListener('focusin', (event) => {
                    const field = event.target;
                    if (! (field instanceof Element)) {
                        return;
                    }
                    if (field.classList.contains('txn-svc-part')) {
                        showPreviewOf(field);
                    } else if (field.classList.contains('txn-part') && previewSvc !== null) {
                        previewSvc = null;
                        update();
                    }
                });

                document.addEventListener('change', (event) => {
                    if (event.target instanceof Element && event.target.id === 'preview-kind') {
                        byId('email-preview').srcdoc = previews[event.target.value].html;
                    }
                });

                // The frame's load event doesn't bubble: caught on the way down.
                document.addEventListener('load', (event) => {
                    if (event.target instanceof Element && event.target.id === 'email-preview') {
                        update();
                    }
                }, true);

                document.addEventListener('toggle', (event) => {
                    if (event.target instanceof Element && event.target.id === 'svc-wording') {
                        remember('txn-svc-open', event.target.open ? '1' : '0');
                    }
                }, true);

                // Start, and again after the Vue mount: previews, and the section
                // open on the same service as before Save (per browser tab).
                const start = () => {
                    update();
                    updateSms();

                    const section = byId('svc-wording');
                    if (section) {
                        if (recall('txn-svc-open') === '1') {
                            section.open = true;
                        }
                        const tab = recall('txn-svc-tab');
                        if (tab !== null && document.querySelector(`[data-svc-tab="${tab}"]`)) {
                            pickService(tab);
                        }
                    }
                };

                start();
                window.addEventListener('load', () => setTimeout(start, 0));
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
