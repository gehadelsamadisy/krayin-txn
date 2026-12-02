<?php

namespace Webkul\Admin\Support\Contact;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Webkul\Admin\Support\Automation\StaffNotifier;
use Webkul\Contact\Models\Person;

/**
 * A new booking link with freshly picked times, and the customer's older
 * links shut off, so only the newest link works. Used by the 24h reminder
 * (FollowUpService) and by the AI when a customer asks for times
 * (Support\Ai\ReplyBookingEngine).
 *
 * The new link is made first (BookingLinkSender::offerTimes: the lead's
 * service, taken hours skipped, Cal.com guard), then the older ones are
 * expired (CalcomBookingLinkService::expire). A link that is already booked
 * is never touched. Nothing is sent here.
 */
final class LinkRenewer
{
    public function __construct(
        private BookingLinkSender $sender,
        private CalcomBookingLinkService $links,
        private StaffNotifier $staff
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('follow_ups.new_link_each_follow_up', true);
    }

    /**
     * @return array{status: string, reason?: string, url?: string, times?: array, link_id?: int, expired?: array}
     *               status: ok | out_of_area | no_times | failed
     */
    public function renew(Person $person, $lead, string $why): array
    {
        $offer = $this->sender->offerTimes($person, $lead);

        if ($offer['status'] !== 'ok') {
            return $offer;
        }

        $newId = (int) $offer['link_id'];
        $expired = [];

        foreach ($this->olderLinks($person, $lead, $newId) as $old) {
            try {
                $this->links->expire($old, $newId);
                $expired[] = (int) $old->id;
            } catch (Throwable $exception) {
                Log::warning('A replaced booking link could not be shut off.', ['link_id' => $old->id, 'error' => $exception->getMessage()]);
                PipelineEvents::record('automation_failed', 'Old booking link #'.$old->id.' of '.PipelineEvents::name($person).' could not be shut off: '.mb_substr($exception->getMessage(), 0, 200), ['link_id' => $old->id], $lead, $person);
                $this->staff->notify('send_failed', 'Old booking link still open: '.PipelineEvents::name($person),
                    "A new booking link was sent, but the old one (#{$old->id}) could not be shut off in Cal.com, so it may still be bookable.\n\nError: ".mb_substr($exception->getMessage(), 0, 300), $lead, $person);
            }
        }

        // The AI reads replies against the newest link's times.
        DB::table('calcom_booking_links')->where('id', $newId)->update(['ai_offered' => json_encode(array_keys($offer['times'])), 'updated_at' => now()]);

        $timezone = (string) config('slot_finder.timezone');
        PipelineEvents::record('link_renewed', 'New booking link for '.PipelineEvents::name($person)." ({$why}) with ".PipelineEvents::slotsText($offer['times'], $timezone)
            .($expired ? '; old link'.(count($expired) > 1 ? 's' : '').' #'.implode(', #', $expired).' shut off' : ''), [
                'link_id' => $newId, 'url' => $offer['url'], 'times' => $offer['times'], 'expired' => $expired, 'why' => $why,
            ], $lead, $person);

        return $offer + ['expired' => $expired];
    }

    /** The customer's other open links (same lead, or sent from the contact page), not booked. */
    private function olderLinks(Person $person, $lead, int $keepId): array
    {
        return DB::table('calcom_booking_links')
            ->where('person_id', $person->id)
            ->where('id', '!=', $keepId)
            ->whereNull('expired_at')
            ->whereNull('ai_booked_at')
            ->when($lead, fn ($q) => $q->where(fn ($q) => $q->where('lead_id', $lead->id)->orWhereNull('lead_id')))
            ->get()
            ->reject(fn ($link) => self::isBooked($link))
            ->values()
            ->all();
    }

    /** A booking was ever made on this link (open, done or cancelled): its event stays as it is. */
    public static function isBooked(object $link): bool
    {
        return $link->event_type_id && DB::table('activities')
            ->where('type', 'meeting')
            ->where('additional->calcom->event_type_id', (int) $link->event_type_id)
            ->exists();
    }
}
