{{-- Settings > TXN Settings > Bulk emails (TxnSettingsController; Support\BulkEmail). Styles: partials/tc-styles (.tc, scoped).
     Inputs are named after the last part of the key (bulk_mail.per_minute -> per_minute). --}}
<x-admin::layouts>
    <x-slot:title>{{ $title }}</x-slot>

    @php
        $k = fn (string $name) => "bulk_mail.{$name}";
        $val = fn (string $name) => old($name, $values["bulk_mail.{$name}"] ?? null);
        $enabled = old('enabled', ! empty($values['bulk_mail.enabled']) ? '1' : '0') === '1';
    @endphp

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-4">
        @include('admin::settings.txn.partials.top')

        @if ($problems)
            <div class="tc tc-alert" role="status">
                @include('admin::settings.txn.partials.icon', ['name' => 'alert'])
                <div>
                    <strong>Bulk emails can't be sent yet</strong>
                    @foreach ($problems as $problem)
                        <div>{{ $problem }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        <form method="POST" action="{{ route('admin.settings.txn.bulk_emails.update') }}" class="tc tc-form">
            @csrf
            @method('PUT')

            {{-- On / off --}}
            <section class="tc-card {{ $enabled ? 'tc-state-ready' : 'is-plain' }}">
                @include('admin::settings.txn.partials.card-head', [
                    'icon' => 'mail',
                    'title' => 'Bulk email',
                    'text' => 'One template to a whole list: the leads in Monthly Emails, or emails imported from an event. Lists, templates and sends are on Leads > Bulk emails.',
                    'aside' => (bouncer()->hasPermission('bulk_emails') ? '<a href="'.e(route('admin.leads.bulk_emails')).'" class="tc-btn">Open Bulk emails</a> ' : '').'<span class="tc-status '.($enabled ? 'is-on">On' : 'is-off">Off').'</span>',
                ])
                <div class="tc-body">
                    <div class="tc-field" style="flex-direction: row; align-items: flex-start; justify-content: space-between; gap: 14px;">
                        <div style="min-width: 0;">
                            <span class="tc-label">Bulk email on</span>
                            <p class="tc-help">Off: nothing is sent, not by hand and not the automatic monthly email; a running send pauses. The email guard (Safety) still decides who can receive anything: while it is on, only the allowed test addresses get bulk emails, the rest show as skipped.</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('enabled')])
                        </div>
                        <input type="hidden" name="enabled" value="0">
                        <label class="tc-toggle" style="flex: 0 0 auto;">
                            <input type="checkbox" name="enabled" value="1" @checked($enabled) @disabled(! $canEdit) aria-label="Bulk email on">
                            <span class="tc-toggle-track"></span>
                            <span data-switch-text>{{ $enabled ? 'On' : 'Off' }}</span>
                        </label>
                    </div>
                </div>
            </section>

            {{-- Mail service and sender --}}
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'key', 'title' => 'Mail service and sender', 'text' => 'Bulk email can use a different mail service from the booking emails, so you can move it later (Amazon SES, Mailgun, Brevo SMTP …) without touching anything else.'])
                <div class="tc-body">
                    <div class="tc-field">
                        <label for="f-mailer" class="tc-label">{{ $fields[$k('mailer')][2] }}</label>
                        <select id="f-mailer" name="mailer" class="tc-input" @disabled(! $canEdit)>
                            @foreach ($mailerChoices as $value => $label)
                                <option value="{{ $value }}" @selected($val('mailer') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <p class="tc-help">"Same as the booking emails" follows Connections &gt; Email sending (Microsoft 365 now). Another service shows here once its keys are in Krayin's .env (MAIL_MAILER settings).</p>
                        @include('admin::settings.txn.partials.field-meta', ['key' => $k('mailer')])
                    </div>
                    <div class="tc-grid">
                        <div class="tc-field">
                            <label for="f-from_address" class="tc-label">Sender address</label>
                            <input id="f-from_address" type="email" name="from_address" value="{{ $val('from_address') }}" placeholder="{{ $mainSender }}" class="tc-input" @disabled(! $canEdit)>
                            <p class="tc-help">Empty = {{ $mainSender ?: 'the booking emails\' sender' }}. Replies (and STOP replies) come back to this mailbox; Krayin reads them only if it is on Mailboxes.</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('from_address')])
                        </div>
                        <div class="tc-field">
                            <label for="f-from_name" class="tc-label">Sender name</label>
                            <input id="f-from_name" type="text" name="from_name" maxlength="100" value="{{ $val('from_name') }}" placeholder="{{ $mainSenderName }}" class="tc-input" @disabled(! $canEdit)>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('from_name')])
                        </div>
                    </div>
                </div>
            </section>

            {{-- Pace --}}
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'clock', 'title' => 'How fast', 'text' => 'One email per person, sent a batch a minute by the queue worker. Microsoft 365 allows about 30 emails a minute and 10,000 recipients a day per mailbox, shared with the booking emails.'])
                <div class="tc-body">
                    <div class="tc-grid">
                        @foreach (['per_minute' => 'emails a minute', 'daily_cap' => 'a day'] as $name => $unit)
                            <div class="tc-field">
                                <label for="f-{{ $name }}" class="tc-label">{{ $fields[$k($name)][2] }}</label>
                                <div class="tc-unit">
                                    <input id="f-{{ $name }}" type="number" name="{{ $name }}" min="{{ $fields[$k($name)][3]['min'] }}" max="{{ $fields[$k($name)][3]['max'] }}" value="{{ $val($name) }}" class="tc-input" @disabled(! $canEdit)>
                                    <span>{{ $unit }}</span>
                                </div>
                                @include('admin::settings.txn.partials.field-meta', ['key' => $k($name)])
                            </div>
                        @endforeach
                    </div>
                    <p class="tc-note">@include('admin::settings.txn.partials.icon', ['name' => 'info', 'size' => 15]) Over the daily limit a send waits and goes on the next morning.</p>
                </div>
            </section>

            {{-- Footer, address, unsubscribe --}}
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'shield', 'title' => 'Footer, postal address and unsubscribe', 'text' => 'Added under every bulk email. The law (CAN-SPAM) asks for a working unsubscribe and your postal address; Krayin refuses to send while the address is empty.'])
                <div class="tc-body">
                    <div class="tc-field">
                        <label for="f-postal_address" class="tc-label">{{ $fields[$k('postal_address')][2] }}</label>
                        <textarea id="f-postal_address" name="postal_address" rows="2" maxlength="300" class="tc-input" placeholder="Company name, street, city, state ZIP" @disabled(! $canEdit)>{{ $val('postal_address') }}</textarea>
                        @include('admin::settings.txn.partials.field-meta', ['key' => $k('postal_address')])
                    </div>
                    <div class="tc-field">
                        <label for="f-footer" class="tc-label">{{ $fields[$k('footer')][2] }}</label>
                        <textarea id="f-footer" name="footer" rows="3" maxlength="1000" class="tc-input" @disabled(! $canEdit)>{{ $val('footer') }}</textarea>
                        <p class="tc-help">Placeholders: {company} {rep_name} {office_phone}. <strong>{unsubscribe}</strong> becomes the link (added at the end if missing).</p>
                        @include('admin::settings.txn.partials.field-meta', ['key' => $k('footer')])
                    </div>
                    <div class="tc-grid">
                        <div class="tc-field">
                            <label for="f-unsubscribe_label" class="tc-label">{{ $fields[$k('unsubscribe_label')][2] }}</label>
                            <input id="f-unsubscribe_label" type="text" name="unsubscribe_label" maxlength="60" value="{{ $val('unsubscribe_label') }}" class="tc-input" @disabled(! $canEdit)>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('unsubscribe_label')])
                        </div>
                        <div class="tc-field">
                            <label for="f-public_url" class="tc-label">{{ $fields[$k('public_url')][2] }}</label>
                            <input id="f-public_url" type="url" name="public_url" value="{{ $val('public_url') }}" placeholder="{{ $appUrl }}" class="tc-input" @disabled(! $canEdit)>
                            <p class="tc-help">The link must open from anywhere, so use the public https address (through Cloudflare, e.g. https://txnhome.epro.co). Required: bulk sending is refused until it is set (test emails still go). If that address asks for a Cloudflare login, add a Bypass rule for /txn/unsubscribe/*.</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('public_url')])
                        </div>
                    </div>
                    @foreach (['page_title' => false, 'page_text' => true, 'page_done' => true, 'page_cancelled' => true] as $name => $long)
                        <div class="tc-field">
                            <label for="f-{{ $name }}" class="tc-label">{{ $fields[$k($name)][2] }}</label>
                            @if ($long)
                                <textarea id="f-{{ $name }}" name="{{ $name }}" rows="2" maxlength="1000" class="tc-input" @disabled(! $canEdit)>{{ $val($name) }}</textarea>
                            @else
                                <input id="f-{{ $name }}" type="text" name="{{ $name }}" maxlength="150" value="{{ $val($name) }}" class="tc-input" @disabled(! $canEdit)>
                            @endif
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k($name)])
                        </div>
                    @endforeach
                    <p class="tc-help">Placeholder on the page: {company}. Unsubscribing also marks the person's Monthly Emails leads Lost (reason: Follow-ups &gt; Lost reason).</p>
                </div>
            </section>

            {{-- STOP replies --}}
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'message', 'title' => 'STOP replies', 'text' => 'A customer can also reply STOP (or another word below) to a bulk email. Same result as the Unsubscribe link, and the reply gets no AI answer.'])
                <div class="tc-body">
                    @unless ($intakeOn)
                        <p class="tc-note">@include('admin::settings.txn.partials.icon', ['name' => 'alert', 'size' => 15]) Email replies are off (Automation), so STOP replies are not read yet. The Unsubscribe link always works.</p>
                    @endunless
                    <div class="tc-grid">
                        <div class="tc-field">
                            <label for="f-stop_words" class="tc-label">{{ $fields[$k('stop_words')][2] }}</label>
                            <textarea id="f-stop_words" name="stop_words" rows="5" maxlength="1000" class="tc-input" @disabled(! $canEdit)>{{ $val('stop_words') }}</textarea>
                            <p class="tc-help">Any case. A reply with "don't" or "not" in it never counts.</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('stop_words')])
                        </div>
                        <div class="tc-field">
                            <label for="f-stop_max_words" class="tc-label">{{ $fields[$k('stop_max_words')][2] }}</label>
                            <div class="tc-unit">
                                <input id="f-stop_max_words" type="number" name="stop_max_words" min="1" max="20" value="{{ $val('stop_max_words') }}" class="tc-input" @disabled(! $canEdit)>
                                <span>words</span>
                            </div>
                            <p class="tc-help">Longer replies are read by a person (or the AI), not as STOP.</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('stop_max_words')])
                        </div>
                    </div>
                </div>
            </section>

            {{-- Monthly email --}}
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', [
                    'icon' => 'calendar',
                    'title' => 'Monthly email',
                    'text' => 'To every lead in Monthly Emails. Manual: staff press "Send monthly email" on Leads > Bulk emails. Automatic: switch "Monthly email (automatic)" on in Automation, and it goes out on this day and time.',
                    'aside' => '<span class="tc-status '.($autoOn ? 'is-on">Automatic' : 'is-off">Manual').'</span>',
                ])
                <div class="tc-body">
                    <div class="tc-field">
                        <label for="f-monthly_template_id" class="tc-label">{{ $fields[$k('monthly_template_id')][2] }}</label>
                        <select id="f-monthly_template_id" name="monthly_template_id" class="tc-input" @disabled(! $canEdit)>
                            <option value="">The first template</option>
                            @foreach ($templates as $template)
                                <option value="{{ $template->id }}" @selected((string) $val('monthly_template_id') === (string) $template->id)>{{ $template->name }}</option>
                            @endforeach
                        </select>
                        @include('admin::settings.txn.partials.field-meta', ['key' => $k('monthly_template_id')])
                    </div>
                    <div class="tc-grid">
                        <div class="tc-field">
                            <label for="f-monthly_day" class="tc-label">{{ $fields[$k('monthly_day')][2] }}</label>
                            <input id="f-monthly_day" type="number" name="monthly_day" min="1" max="31" value="{{ $val('monthly_day') }}" class="tc-input" @disabled(! $canEdit)>
                            <p class="tc-help">29–31: the last day in shorter months.</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('monthly_day')])
                        </div>
                        <div class="tc-field">
                            <label for="f-monthly_time" class="tc-label">{{ $fields[$k('monthly_time')][2] }}</label>
                            <input id="f-monthly_time" type="time" name="monthly_time" value="{{ $val('monthly_time') }}" class="tc-input" @disabled(! $canEdit)>
                            <p class="tc-help">{{ \Webkul\Admin\Support\Contact\TxnSettings::timezoneLabel() }}. Automatic only; needs the scheduler (KRAYIN_SCHEDULER=true).</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $k('monthly_time')])
                        </div>
                    </div>
                    <div class="tc-field">
                        <label for="f-monthly_yelp_channel" class="tc-label">{{ $fields[$k('monthly_yelp_channel')][2] }}</label>
                        <select id="f-monthly_yelp_channel" name="monthly_yelp_channel" class="tc-input" @disabled(! $canEdit)>
                            @foreach ($fields[$k('monthly_yelp_channel')][3]['choices'] as $choice => $choiceLabel)
                                <option value="{{ $choice }}" @selected((string) $val('monthly_yelp_channel') === (string) $choice)>{{ $choiceLabel }}</option>
                            @endforeach
                        </select>
                        <p class="tc-help">Leads that came from Yelp and are in Monthly Emails (they never booked). Their email address is Yelp's relay. In the Yelp chat: plain text (the subject, the text, the button's link, then the line below), through the reply Zap; the Yelp replies switch and the Yelp reply guard apply, and no email is sent. A STOP in the chat stops everything. Angi and other leads always get the email.</p>
                        @include('admin::settings.txn.partials.field-meta', ['key' => $k('monthly_yelp_channel')])
                    </div>
                    <div class="tc-field">
                        <label for="f-monthly_yelp_footer" class="tc-label">{{ $fields[$k('monthly_yelp_footer')][2] }}</label>
                        <textarea id="f-monthly_yelp_footer" name="monthly_yelp_footer" rows="2" maxlength="300" class="tc-input" @disabled(! $canEdit)>{{ $val('monthly_yelp_footer') }}</textarea>
                        <p class="tc-help">Ends the Yelp chat message (instead of the email's footer and unsubscribe link). {company} works here.</p>
                        @include('admin::settings.txn.partials.field-meta', ['key' => $k('monthly_yelp_footer')])
                    </div>
                </div>
            </section>

            @include('admin::settings.txn.partials.savebar')
        </form>

        @include('admin::settings.txn.partials.log')
    </div>
</x-admin::layouts>
