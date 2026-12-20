{{-- Settings > TXN Settings > Follow-ups (TxnSettingsController). Styles: partials/tc-styles (.tc, scoped). --}}
<x-admin::layouts>
    <x-slot:title>{{ $title }}</x-slot>

    @php
        $hours = [
            'reminder_after_hours' => 'After the booking link was emailed, if the customer hasn\'t booked: a reminder with a new link and fresh times (or the times still open, if that is switched off below).',
            'final_after_hours' => 'After the booking link: a last message with no link, "message us anytime and we\'ll send you new times".',
            'monthly_after_hours' => 'After the booking link: a lead still in Contacted moves to Monthly emails. Nothing is sent then; the monthly email reaches it there. Leads are never marked Lost here.',
            'min_hours_before_slot' => 'The reminder leaves out times sooner than this, so the customer has time to book them.',
        ];
    @endphp

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-4">
        @include('admin::settings.txn.partials.top')

        <form method="POST" action="{{ route('admin.settings.txn.follow_ups.update') }}" class="tc tc-form" id="follow-ups-form">
            @csrf
            @method('PUT')

            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'clock', 'title' => 'What happens after a booking link', 'text' => 'Counted from the moment the link was emailed, while the customer hasn\'t booked.'])
                <div class="tc-body">
                    <div class="tc-steps" aria-hidden="true">
                        <div class="tc-step"><span class="tc-step-dot">0h</span><strong>Link sent</strong><span>booking link email</span></div>
                        <div class="tc-step"><span class="tc-step-dot" data-step="reminder_after_hours"></span><strong>Reminder</strong><span>new link, fresh times</span></div>
                        <div class="tc-step"><span class="tc-step-dot" data-step="final_after_hours"></span><strong>Final message</strong><span>"message us anytime"</span></div>
                        <div class="tc-step is-end"><span class="tc-step-dot" data-step="monthly_after_hours"></span><strong>Monthly emails</strong><span>lead moves stage</span></div>
                    </div>

                    <p class="tc-note">@include('admin::settings.txn.partials.icon', ['name' => 'info', 'size' => 15]) Follow-ups are sent automatically at their times while the Email engine and each step are on (Automation). The reminder brings a new booking link with fresh times and shuts the earlier link off, unless that is switched off below. A customer who asks for times at any point gets a new link and the follow-ups start again.</p>

                    <div class="tc-grid">
                        @foreach ($hours as $name => $help)
                            @php $key = "follow_ups.{$name}"; @endphp
                            <div class="tc-field">
                                <label for="f-{{ $name }}" class="tc-label">{{ $fields[$key][2] }}</label>
                                <div class="tc-unit">
                                    <input id="f-{{ $name }}" type="number" name="{{ $name }}" min="{{ $fields[$key][3]['min'] }}" max="{{ $fields[$key][3]['max'] }}" value="{{ old($name, $values[$key]) }}" class="tc-input" data-hours="{{ $name }}" @disabled(! $canEdit)>
                                    <span>hours</span>
                                </div>
                                <p class="tc-help">{{ $help }}</p>
                                @include('admin::settings.txn.partials.field-meta', ['key' => $key])
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            @php $newLinkOn = old('new_link_each_follow_up', ! empty($values['follow_ups.new_link_each_follow_up']) ? '1' : '0') === '1'; @endphp
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'link', 'title' => 'Fresh times in the reminder', 'text' => 'So a customer is never offered a time that was taken since the first link.'])
                <div class="tc-body">
                    <div class="tc-field" style="flex-direction: row; align-items: flex-start; justify-content: space-between; gap: 14px;">
                        <div style="min-width: 0;">
                            <span class="tc-label">{{ $fields['follow_ups.new_link_each_follow_up'][2] }}</span>
                            <p class="tc-help">On: the reminder picks 3 new times and sends a new booking link; the earlier link is shut off in Cal.com, so it no longer opens. Off: the reminder reuses the times still open (and still free) in the link already sent.</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => 'follow_ups.new_link_each_follow_up'])
                        </div>
                        <input type="hidden" name="new_link_each_follow_up" value="0">
                        <label class="tc-toggle is-plain" style="flex: 0 0 auto;">
                            <input type="checkbox" name="new_link_each_follow_up" value="1" @checked($newLinkOn) @disabled(! $canEdit) aria-label="{{ $fields['follow_ups.new_link_each_follow_up'][2] }}">
                            <span class="tc-toggle-track"></span>
                            <span data-switch-text>{{ $newLinkOn ? 'On' : 'Off' }}</span>
                        </label>
                    </div>
                </div>
            </section>

            @php
                $visitHours = [
                    'visit_reminder_before_hours' => 'How long before the visit the "we\'re coming" reminder goes out.',
                    'visit_reminder_min_lead_hours' => 'Only visits booked more than this long before they start get the reminder (a visit booked for tomorrow already had its confirmation).',
                ];
            @endphp
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'home', 'title' => 'Visit reminder ("we\'re coming")', 'text' => 'A message to the customer before a booked visit. Switched on in Automation (email and text separately), wording on Emails.'])
                <div class="tc-body">
                    <div class="tc-grid">
                        @foreach ($visitHours as $name => $help)
                            @php $key = "follow_ups.{$name}"; @endphp
                            <div class="tc-field">
                                <label for="f-{{ $name }}" class="tc-label">{{ $fields[$key][2] }}</label>
                                <div class="tc-unit">
                                    <input id="f-{{ $name }}" type="number" name="{{ $name }}" min="{{ $fields[$key][3]['min'] }}" max="{{ $fields[$key][3]['max'] }}" value="{{ old($name, $values[$key]) }}" class="tc-input" @disabled(! $canEdit)>
                                    <span>hours</span>
                                </div>
                                <p class="tc-help">{{ $help }}</p>
                                @include('admin::settings.txn.partials.field-meta', ['key' => $key])
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            @php $reviewKey = 'follow_ups.review_request_after_hours'; @endphp
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'sparkle', 'title' => 'Google review email (after the visit)', 'text' => '"Thank you for choosing us, rate us on Google", once per customer, after a worker marks the visit done. Switched on in Automation, Google link on Company & sender, wording on Emails.'])
                <div class="tc-body">
                    <div class="tc-grid">
                        <div class="tc-field">
                            <label for="f-review_request_after_hours" class="tc-label">{{ $fields[$reviewKey][2] }}</label>
                            <div class="tc-unit">
                                <input id="f-review_request_after_hours" type="number" name="review_request_after_hours" min="{{ $fields[$reviewKey][3]['min'] }}" max="{{ $fields[$reviewKey][3]['max'] }}" value="{{ old('review_request_after_hours', $values[$reviewKey]) }}" class="tc-input" @disabled(! $canEdit)>
                                <span>hours</span>
                            </div>
                            <p class="tc-help">0 = right after "Mark done". A worker who presses "Mark not done" before then cancels it.</p>
                            @include('admin::settings.txn.partials.field-meta', ['key' => $reviewKey])
                        </div>
                    </div>
                </div>
            </section>

            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'tag', 'title' => 'Lost reason', 'text' => 'Written on a lead when Krayin closes it as Lost by itself. The follow-ups no longer do that (they move leads to Monthly emails); it is kept for when a customer unsubscribes from the monthly email.'])
                <div class="tc-body">
                    <div class="tc-field">
                        <label for="f-lost_reason" class="tc-label">{{ $fields['follow_ups.lost_reason'][2] }}</label>
                        <input id="f-lost_reason" type="text" name="lost_reason" maxlength="200" value="{{ old('lost_reason', $values['follow_ups.lost_reason']) }}" class="tc-input" @disabled(! $canEdit)>
                        @include('admin::settings.txn.partials.field-meta', ['key' => 'follow_ups.lost_reason'])
                    </div>
                </div>
            </section>

            @php
                $optOutOn = old('opt_out_enabled', ! empty($values['follow_ups.opt_out_enabled']) ? '1' : '0') === '1';
                $optConfirmOn = old('opt_out_confirm', ! empty($values['follow_ups.opt_out_confirm']) ? '1' : '0') === '1';
            @endphp
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'tag', 'title' => 'STOP replies', 'text' => 'When a customer writes STOP (the STOP words on Bulk emails) in the Yelp chat, by text or in an email reply, at any time.'])
                <div class="tc-body">
                    @foreach ([['opt_out_enabled', $optOutOn, 'On: their follow-ups and scheduled messages stop, their email addresses go on Bulk emails > Unsubscribed, and their open leads are marked Lost. A lead with a booked visit is left as it is and staff get a note. The AI does not answer a STOP. Off: a STOP is treated like any other message.'], ['opt_out_confirm', $optConfirmOn, 'On: one message back in the same channel (Yelp chat or text; never by email). Off: nothing is sent back.']] as [$name, $on, $help])
                        <div class="tc-field" style="flex-direction: row; align-items: flex-start; justify-content: space-between; gap: 14px;">
                            <div style="min-width: 0;">
                                <span class="tc-label">{{ $fields["follow_ups.{$name}"][2] }}</span>
                                <p class="tc-help">{{ $help }}</p>
                                @include('admin::settings.txn.partials.field-meta', ['key' => "follow_ups.{$name}"])
                            </div>
                            <input type="hidden" name="{{ $name }}" value="0">
                            <label class="tc-toggle is-plain" style="flex: 0 0 auto;">
                                <input type="checkbox" name="{{ $name }}" value="1" @checked($on) @disabled(! $canEdit) aria-label="{{ $fields["follow_ups.{$name}"][2] }}">
                                <span class="tc-toggle-track"></span>
                                <span data-switch-text>{{ $on ? 'On' : 'Off' }}</span>
                            </label>
                        </div>
                    @endforeach
                    <div class="tc-field">
                        <label for="f-opt_out_lost_reason" class="tc-label">{{ $fields['follow_ups.opt_out_lost_reason'][2] }}</label>
                        <input id="f-opt_out_lost_reason" type="text" name="opt_out_lost_reason" maxlength="200" value="{{ old('opt_out_lost_reason', $values['follow_ups.opt_out_lost_reason']) }}" class="tc-input" @disabled(! $canEdit)>
                        @include('admin::settings.txn.partials.field-meta', ['key' => 'follow_ups.opt_out_lost_reason'])
                    </div>
                    <div class="tc-field">
                        <label for="f-opt_out_confirm_text" class="tc-label">{{ $fields['follow_ups.opt_out_confirm_text'][2] }}</label>
                        <textarea id="f-opt_out_confirm_text" name="opt_out_confirm_text" rows="3" maxlength="1000" class="tc-input" @disabled(! $canEdit)>{{ old('opt_out_confirm_text', $values['follow_ups.opt_out_confirm_text']) }}</textarea>
                        <p class="tc-help">Placeholders: {first_name} {company} {signature}.</p>
                        @include('admin::settings.txn.partials.field-meta', ['key' => 'follow_ups.opt_out_confirm_text'])
                    </div>
                </div>
            </section>

            @include('admin::settings.txn.partials.savebar')
        </form>

        @include('admin::settings.txn.partials.log')
    </div>

    @pushOnce('scripts')
        <script>
            (() => {
                // Started after Krayin's Vue has re-rendered the page on "load" (elements found earlier are replaced).
                const start = () => {
                const form = document.getElementById('follow-ups-form');
                const update = () => form.querySelectorAll('[data-step]').forEach((dot) => {
                    const hours = form.querySelector(`[data-hours="${dot.dataset.step}"]`)?.value || '?';
                    dot.textContent = hours >= 48 && hours % 24 === 0 ? `${hours / 24}d` : `${hours}h`;
                });

                form.addEventListener('input', update);
                update();
                };

                if (document.readyState === 'complete') { setTimeout(start, 0); } else { window.addEventListener('load', () => setTimeout(start, 0)); }
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
