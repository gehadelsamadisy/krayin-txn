{{-- Snooze stepper (−/+ through Reminders::SNOOZE_STEPS, 10 min to start). The buttons are handled by the
     popup script on every page (reminders/popup). Data: $id, optional $light (on a coloured band). --}}
<div @class(['rmp-snooze', 'is-light' => $light ?? false]) data-rem-id="{{ $id }}" data-minutes="{{ \Webkul\Admin\Support\Reminders\Reminders::DEFAULT_SNOOZE }}">
    <button type="button" class="rmp-step" data-rem-step="-1" aria-label="Snooze for less time">−</button>
    <span class="rmp-snooze-label" data-rem-label aria-live="polite">10 min</span>
    <button type="button" class="rmp-step" data-rem-step="1" aria-label="Snooze for more time">+</button>
    <button type="button" class="rmp-snooze-go" data-rem-act="snooze">Snooze</button>
</div>
