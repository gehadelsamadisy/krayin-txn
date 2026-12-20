# Shared Krayin Persons columns

This customization adds a **Fields (all admins)** selector to the Persons
list. Choices are stored in Krayin's `core_config` table and apply to every
admin. It includes the standard Person fields (including Job Title and Sales
Owner) and all user-defined Person attributes, such as Address, City,
State/Province, and Postal Code. By default, ID, Name, Emails, and Contact
Numbers are shown; other fields can be enabled from the selector.

The **Contacts > Workers** page lets admins register, view, and edit a worker
roster without creating Krayin login accounts. Worker records include name,
phone, email, notes, active status, a geocoded start/end address, weekly hours,
priority, services, a daily visit cap, calendar color, and multiple time-off
entries. **Settings > TXN Settings > Working hours & holidays** sets the shared default work hours
and company-wide holidays. The booking slot finder uses active workers,
addresses, hours, priority, time off, holidays, and visit caps when looking for appointment times. The booking-link form can
filter suggestions by a worker service. Geocoding uses the existing
`GEOCODIO_API_KEY`.

**Schedule** on each worker row opens that worker's week as a calendar
(`contacts/workers/{id}/schedule?date=YYYY-MM-DD`; the Monday–Sunday week
containing that date, default this week in the slot finder's time zone).
Booked visits are blocks in the worker's calendar colour (customer, time,
address; click opens the activity); done visits are faded and cancelled ones
crossed out. Hours outside the worker's work hours are hatched, holidays and
time off are hatched amber, and the 9/11/1/3/5 times still open from now on
are shown as a light tint. Previous/Today/next week, **Jump to date** and a
worker switcher move around. Anyone who can see the Workers list can open it.
Workers with edit permission can use **Book worker** to schedule either an
internal work visit or another personal booking with a title and time, without
attaching a customer. Both reserve the worker's time, reject overlaps and time
off, appear separately from customer visits, and can be marked done from the
activity page. Work visits require a location and appear on the worker's route
map; other bookings do not become route stops.
The schedule stylesheet is included in the admin layout's document head so it
survives Krayin's Vue app mount; its rules are scoped to the worker schedule.

**Routes** (Workers list, a worker's schedule, or "Route ›" on a schedule
day; `contacts/workers/routes?date=YYYY-MM-DD&worker=ID`) shows one day's
route for every active worker, or for one worker, on a map with the stops
listed beside it. It is the Krayin version of `TXN/Routing/routes.py`
(`Support\Contact\WorkerRouteService`): the worker's start address, their
visits in booked-time order (never reordered), then back to the start.
Cancelled visits are left out; done ones are shown faded; visits without an
address are listed under "Not on the map". A visit with an address but no
coordinates is geocoded once and the coordinates are saved on the activity.
Road lines, drive minutes and miles come from one OSRM request per route
(cached 30 days), with the rush-hour factors from `config/slot_finder.php`
`routing`. Each stop shows the drive to it; "Leave by" is when the worker must
set off for the first visit, and a stop is marked late when the drive from the
previous visit can't make its booked time. If OSRM can't be reached, the page
says so and uses straight lines and the slot finder's estimate. The map is
Leaflet with OpenStreetMap tiles (no WebGL needed). Set `OSRM_URL` to use your
own OSRM server instead of the public test server.

Activities whose end time is missing or not after the start are treated as
one-hour visits on the schedule and route pages (an edited start date can
leave the old end behind).

Scheduled activities can be assigned to one or more active workers from the
activity create dialog or edit page. Assignments are shown in the Activities
calendar and list and are checked for worker schedule overlaps when saved.
Each time in a new Cal.com booking link has its own worker (Suggest times
fills them in; a typed time needs one chosen). Krayin saves which worker goes
with which time (`calcom_booking_links`, migration
`2026_11_04_000100_create_calcom_booking_links_table`), and when the booking
syncs, the worker of the booked time is attached to the activity; a
reschedule to another worker's time moves it to that worker, unless staff
changed the worker in Krayin. Links made before this name their single worker
in the event type slug, which still works. Previously created Cal.com bookings and
other unassigned activities can be assigned from the activity edit page.

The lead detail sidebar also handles missing person email and contact-number
lists without failing the page.

The admin logo can be set from **Settings > Configuration > General >
Admin Logo**. The shared header, mobile navigation, and sign-in/reset-password
screens use the same configured image; a custom PNG favicon is also supported.
For this Docker setup, copy customized package files into
`/var/www/laravel-crm` and run `php artisan optimize:clear` in the container.

The patch mirrors the relevant files from the running Krayin installation.
Apply the files under `packages\Webkul\Admin\src` to the same paths in
`/var/www/laravel-crm`, including the new
`Support\Contact\PersonGridColumnPreferences.php` helper. A local Docker image
snapshot was created before the original customization as
`txn/krayin-backup:before-person-columns`; the current version is saved as
`txn/krayin-backup:person-fields-selectable`. The running `krayin-container`
has no bind mount to this workspace, so restarting it does not deploy workspace
changes. After copying changed files into the container, run
`php artisan optimize:clear` from `/var/www/laravel-crm`; alternatively, build
and run an image that includes or mounts these customizations.

## Automation engines and the event log

Pipeline: lead arrives (TXNHome webhook) → lead check → booking link →
customer books → booking in Krayin → follow-ups. The first two are
automatic; the rest can be automated with **engines**, all **off** as shipped
(`config/automation.php`), switched in **Settings > TXN Settings >
Automation** (permission `settings.txn.automation`):

| Engine | What it does when on |
| --- | --- |
| Master switch | Off = no engine does anything (staff buttons still work) |
| Email engine | A **new** lead that passes the check (optionally also a Needs Review lead that gets fixed), in a chosen flow (default Standard), gets its booking link automatically: best times suggested, Cal.com link created, email, lead → Contacted, follow-ups scheduled. Never twice for a lead. Reminder / final message / move to Monthly emails each on or off. Cancellation email when a customer cancels a booked visit (once, no follow-ups after it) |
| SMS engine | Texts the automatic booking link, the reminder, the final follow-up and the cancellation notice (requirements A7/A8: same channels as the first message; all on by default, only while the engine is on). Templates on Emails |
| Staff notifications | Plain email to listed staff: lead needs review, out of area, no times found, automatic send failed/blocked, booking cancelled, lead marked Lost, a lead to review (customer reply on Human Review Needed; ticked by default since 2026-12-02), booking conflict |
| Cal.com webhook (own switch) | `POST /txn/calcom-webhook`: bookings, reschedules and cancellations saved at once |
| Monthly email (automatic) | Sends the monthly bulk email to every lead in Monthly Emails by itself on the day and time on Settings > Bulk emails, once a month (scheduler). Off = manual: staff press "Send monthly email" on Leads > Bulk emails. See "Bulk emails" below |

**Follow-up schedule** (`txn_scheduled_messages`, `Support\Automation\MessageScheduler`):
when a booking link is emailed with the Email engine on, each follow-up step
that is on becomes an entry with its exact time (link time + the hours on
Settings > Follow-ups): reminder, final message, move to Monthly emails. Each pending entry
has a delayed job (`Jobs\SendScheduledMessage`, Laravel database queue,
queue `txn-schedule`) that the always-running `krayin-queue` worker fires at
that time. The entry is the truth: a job whose entry is no longer pending, or
whose time changed, does nothing; a claim (pending → sending) makes sure an
entry is never sent twice. Before sending it checks again: follow-ups still
open, lead still in Contacted, step not done, not booked in Cal.com (if
Cal.com can't be asked, it retries 15 minutes later), step still on.

Entries are **cancelled** (with the reason, in the event log) when the
customer books (webhook or Sync), the lead leaves Contacted (any stage move)
or is deleted, a newer link is sent, or the step / engine is switched off;
switching it back on schedules the steps still ahead; new hours re-time the
pending ones. **Scheduled Follow Ups** (sidebar item, permission
`scheduled_follow_ups`; the page needs `leads.scheduled`, actions
`leads.scheduled.edit`; also the "Scheduled" tab on the Leads page) and a
Scheduled card on each lead: see the entries, **Cancel**, **Send now**,
**Change time**.
**Leads > Waiting for booking** (permission `leads.waiting`): every lead in
Contacted with when and how the link went out, the times offered, the
follow-up state and the next scheduled step; filters (sent today / 7 days /
over 3 days, planned or not), New link, Send next now, Stop follow-ups.
`php artisan txn:schedule-repair` re-queues a job for every pending entry
(deploy.sh runs it after migrating). `txn:follow-ups` still sends, by hand,
follow-ups that are not on the schedule (sent before it, or with the engine off).

The Safety guards apply to everything: `BookingLinkGuard` (Cal.com guard)
is checked inside `CalcomBookingLinkService::createBookingLink`, so no path
can get around it. Staff edits never send a link by themselves.

Code: `Support\Automation\{Automation, EmailEngine, StaffNotifier}`,
`Support\Contact\BookingLinkSender` (shared by the booking-link page and
automation: `createLink`, `deliver`, `sendAutomatic`), events
`txn.lead.checked` (LeadTriageService::check) and `txn.booking.changed`
(CalcomBookingSyncService::upsert), `Http\Controllers\Contact\CalcomWebhookController`.

**Turning it on (when you decide):**

1. Schedule: nothing to set up. The `krayin-queue` worker (always running)
   listens on `database` / `txn-schedule`; check with
   `docker exec krayin-queue ps aux | grep queue:work`.
2. Cal.com webhook: Krayin must be reachable from the internet over HTTPS.
   In Cal.com: Settings > Developer > Webhooks > New: Subscriber URL
   `https://<krayin>/txn/calcom-webhook`, events Booking Created / Rescheduled /
   Cancelled, a long random secret. Type the same secret on the Automation
   screen and switch the webhook on. A request without the right
   `X-Cal-Signature-256` (HMAC-SHA256 of the body) gets 401; with the webhook
   off, 404. The booking is re-read from the Cal.com API by uid and saved with
   the same `upsert` as the Sync button (which stays as the backup).
3. Engines: switch the master switch and each engine on, on the Automation screen.

**Event log** (`txn_events`, `Support\Contact\PipelineEvents`): every step,
by staff or automation, one readable line with who did it (staff name,
"Automation", "TXNHome webhook", "Cal.com webhook", "Scheduler", "Command"):
leads imported (counts) and checked (summary + one line per lead), times
suggested, link created (times and workers), link sent (email/SMS outcome),
not sent / blocked / failed (with the reason), reminder, final email, fresh
link, follow-ups stopped, marked Lost, booking received / rescheduled /
cancelled (time and worker), syncs, engine switched, staff notified.
Shown at **Leads > Event log** (button on the leads list; permission
`leads.event_log`): totals for the dates, filters, timeline, CSV export; and
in an **Events** card on each lead and contact. Kept forever.

Check: `tests/automation-check.php` (run by `scripts/test-on-copy.sh`).

## Yelp messages (receiving and replying)

A Zap (trigger **Yelp > New Message**, action **Webhooks by Zapier > POST**)
sends every Yelp chat message, the customer's and ours, to
`POST /txn/yelp-message` (`YelpMessageController`, header `X-TXN-Token`),
as JSON: `lead_id, event_id, user_type, user, text, time, attachment_url,
attachment_text`.

- **Where it's saved:** table `yelp_message` in the lead database, next to
  `lead` (`docs/sql/yelp_message.sql`). Krayin writes there with its own login
  `krayin_msg` (SELECT/INSERT/UPDATE on that table only, connection `msg_db`).
  `krayin_ro` stays read-only on `lead`.
- **Rules:**
  - Switch off: 404. Wrong token: 401.
  - No lead id / event id, or neither text nor attachment: 422.
  - The same `event_id` again is kept once ("duplicate").
  - Database unreachable or no login: 503, so the Zap run errors and can be resent.
- **Matching:** a message belongs to the Krayin lead whose title has
  `[TXN-YELP-<lead_id>]`. Messages for leads not in Krayin are kept and
  listed as "No lead in Krayin".
- **Where it shows:**
  - **Yelp messages** in the sidebar and **Leads > Yelp messages** (permission `yelp_messages`): conversation list (All / Unread / No lead in Krayin, search) and the chosen chat. Customer on the left, us on the right, photos inline.
  - A **Yelp messages** card on the lead.
  - A **Yelp messages** button with an unread badge on the leads list.
  - Opening a chat marks it read.
  - **Reply in Yelp** opens the lead's `reply_url` from the lead database.
  - **Starting a chat** (also before any message): **New chat** on Leads >
    Yelp messages searches the Yelp leads in Krayin by contact or lead title;
    a **Yelp chat** button on a Yelp lead's page and on its contact's page
    (one per Yelp lead) opens `?chat=<Yelp lead id>`.
- **Replying from Krayin** (`YelpReplySender`, permission `yelp_messages.reply`):
  - A reply box under the chat (Leads > Yelp messages and the lead card) posts
    to `POST admin/leads/yelp-messages/{chat}/reply`.
  - Krayin can't write in Yelp (Yelp's API is for approved partners), so the
    reply goes to a second Zap: **Webhooks by Zapier > Catch Hook** -> **Yelp
    Leads** send-message action. Krayin posts JSON `lead_id, text, request_id,
    sent_by, sent_at`.
  - Order: switch -> **Yelp reply guard** (Safety; only the Yelp lead IDs in
    "Allowed test Yelp chats"; on unless `TXN_GUARD_YELP=false`) -> reply Zap
    address -> saved in `yelp_message` as ours (event id `krayin-<uuid>`,
    `raw_payload.source = krayin`) -> posted to the hook.
  - Status under the bubble: Sending… / Sent to Zapier · waiting for Yelp /
    ✓ Seen in Yelp / Not sent: <error>. After 30 minutes without Yelp's copy:
    "not seen in Yelp yet: check the reply Zap's history".
  - When the New Message Zap brings our reply back (same chat, same text,
    spacing ignored, within 3 days), the saved row takes Yelp's event id and is
    marked confirmed: the webhook answers "matched" and the chat shows it once.
  - Event log: "Yelp reply sent from Krayin" (with who), "Yelp reply not
    sent", "Yelp reply blocked by the guard".
  - Settings: Automation > Yelp messages (switch "Send replies typed in Krayin
    to Yelp", ships off; reply Zap address, secret); Safety > **Yelp replies**
    (guard, allowed test chats). `.env`: `YELP_REPLY_HOOK`,
    `YELP_TEST_LEAD_IDS`, `TXN_GUARD_YELP`.
- **Event log:** "Yelp message received" / "Yelp message sent by us".
- **Settings:**
  - Settings > TXN Settings > Automation > **Yelp messages** (switch, ships off; token; the webhook address to copy)
  - Connections > **Yelp messages database** (login, password, Test)
  - `.env`: `MSG_DB_USERNAME`, `MSG_DB_PASSWORD`, `YELP_MESSAGES_TOKEN`

Check: `tests/yelp-message-check.php` (run by `scripts/test-on-copy.sh`).

## Bulk emails (monthly email and event lists)

**Leads > Bulk emails** (sidebar "Bulk emails"; `BulkEmailsController`,
`Support\BulkEmail\*`) sends one template to a whole list, one email per
person (never Bcc), slowly. Since 2026-12-03.

- **Lists** (`txn_bulk_lists`): the built-in **Monthly Emails leads** list
  (`source = stage`, read live: every lead now in a stage with the
  `monthly-emails` role whose contact has a real email; `@test.invalid` and
  `pending-` placeholders are skipped), and **imported lists** (`source =
  import`, `txn_bulk_list_members`): emails collected at in-person events,
  pasted or uploaded as CSV/TXT (one per line; `email`, `email, name`,
  `name, email`, `Name <email>`; a header row with an "Email" column and
  "First name" / "Name" is understood). Imported people are **only a
  mailing list**: never contacts or leads, no lead automation.
- **Templates** (`txn_bulk_templates`): subject, text (`**bold**`,
  `{first_name}` ("there" when unknown) `{company}` `{rep_name}` `{rep_cell}`
  `{office_phone}`), optional button (label + link). Live preview; "Send test"
  (the email guard applies). Every email gets the footer (Settings), the
  **Unsubscribe** link, "reply STOP" and the **postal address**.
- **Sends** (`txn_bulk_sends`, `txn_bulk_send_items`): pick list + template →
  confirm page (how many get it, who is skipped, preview) → Send. One item
  per address (unique per send). Unsubscribed addresses are `skipped` up front.
  The `krayin-queue` worker sends a batch a minute (`Jobs\SendBulkEmails`,
  database queue `default`, behind `txn-schedule`): at most
  `bulk_mail.per_minute` (default 15) and `bulk_mail.daily_cap` (default
  2,000 a company day, over all sends; then it goes on the next morning).
  Each send has a `job_token`: only the job carrying it works, so Resume /
  `txn:bulk-repair` (run by deploy.sh) never make a send go twice as fast.
  Email guard on → only allowed test addresses get it; others are
  `skipped (guard)`. Bulk email switched off mid-send → `paused`; **Resume**
  goes on. **Stop** skips everyone still waiting. A mail service error stops
  the batch and retries a minute later. Copies are not kept in Mail > Sent;
  for the monthly email each lead that got it gets a note.
- **Mail service** (`bulk_mail.mailer`): "default" = the booking emails'
  mailer (Microsoft 365 now). Any mailer in `config/mail.php` can be chosen
  (smtp, ses, mailgun, postmark once their keys are in .env), so the
  provider can change without touching the booking emails. Sender: empty =
  the booking emails' sender (the main mailbox; replies come back there).
- **Monthly email**: template `bulk_mail.monthly_template_id` (empty = the
  first) to the Monthly Emails leads list. **Manual** by default: "Send
  monthly email…" (confirm page) on Leads > Bulk emails, or
  `php artisan txn:bulk-monthly [--force]`. **Automatic** when Automation >
  "Monthly email (automatic)" (`automation.bulk.enabled`, needs the master
  switch) is on: the scheduler (`KRAYIN_SCHEDULER=true`) starts it on
  `bulk_mail.monthly_day` at `bulk_mail.monthly_time` (company time zone;
  29–31 = last day of shorter months), once per calendar month; a manual
  monthly send that month counts.
- **Unsubscribe** (`txn_email_suppressions`, `Support\BulkEmail\Unsubscribes`):
  public page `GET/POST /txn/unsubscribe/{token}` ("api" group, no login).
  The token is the address + an HMAC with APP_KEY (not tied to the host, so
  it works on the office and public address); the link uses
  `bulk_mail.public_url`, which must be an https address: bulk sending is
  refused until it is set, so the office address never reaches a customer
  (test emails fall back to APP_URL). The page asks "Are you sure you want to
  unsubscribe?" with **Yes, unsubscribe** / **Cancel** (opening the link changes
  nothing, so mail scanners can't unsubscribe anyone); Yes shows
  `bulk_mail.page_done`, Cancel `bulk_mail.page_cancelled`. POST without
  `answer=cancel` also takes the one-click
  unsubscribe of Gmail/Outlook (`List-Unsubscribe` + `List-Unsubscribe-Post`
  headers). If the public address sits behind Cloudflare Access, add a Bypass
  rule for `/txn/unsubscribe/*`. A **STOP reply** works too: `EmailReplyImporter` (Email replies
  on) checks each new reply before the AI: short (≤ `bulk_mail.stop_max_words`,
  default 6 words), contains a stop word (`bulk_mail.stop_words`), no
  "don't"/"not", and the address got a bulk email or has a Monthly Emails
  lead → unsubscribed, no AI answer. An email whose whole subject is a stop
  word ("Unsubscribe") counts the same, whatever the body. Unsubscribing (link or STOP) marks the
  person's **Monthly Emails leads Lost** (`LeadStageService::unsubscribed`,
  reason `follow_ups.lost_reason`, note on the lead): the only automatic
  Lost. Staff can block addresses (leads untouched) or remove one on
  **Unsubscribed**. Events: `bulk_send_started`, `bulk_send_finished`,
  `bulk_send_stopped`, `bulk_unsubscribed`, `marked_lost` (Event log group
  "Bulk emails").
- **Settings > TXN Settings > Bulk emails** (`settings.txn.bulk_emails`):
  on/off (off by default), mail service, sender, pace, public address,
  postal address (sending is refused while empty: CAN-SPAM), footer,
  unsubscribe page wording, STOP words, monthly template / day / time.
- **Permissions**: `bulk_emails` (see), `bulk_emails.send` (send, stop,
  resume, test, monthly), `bulk_emails.edit` (lists, templates, unsubscribed).
- Check: `tests/bulk-email-check.php` (array mailer, rolled back).

## Find & export (Leads > Find & export)

Search every lead by any field, then export it, copy its emails or add them
to a bulk email list (`Support\Search\LeadFinder`, `Lead\LeadFinderController`,
view `leads/find.blade.php`; since 2026-12-20). Tab "Find & export" on the
Leads page. Read-only: no lead or contact is changed.

- **Conditions** (as many as needed, matched *all* or *any*): field ·
  operator · value. Fields: the lead's own (title, description, received,
  marketplace Yelp / Angi / Other from the `[TXN-…]` tag, pipeline, stage,
  value, source, type, sales owner, tags), the contact's (name, email,
  phone, job title, organization) and **every custom field of leads and
  contacts** from Krayin's attributes (ZIP, city, address, service, …): a
  field added in Settings > Attributes is searchable at once. Operators by
  type: text (contains, is any of a list, is exactly, starts with, does not
  contain, empty / not empty), number, date (in company time), choice,
  yes/no. Each field and operator shows its own instructions on the page.
- **Lists:** "is any of" takes values separated by commas, semicolons or new
  lines; a value ending in `*` is a prefix (`770*`). A 5-digit ZIP also
  matches its ZIP+4. Phone numbers match by digits in any format; text
  ignores capitals.
- **Free text** (optional) searched in the fields ticked (none = all).
- **Columns:** any field; chosen per user (remembered in `core_config`
  `txn.leads.find.columns.{user}`); sort and page size (50–500).
- **Selection:** tick leads on the page, or "Select all N matching" (every
  page). Counts: leads, different usable emails, unsubscribed, no email.
- **Export CSV** (columns chosen in the panel; one row per lead, or one row
  per email address), **Copy emails** (each address once; falls back to a
  selectable box on plain http), **Add to bulk list**: a new list or one
  staff made (never the Monthly Emails list); each address once with the
  first name, unsubscribed and no-email leads left out. A **snapshot**:
  leads that match later are not added. Up to 50,000 leads per action.
- Every export, copy and list addition is in the Event log
  (`leads_exported`, `leads_added_to_list`) with who did it.
- Permissions: `leads.find` (search), `leads.find.export` (export, copy,
  add to a list; a list also needs `bulk_emails.edit`). Krayin's "own
  leads only" permission applies.
- Check: `tests/lead-finder-check.php` (own marked test leads, rolled back;
  also run by `scripts/test-on-copy.sh`).

## Reminders (each office user's own)

A reminder with a date and time that pops up on any Krayin page
(`Support\Reminders\Reminders`, `ReminderSchedule`, `RemindersController`,
views `reminders/*`; table `txn_reminders`, migration
`2026_12_20_000100_create_txn_reminders`; since 2026-12-20).

- **Only yours:** every reminder belongs to the user who made it; nobody
  else sees, rings or changes it. Office staff only (worker-only My work
  logins get 403). No role permission needed for the page (like the bell);
  the sidebar shortcut has its own permission `reminders`. Everyone has
  the alarm-clock button in the top bar, with the number ringing now.
- **Page:** the "Next up" band (amber while something rings: Snooze / Done
  right there), counts (ringing, today, next 7 days, repeating), Upcoming
  grouped by day, Repeating, Done; Edit, Done / Skip next, Stop repeating,
  Delete. Sound on / off (per browser).
- **Composer:** title, note, day, one or more times a day, repeat Once /
  Daily / Weekly (pick days; Weekdays / Weekends / Every day shortcuts) /
  Monthly / Yearly, every N, ends never / on a date / after N times; a live
  summary ("Every Mon, Wed and Fri at 9:00 AM and 3:00 PM") and the next 5
  times. Monthly on the 31st rings on the last day of short months; Feb 29
  on Feb 28. Times in the company time zone.
- **Lead and contact pages:** a "Reminders" card with yours about that
  customer and "+ Add reminder" (linked; the reminder then opens it).
- **Ringing:** every open page asks every 15 seconds (`reminders.ringing`);
  a due reminder rings once (also with two pages open), goes in the bell,
  and shows a popup bottom-right with Snooze (10 min to start, −/+ through
  5 min … 1 day), Done and Open. A soft chime plays once per ring; a
  background tab says so in its title. Times missed while Krayin was closed
  ring as one when it opens. No queue, scheduler or email involved; desktop
  notifications outside the browser would need the https address.
- **Done:** one-time → finished; repeating → waits for its next time (before
  it rings: skips that one). **Stop repeating** ends a series.
- Check: `tests/reminders-check.php` (also run by `scripts/test-on-copy.sh`).

## Customer emails in Mail > Sent

Every customer email Krayin sends is copied into Krayin's own `emails`
table: the booking link, the reminder, the final email and the cancellation
email (`BookingEmail::send`).

- **Where they show:** in folder "sent", so in **Mail > Sent** and on the lead.
- **What's kept:** subject, body, recipient, contact and lead.
- **Only emails that actually left.** One stopped by the email guard is not copied.
- **Staff notifications are not copied.**
- **No workflows:** the copy is written with the Email model directly, without
  Krayin's `email.create` events, so no workflow or participant email reacts to it.
- **Person links:** on any email's page (`mail/view.blade.php`, a copy of
  Krayin's), the linked contact's name, avatar and arrow, and the person on
  the lead card, open the person's page (Krayin opened the edit form in a new tab).
- **"To" in the list:** Mail > Sent, Drafts and Outbox show the recipient
  (the linked contact's name, else the first address) under "To" instead of
  our own name under "From" (`DataGrids/Mail/EmailDataGrid.php`, a copy of
  Krayin's). Inbox and Trash keep "From".

Check: `tests/automation-check.php`.

## Email while testing: one allowed recipient

`app/Providers/AppServiceProvider.php` stops every email whose recipients
(to, cc and bcc) are not all listed in `MAIL_ALLOWED_RECIPIENTS`
(`config/mail_guard.php`, comma-separated); a stopped email is logged as a
warning in `storage/logs/laravel.log`. Empty = nothing is ever sent. This
covers everything Krayin sends: booking links, the "Emails to participants"
workflows, notifications. Contact emails are fake (`@test.invalid`) except
the one test contact (`CALCOM_TEST_PERSON_ID`). Cal.com's own emails to
whoever books are outside Krayin and not covered.

## Email through Microsoft 365 (`MAIL_MAILER=graph`)

`app/Mail/GraphTransport.php` sends Krayin's mail through Exchange Online
with the Microsoft Graph API instead of SMTP (Microsoft is retiring password
logins for SMTP). It signs in as an Entra app (client credentials, `Mail.Send`
application permission), posts the complete MIME message to
`/users/{MAIL_FROM_ADDRESS}/sendMail` (copy in that mailbox's Sent Items) and
caches the app token. The mailer is registered in `AppServiceProvider`, so the
stock `config/mail.php` is unchanged; the guard above applies as with SMTP.

- **Admin setup (once):** a shared mailbox to send from; an app registration
  with `Mail.Send` (Application) + admin consent; a client secret; an
  application access policy restricting the app to that mailbox. Details in
  `config/graph_mail.php`.
- **`.env`:** `MAIL_MAILER=graph`, `MAIL_FROM_ADDRESS=<that mailbox>`,
  `GRAPH_TENANT_ID`, `GRAPH_CLIENT_ID`, `GRAPH_CLIENT_SECRET`. Back to SMTP:
  `MAIL_MAILER=smtp`.
- Every email must come from that mailbox: a different From address is
  refused by Microsoft (403 `ErrorAccessDenied`).
- **The client secret expires** (max. 24 months). Then sending fails with
  "Microsoft 365 sign-in for sending email failed"; create a new secret and
  update `GRAPH_CLIENT_SECRET`.
- Errors reach the same places as SMTP errors: the booking-link page shows
  "copy the link and send it manually", others are in `laravel.log`.
- Check: `tests/graph-mail-check.php` (all HTTP faked, nothing sent).

## SMS (Twilio): one allowed test number

`Support\Contact\SmsSender` sends texts through Twilio's API with Krayin's
own settings (`config/sms.php`: `TWILIO_ACCOUNT_SID`,
`TWILIO_AUTH_TOKEN`, `TWILIO_MESSAGING_SERVICE_SID` or `TWILIO_FROM_NUMBER`
in the Krayin environment). Like the email guard, a text leaves only if the
number is in `SMS_ALLOWED_RECIPIENTS` (comma-separated; empty = nothing is
sent); a blocked text is logged. Each sent text is a "SMS sent to …" note on
the contact and lead with Twilio's message id. Twilio needs a + country code:
US numbers become +1…, a local number written without + (e.g. 01222222222)
can't be texted. **Send booking link** texts the link too when the contact
has such a number. Customer replies still go to the Messaging Service's
webhook (TXNHome), not to Krayin.

## Working hours, holidays and days off

Who works when is decided in one place, `Support/Contact/WorkerAvailability`, used by Suggest times, the schedule page, `txn:check-schedules` and every booking made in Krayin.

| Where | What |
|---|---|
| Contacts > Settings > TXN Settings > Working hours & holidays & holidays | Default weekly hours (several blocks a day: "+ Hours" for a break), **holidays** (one day or several, optionally **every year**), **special hours on a date** (everyone works only within them, e.g. close at 1 PM). |
| Contacts > Workers > edit | The worker's own weekly hours (blank = company hours), optionally **which visit times they take each weekday** (ticks per day), **different hours on a date** (an extra day, a Saturday, a holiday they cover, or other hours), time off, **Check address** for the start address. |

Order: a worker's own date entry wins (even over a holiday) → company holiday → own weekly hours or company hours → company special hours cut the day → time off taken out. Weekly hours are stored as `{isoDay: [[start, end], ...]}` (the old `[start, end]` still reads); date entries are in `schedule_overrides` (`worker_id` null = company).

## Appointments booked, moved and cancelled in Krayin

- **Book**: "Book appointment" on a lead / contact (Appointments card), on a worker's schedule (also every "Open … · Book" slot) and on the Workers list. Pick the customer, then a suggested time (same engine as booking links) or a day, time and worker; a live check says whether the worker is free ("Book anyway" overrides). By default it is **also booked in Cal.com**: a one-time hidden event with just that time is created and booked at once, then copied in by the normal sync (lead → Appointment Set, worker email, event log). Cal.com emails the customer its confirmation. Unticked (or Cal.com not connected): saved in Krayin only.
- **Reschedule / Cancel** (appointment page): **admins only**, permissions `appointments.reschedule` and `appointments.cancel` (only the Administrator role has them unless given). A reason is required and kept in the appointment's history. Cal.com bookings are moved / cancelled in Cal.com (under the sync lock, so the webhook adds nothing twice); Krayin-only ones here. The worker is emailed as for any change; the lead moves to Appointment Rescheduled / Canceled.
- **The customer is always told**: by text and in the Yelp chat (Yelp leads), with the "rescheduled" / "cancelled" wording for the lead's service (Settings > TXN Settings > Emails); by email only for Krayin-only bookings, since Cal.com emails Cal.com bookings itself. The safety guards still apply to each channel. Event: `customer_notified`.
- Permissions: `appointments` (see), `appointments.create` (book). Give office roles these two in Settings > Roles.
- Check: `php tests/schedule-appointments-check.php`.

## Yelp messages typed in the Yelp inbox

Messages we type in Yelp itself are saved like any other when the Zap delivers them (shown as "We wrote on Yelp"). The strip at the top of Leads > Yelp messages says when Zapier last delivered a message and how many messages typed in the Yelp inbox arrived in 30 days; if customers write but none of ours arrive, the Zap's trigger isn't forwarding our own messages.

## How Suggest times picks the worker and times

`Support\Contact\SlotSuggestionService`, settings in `config/slot_finder.php`.
Every active worker's free 9/11/1/3/5 times in the next 7 days are scored by
the extra driving each adds to that worker's day (drive in + drive out −
the direct drive it replaces). Drive times are road times from one OSRM table
request per suggestion (cached a day; straight-line estimate if OSRM is
unreachable or there are more than `ranking.max_table_points` places). All
workers' times go into one pool and the 3 adding the least driving are
offered (at most 2 on one day), whichever worker each belongs to — a worker
already working in the area or passing by. When two workers are free at the
same hour, that time is offered once, with the one it suits best. About equal
(`route_fit_tolerance_minutes`) → sooner, then the worker with fewer jobs,
then priority. No worker is picked up front: each offered time carries its
worker, and the worker of the time the customer books gets the visit. A time
is "late" when the drive from the previous job or to the next one (with the
Routes page rush-hour factors) doesn't fit; late times are ranked after
reachable ones but still offered if nothing else is left. Times adding more
than `max_extra_drive_minutes` are offered only when nothing cheaper and
reachable is left.

Measured on the demo replay (70 real leads, 2 workers starting at the office),
driving stayed at about 69 min per visit with every setting tried: about half
is the drive out from and back to the office, half between customers who are
far apart. The slot rules can't remove that; workers starting nearer their
area, area days, or more customers per area can.

## Inactive and deleted workers

Contacts > Workers > Edit: "Available for new appointments" off = inactive
(no new suggestions or bookings; history stays). **Delete this worker** (bottom
of the edit page, permission `contacts.workers.delete`) only works for a worker
who was never used: no appointment or task in any state (pivot
`activity_workers` or the older `activities.worker_id`) and no Cal.com booking
link offering them (`calcom_booking_links.slot_workers`). Otherwise it is
refused with the counts, so no booking loses its worker. Their time off is
deleted with them. Check: `tests/worker-delete-check.php` (run by
`scripts/test-on-copy.sh`).

## My work: worker logins (worker portal)

Each worker can get a Krayin login that shows only their own work.

- **Giving a login**: Contacts > Workers > Edit > **Login account** (permission
  `contacts.workers.login`). Either *Create a login* (email + a password the
  admin types; the user gets the role **Worker**; nothing is emailed, tell the
  worker the password) or *link an existing user* (keeps their role; only
  users not linked to another worker are listed). *Unlink* removes the link;
  the user account stays in Settings > Users (switch it off or change the
  password there). Stored as `workers.user_id` (unique, cleared if the user is
  deleted). Code: `WorkerLoginController`, `contacts/workers/partials/login-account`.
- **Role "Worker"** (migration `2026_11_30_000200_create_worker_role`, safe to
  re-run): custom role with only `my_work`, `my_work.visits`,
  `my_work.visits.update`. No leads, contacts or settings. The sidebar shows
  only **My work**, and Krayin opens it after login. A user whose role holds
  nothing but these keys is kept inside My work (`Http\Middleware\WorkerPortalGate`,
  added to the `web` group in `AppServiceProvider`): the dashboard redirects
  to My work, every other admin page is 403 (also Krayin pages without a
  permission, such as searches), and the header has no search / quick create.
- **My work** (`/admin/my-work`, `Portal\MyWorkController`, `Support\Portal\WorkerPortal`,
  views `portal/my-work/*`, made for phones):
  - *Day*: visits in time order with time, customer, tap-to-call phone,
    address with **Open in Maps** (Google Maps search), service (lead's
    Service Category), customer request and booking answers, status
    (upcoming / now / not marked done / done / cancelled), **Mark done**.
  - *Week*: Monday to Sunday list. *Route*: the day's route on the map
    (`WorkerRouteService`, same as Workers Routes).
  - *Visit*: all of the above plus **notes from the visit**.
  - Only activities assigned to the logged-in user's worker (`activity_workers`
    or `activities.worker_id`); any other id is 403. A login with no linked
    worker sees "Your login isn't linked to a worker yet".
- **Mark done / notes** write the activity row directly: `is_done`, and in
  `additional.txn` `done_at`, `done_by` (user id), `done_by_name`, and
  `worker_notes` `[{at, by, user_id, text}]`. No `activity.update.*` event,
  so Krayin workflows never email participants. Logged in the event log
  (`visit_done`, `visit_reopened`, `visit_note`). Cancelled visits can't be
  changed. The Cal.com sync keeps `additional.txn` when it updates a booking.
- **Photos & files** on the visit page: any file type (photos, PDFs,
  documents). See "Files on a lead" below.

Check: `tests/worker-portal-check.php`. After deploying, run the migrations.

## Files on a lead (office and workers)

`Support\Portal\LeadFiles`, table `txn_lead_files` (migration
`2026_12_17_000100_create_txn_lead_files`), files on the private local disk
(`storage/app/txn/lead-files/…`; on the host `data/storage/app/…`).

- **Lead page > Files** card (`leads/files-card.blade.php`,
  `Lead\LeadFilesController`): every file of the lead, newest first: the
  office's own and the workers' from any of the lead's visits (with a link to
  the visit). **Add files** takes any type, several at once. Opening a file
  needs `leads.view`; adding and deleting need `leads.edit`. Users limited to
  their own leads (Krayin view permission) only reach those leads' files.
- **My work > visit > Photos & files**: the worker adds photos or any file; a
  file keeps its visit and the visit's lead. The worker sees the files of
  their own visits and of those visits' leads (so the office's files for the
  job too), and deletes only what they added.
- **Appointment page > From the worker**: the photos and files added on that
  visit, and a link to all files of the lead.
- JPG, PNG, WebP, GIF and PDF open in the browser; every other type is
  downloaded (`Content-Type: application/octet-stream`, `nosniff`, a sandbox
  CSP), so an HTML or SVG file never runs as a Krayin page.
- Limits (Settings > TXN Settings > Automation > Field visits): largest file
  (default 25 MB) and files per lead (default 50; per visit when a visit has
  no lead). The PHP upload limit also applies; the Docker image raises it to
  100 MB a file (`docker/Dockerfile`).
- Event log: `files_added`, `file_deleted`.
- The visit photos saved before are copied to `txn_lead_files` with the same
  ids; the old table `txn_visit_photos` is kept, unused.
- Krayin's own **File** activity on a lead still works separately (it is a
  timeline entry, not shown to workers).

## Worker appointments and demo data

Activities have a `worker_id`, `latitude` and `longitude` (migration
`2026_11_03_000200_add_worker_to_activities`). **Suggest times** plans around
Krayin activities that have a worker and are not done; the demo JSON file is
no longer read. Cal.com bookings arrive without a worker, so they don't block
anyone's time until a worker is set on them.

`php artisan txn:demo-appointments` books demo visits for the real leads and
contacts already in Krayin (`Support\Contact\DemoAppointmentSeeder`). It
replays leads arriving: 7 each evening for 10 evenings from the Sunday before
this week, leads with a street address first. Each one gets the slot finder's
offer and picks a time (usually the first), passing on any time that would
make the worker late on the Routes page; if every time would, it doesn't book.
Two busy blocks are added first. Visits that have already ended are marked
done. Only activities are created (tagged `additional.txn.demo`), linked to
the contact and the lead; contacts and leads are not changed. Running it again
replaces them; `--remove` deletes them (and the made-up `@txn-demo.example`
customers of the earlier demo). It calls Geocodio (cached) and OSRM.

`php artisan txn:check-schedules [--from=YYYY-MM-DD] [--days=45]`
(`Support\Contact\WorkerScheduleChecker`) lists problems in the workers'
schedules: two activities of one worker at the same time, an end not after
the start, customer visits outside work hours or on a holiday, day off or
time off, visits without a located address, and visits the worker reaches
late (Routes page drive times). Cancelled bookings and done busy blocks don't
count; done customer visits do. It exits with 1 when it finds problems.

The Activity model refuses to save an activity whose end is not after its
start, whatever saves it.

After copying the worker roster files, run
`php artisan migrate --force` in `/var/www/laravel-crm`, then clear Laravel's
cached routes and configuration with `php artisan optimize:clear`.

## Cal.com booking links

The Person detail page has a **Send booking link** action. It lets an admin
choose an existing Person email, enter exact one-hour appointment slots and a
time zone, and select currently blank custom text fields to ask on the booking
page. Cal.com receives a private event type with only those date overrides and
one location: the address stored on the contact, marked not public, so the
booking page doesn't show it or ask the customer to type one (Cal.com refuses
an empty `locations` list and adds Cal Video when it is left out). When no
usable street address is stored (only a ZIP, or something like "319"), the
booking page asks for all the address fields (Address, City, State/Province,
Postal Code, even ones already stored) without staff ticking them, and the
location is the partial stored address or
"Customer's home". If Cal.com returns any location other than that address,
no link is created. The link sent to the customer is a single-use
Cal.com private link: it expires after one booking, whatever email is entered.
Rescheduling and cancelling stay available from the Cal.com confirmation
email. Submitting the form creates the link and emails it using Krayin's
configured mail transport.

### Booking link from a lead

The lead page has **Send booking link** (beside Re-check lead). It opens the
same form for the lead's contact with `?lead=ID`; the form shows which lead it
is for, the lead is saved with the link (`calcom_booking_links.lead_id`,
migration `2026_11_05_000300_add_lead_to_calcom_booking_links`), emailing it
moves only that lead to Contacted and returns to the lead page. When that
booking syncs, the visit is attached to that lead only, and only that lead
moves to Appointment Set / Rescheduled / Canceled. Links sent from the contact
page have no lead and cover all of the contact's leads, as before.

### Bookings back into Krayin

`php artisan calcom:sync-bookings` (`Support\Contact\CalcomBookingSyncService`)
reads Cal.com bookings and saves each one as a **meeting** activity linked to
the person and the person's leads. They appear on the Person page, the Lead
page and the Activities calendar. Only bookings made through "Send booking
link" are copied; the event type slug `txn-home-visit-{person id}-...` names
the person. A reschedule moves the same activity to the new time. A
cancellation keeps the activity, titled "Cancelled: ..." and marked done. Times
are stored as America/Chicago wall time. The visit's location and map position
are the address stored on the contact in Krayin (street, else ZIP centre),
never anything typed on Cal.com. The comment holds the attendee's name (never
their email address) and any answers to the requested fields. When a booking
first arrives, its answers are also saved into the person's text fields
(Address, City, State/Province, Postal Code, ...), before the visit is located,
so a newly given street address is the visit's location and map position. The
link only asks for blank fields (or all address fields when the stored address
isn't usable), so an answer replaces what is stored; Krayin keeps the old value
in the person's history. Reschedules don't apply answers again.

### Lead check (normalize, classify, location)

`Support\Contact\LeadTriageService`, settings in `config/lead_triage.php`
(copy to `/var/www/laravel-crm/config/`). Run it with **Re-check lead** (lead
page, under the title), **Check new leads** (Leads list: every lead in Raw
Lead) or `php artisan txn:triage-leads [--lead=ID ...] [--new] [--dry-run]`
(the dry run does everything in a transaction that is rolled back). Both
buttons need the Leads "edit" permission and are added through Krayin's view
hooks (`AppServiceProvider`), so Krayin's lead views are unchanged.

The check also re-runs by itself (`recheckAfterEdit`, listeners in
`AppServiceProvider`) when a contact is saved (all of that contact's leads)
or a lead is saved from its edit form or inline fields, or the Cal.com sync
saves a phone or address the customer gave in the booking form (re-checked
after the stage moves, so a booked lead stays booked), so Missing Info,
Location Check and Next Action follow a new phone or address. Stage changes
don't trigger it, so a lead moved back by hand stays where it was put. If the
re-check fails, the edit still saves and the error goes to `laravel.log`.

1. **Normalize the contact** (`ContactDataNormalizer`): trims text, "N/A"-style
   values become empty, US phones become `+1XXXXXXXXXX`, any other number
   keeps its digits (with `+` if written internationally; anything under 7
   or over 15 digits is kept as typed and doesn't count), emails lowercase, ZIP to 5 digits (a ZIP at the end of the street
   line moves to Postal Code), "Texas" → "TX", all-caps/all-lowercase cities
   → Title Case. Changes go through Krayin, so the contact's history shows them.
2. **Classify the service** from the lead's Service Name (else the title):
   the first matching rule in `services` wins ("gutter" → Gutter; roof
   replacement → roof-report flow; roof repair/inspection/roofing → Roof
   repair; siding; fascia); no match → review.
3. **Check the location**: the stored street (if the map finds it) or the ZIP
   centre, miles from Houston (`slot_finder.service_area`, 120). Out of area is
   never rejected: it goes to review for the out-of-area message.
4. **Missing info**, out of the four TXN needs: name, a street address the map
   can find, a phone (any country), the service.

Results go into the lead fields Service Category, Flow, Location Check,
Missing Info, Next Action and Checked At (migration
`2026_11_05_000200_add_lead_triage_attributes`; written directly, not into the
lead history, since they're recalculated each time), and the full result is
shown under the lead title. Leads in Raw Lead, Needs Review or the two roof
stages:

| Result | What happens |
| --- | --- |
| Service known, standard flow, in area, has an email | Next Action "Send booking link (it asks for: ...)", stays in / goes back to Raw Lead (from Needs Review), "Needs review" tag removed |
| Roof replacement, nothing else wrong | Next Action "Get the roof report ..., then move the lead to Roof Report Received", lead → Roof Replacement pipeline, Waiting for Roof Report (from Raw Lead or Needs Review), "Needs review" tag removed. In Roof Report Received the check treats it like a standard lead ("Send booking link") |
| Unknown service, out of area, no address or ZIP, no email, location lookup failed | Next Action "Review: <reasons>", stage → Needs Review (from Raw Lead or Waiting for Roof Report; a lead in Roof Report Received stays there), tag "Needs review" |

Leads past those stages are checked but not moved or tagged ("None: the lead
is ..."). Running it again changes nothing that is already clean. "Check new
leads" and `txn:triage-leads --new` check every lead in Raw Lead and Needs
Review.

The booking link now also asks for a **phone number** whenever the contact has
no usable one (a Cal.com phone question, `txn_person_{id}_phone`); the sync adds
the answer to the contact's numbers. A stored street the map can't find (e.g.
"24320 WhiteOakDr") makes the link ask for the address again.

The booking-link email is HTML with a plain-text part
(`Resources/views/emails/booking-link.blade.php` and `booking-link-text.blade.php`):
greeting, the lead's service category, the offered times, a "Choose your time"
button and the rep signature. All wording comes from `Support\Contact\BookingEmail`.
After "Create link", the form shows the email with an editable subject, message
(before the times) and closing note, a live preview and "Reset the text"; what
is sent is what was edited. The greeting, times, button and signature can't be
edited, so they always match the link.

TXN's confirmation (requirements A9) is Cal.com's own confirmation email: when
the link is created, the Cal.com event gets the title "Free {service} estimate
| TXN Home Services" and a description with the address, a line for the
lead's service category (`service_lines` in `config/lead_messages.php`; roof
and siding from the requirements, the rest placeholders for Moe) and the
reschedule/cancel note. Cal.com shows these on the booking page and in the
confirmation it sends the moment the customer books, so there is no delayed
second email from Krayin. Sender identity is `config/lead_messages.php`
(`TXN_COMPANY_NAME`, `TXN_REP_NAME`, `TXN_REP_CELL`, `TXN_OFFICE_PHONE`;
defaults from the requirements). "Can't verify sender" / "via brevosend.com"
in inboxes means the From domain (`MAIL_FROM_ADDRESS`) isn't authenticated in
Brevo (Senders & IP → Domains: add its DKIM/DMARC DNS records).

On the Send booking link form every contact detail the booking page can ask
for (phone, address, city, state, ZIP, other text fields) is listed with its
stored value (`CalcomBookingLinkService::askChoices`, phone choice `__phone`).
Missing or unusable ones (no valid phone; address fields when the street
can't be found) are ticked by default (`askableCodes`); the admin can tick a
stored value to ask for it again or untick anything. When the booking syncs,
answers replace the stored values; a phone answer becomes the first number
(old unusable entries dropped, other valid numbers kept). If any address
field is re-asked, the Cal.com description doesn't print the stored address.
Name and email are always on the booking page.

Times can still be added, removed or changed after "Create link": the email
preview and the "Times in this link" list follow the time rows live, and
"Email this link" sends the current rows along. If they differ from the
link's, the link's Cal.com schedule is updated first (PATCH
`/schedules/{id}` overrides, `CalcomBookingLinkService::updateSlots`; the
schedule id is stored in `calcom_booking_links.schedule_id`), then the email
goes out with those times. Links created before this change can't be
updated; create them again.

### Import leads (CSV)

`Support\Contact\LeadCsvImportService`, settings in `config/lead_triage.php`
(`import`). Until leads are read from the lead database directly, **Import
leads (CSV)** on the Leads list (beside Check new leads, Leads "edit"
permission, route `admin.leads.import_csv`) opens the browser's file window;
choosing a CSV (the lead database's `lead` table exported from DBeaver, or
any file with its 14 columns `id, source, source_lead_id, first_name, email,
email_is_proxied, phone, address, city, state_province, postal_code,
service_name, comments, received_at`; extra columns are ignored; 5 MB max)
imports it at once and shows the result above the leads. While it runs, an
"Importing leads…" panel covers the page (file name, elapsed time and a bar
estimated from the elapsed time, since the server sends no progress; it slows
down near the end and stops at 95% until the page returns); when it's done a
"Leads imported: … new, … updated, … unchanged" toast appears. It replaces running
the Python importer while testing.

- The whole file is checked first (source ANGI/YELP, source lead id, first
  name, a valid email, a date for received_at). One bad row and nothing is
  saved; the panel lists every bad row.
- Upsert, never duplicate: a lead is found by its `[TXN-ANGI-…]` /
  `[TXN-YELP-…]` title tag (the importer's marker), and a row repeated in the
  file is skipped. Two Krayin leads with the same tag stop the import.
- New lead: Raw Lead in the default pipeline, source Web, type New Business,
  owner 1, the importer's title and description. Its contact is an existing
  one with the same phone number, else a new contact.
- Existing lead: the source facts (CSV record id, source, source lead id,
  received at, email is proxied) are refreshed. The service name and the
  contact's name, phone and address fields are filled only where empty
  ("N/A"-style values count as empty), so staff corrections and booking-form
  answers stay. Title, stage, pipeline, owner and emails are never changed.
- Emails: while testing a new contact never gets the customer's real address;
  it gets `contact{id}@test.invalid` (like the other contacts) unless the
  address is in `MAIL_ALLOWED_RECIPIENTS`. `LEAD_IMPORT_STORE_REAL_EMAILS=true`
  keeps real addresses, for when real data is imported.
  (Krayin's `persons.unique_id` is owner|email|phone and must be unique, so
  the placeholder used before the id is known is random, and unique_id is
  recomputed after the swap. With real emails, a contact with the same email
  is reused.)
- Everything is saved in one transaction; an unexpected error names the row,
  saves nothing and is logged. Then every new or changed lead goes through the
  lead check, for at most `check_seconds` (200, the server stops requests
  after 300 s); leads not reached stay in Raw Lead and the panel says how
  many. **Check new leads** has the same budget and says how many are left.
  A failed check (e.g. the map lookup) doesn't undo the import: it's counted
  in the panel and logged, and Check new leads retries it.
- Accepts the full lead-database export too (27 columns: `source_business_id`,
  `raw_payload`, … are ignored); quoted fields may span lines.

It replaced the Python importer (`Obsolete/TXN/krayin_csv_importer`).
Re-importing the 118-lead `leads.csv` gives "0 new leads, 0 updated, 118
unchanged". Krayin's activity logger adds its usual history entries for each
new lead and contact.

### Follow-ups (email)

`Support\Contact\FollowUpService`, settings in `config/follow_ups.php`, one row
per emailed booking link in `txn_follow_ups` (migration
`2026_11_08_000200_create_txn_follow_ups_table`). Hours count from when the
link was emailed:

| When (no booking) | What happens |
| --- | --- |
| 24h | Reminder: a **new booking link with 3 freshly picked times**; the sent link is shut off (its Cal.com event type and schedule are deleted, so the URL no longer opens; `LinkRenewer`, setting "New link with fresh times in the reminder", on by default). If no new link can be made: the sent link's times still at least 3h away and still free; if none, "reply to this email" |
| 72h | Final message, no link: "no problem if the times didn't work, message us anytime and we'll send you new times" |
| 96h | Hand-over: lead Contacted → **Monthly emails** (stage role `monthly-emails`); nothing is sent, event `moved_to_monthly`, note on the lead. Since 2026-12-02 the follow-ups never mark a lead Lost |

In Monthly emails the lead waits for the monthly bulk email (built later,
with the Unsubscribe button; a lead becomes Lost only when the customer
unsubscribes). A customer who asks for times at any point gets a new link with
fresh times, the lead goes back to Contacted and the follow-ups start again;
a booking moves it to Appointment Scheduled as usual. Migration
`2026_12_02_000200_add_monthly_emails_stage` adds the stage before Lost in
every pipeline with a Contacted stage, turns pending "Mark Lost" entries into
"Move to Monthly emails" ones and keeps saved settings under the new keys
(`follow_ups.monthly_after_hours`, `automation.email.monthly`).

A sequence stops when the customer books (Cal.com is asked before anything is
sent, so an unsynced booking counts), when the lead is no longer in
Contacted (booking synced, or staff moved it), or when a newer link is sent.
Each email is a note on the contact and lead. Emails use the booking-link
template (`BookingEmail`, kinds link / reminder / final) and the email guard.
Scheduled steps are sent at their times by the queue (`MessageScheduler`);
`php artisan txn:follow-ups` handles the ones not on the schedule
(`--dry-run` shows it without sending or changing anything).

**"We're coming" visit reminder** (`Support\Automation\VisitReminder`, since
2026-12-02): a message to the customer **24 hours before the visit**, only for
visits booked **more than 48 hours** before they start (both hours on
Settings > TXN Settings > Follow-ups; a visit booked for tomorrow already had
its confirmation). Switched on in Automation: "Visit reminder" (Email engine)
and "Visit reminder text" (SMS engine), both **off** by default. It goes like
the booking confirmation: Yelp chat for Yelp customers (automatic Yelp replies
on), otherwise email, plus the text; the guards apply. Wording: Emails >
"Visit reminder email" and "Text message: visit reminder" (placeholders
`{appointment_date}` `{appointment_time}` `{property_address}` ...), also per
service. It is an entry in `txn_scheduled_messages` (kind `visit_reminder`,
`activity_id`; migration `2026_12_02_000300_add_visit_reminders`) shown on
Scheduled Follow Ups with Send now / Change time / Cancel. Booked (Cal.com or
Krayin) → planned; moved → re-planned for the new time; cancelled →
cancelled; before sending it checks the visit is still open and ahead. When
the visit was booked: Cal.com's `createdAt` (now saved in
`additional.calcom.created_at`), `additional.txn.booked_at` for a Krayin
booking, else when Krayin saved the visit. Saving the Automation or Follow-ups
settings plans or cancels the reminders of upcoming visits (next 90 days).
Events: `visit_reminder_scheduled`, `visit_reminder_sent`,
`visit_reminder_skipped`.

**Google review email after the job** (`Support\Automation\ReviewRequest`,
since 2026-12-20): "Thank you for choosing {company}", with a **Rate us on
Google** button, sent to the customer **2 hours after** the assigned worker
presses **Mark done** on the visit in My work (hours on Follow-ups; 0 = right
away). "Mark not done" before then cancels it. Switched on in Automation:
"Google review email (after the visit is done)" (Email engine), **off** by
default. It also needs the **Google review link** on Company & sender (Google
Business Profile > Ask for reviews); without one nothing is planned and the
skip is logged. **Once per customer**: a contact already sent one (or with one
waiting) is not asked again for a later visit. Email only (Yelp customers get
it at their Yelp relay address; never the Yelp chat or a text); the email
guard and the unsubscribed list apply, and a STOP reply cancels a waiting one.
Only a visit marked done by a worker counts (`additional.txn.done_at`), never
a cancelled one (also stored as done) or a visit closed some other way.
Wording: Emails > "Google review email" (subject, text, button label,
closing), also per service. It is an entry in `txn_scheduled_messages` (kind
`review_request`, `activity_id`) shown on Scheduled Follow Ups with Send now /
Change time / Cancel; the lead's stage moves (Visit done right after) and
bookings never cancel it (`MessageScheduler::VISIT_KINDS`). Switching it off
cancels waiting ones; new hours re-time them (from the done time). Events:
`review_request_scheduled`, `review_request_sent`, `review_request_skipped`.

**Taken hours close everywhere** (`LinkSlotCloser`, on `txn.booking.changed`
and on a Krayin-only move): when a worker is booked, that hour is taken off
every other open booking link that offers it with that worker (event
`slot_closed`). A Cal.com booking made on a shut-off link, or for a worker who
already has a visit then, is flagged (event `booking_conflict`, staff event
"A booking came in on an old link or for a busy worker").

### TXN Settings (Settings > TXN Settings)

Values staff can change without a code change (`Support\Contact\TxnSettings`,
controller `Settings\TxnSettingsController`, migration
`2026_11_20_000100_create_txn_settings`):

| Screen | Settings |
| --- | --- |
| Company & sender | company name, rep name, rep cell, office phone, email accent colour, SMS signature, Google review link |
| Services | service list (keywords → category → flow; first match wins), each service's confirmation line, the line for other services |
| Service area & scheduling | area centre (address looked up once, or lat/lon) and radius, out-of-area message (shown on out-of-area leads with a Copy button), slot times, times to offer, days ahead, minimum notice, visit length, most times per day, max extra drive, time zone (a change needs a ticked box: stored appointments keep their clock times); "Ranking & routes (advanced)": road times on/off, most points per road-times request, "near a job" minutes, extra drive counted as equal, road distance factor, average speed, routing server (OSRM), traffic factor outside rush hours, weekday rush hours (from / to / factor rows), drive back to start, days to reuse road routes. Company hours and holidays: Settings > TXN Settings > Working hours & holidays |
| Follow-ups | reminder / final / move-to-Monthly-emails hours (must go up), hours before an offered time, new link in the reminder, visit reminder hours (before the visit, minimum booked-ahead), Lost reason (kept for the unsubscribe step) |
| Emails | every part of the booking-link, reminder (with / without times), final, cancellation and reschedule emails, and service-specific wording (below): per email subject, intro, closing; shared header, greeting, button label, plain-text link line, "button doesn't work" line, signature. Placeholders `{first_name}` `{service}` `{rep_name}` `{company}` `{rep_cell}` `{office_phone}` `{call}` `{timezone}`; `**bold**`; empty part = left out; live preview. Text message (SMS) sent with the booking link: one line, placeholders `{first_name}` `{signature}` `{company}` `{rep_name}` `{rep_cell}` `{service}` `{link}` (`{link}` required), preview with character and SMS-part count |

How it works: a saved value is stored in `txn_settings` under its config path
(e.g. `slot_finder.slot_times`) and put over the config at start-up and before
every queued job (`AppServiceProvider`), so the code keeps reading `config()`.
The config files and `.env` are the defaults; a value equal to its default is
not stored; a stored value that fails the checks is ignored. Every field has
"Reset to default"; each page has "Reset this page". Every change is logged in
`txn_settings_log` (area `settings:<screen>`) and shown on the page.
Permissions: `settings.txn.<screen>` (view) and `.edit` (save). APP_KEY and
Krayin's own database and Redis stay in `.env` on purpose (needed to start). Keys
and logins are on the Connections screen, the guards on Safety. The time zone name customers and staff read ("Central Time": emails, follow-ups, booking-link form) and the centre name in the area check ("... mi from Houston, TX") follow these settings (`TxnSettings::timezoneLabel()`, `areaCentreName()`).

#### Service-specific wording (Emails screen)

Each service category (the lead's `txn_service_category`, names as on
Settings > Services) can have its own wording for any customer message;
everything not customized uses the default wording.

- **Messages:** emails `link`, `reminder`, `final`, `cancelled`, `rescheduled`
  (new: "your appointment was moved", subject / text / closing); texts
  `booking_link`, `reminder`, `final`, `cancelled`, `rescheduled`; AI replies
  `confirmed`, `new_times`, `ask_details`, `confirm_booking`.
- **Screen:** Emails > "Service-specific wording" (folded). Pick a service
  (tabs, with a count of customized messages), then per message "Uses
  default" + **Customize** (fields prefilled with the default) or **Back to
  default**. Editing a service email shows it in the live preview. "Reset all
  emails" also resets this section.
- **Resolution, part by part:** the service's text when set, else the
  default. A part left equal to the default is not stored, so it keeps
  following the default. Entries for a service no longer on the list are
  kept but never used.
- **Storage:** `lead_messages.by_service`, `sms.by_service`,
  `automation.ai.by_service` in `txn_settings` (field type `by_service`):
  `{category: {kind: {part: text}}}` for email, `{category: {kind: text}}`
  for texts and AI. Unknown kinds/parts dropped; each text is checked like
  its default (length, one line, placeholders, `{link}` / `{time}` / ...
  where required).
- **Defaults** (config): Roof replacement link / reminder / final email and
  booking-link / reminder / final text ask for the property address and any
  roofing, insurance or inspection report (ROOFR / EagleView; requirements
  A4-A6). Cancellation and reschedule wording from requirements §9.2/9.3.
  New placeholders `{appointment_date}` `{appointment_time}`
  `{property_address}` (`{appointment}` still works).
- **Code:** `Support\Contact\ServiceTemplates::email($kind, $category)`
  (part => raw template), `::sms($kind, $category)`, `::ai($kind, $category)`.
  `BookingEmail::texts()` / `smsText()` and `ReplyBookingEngine` use them by
  the lead's category. `BookingEmail::appointmentChange('cancelled'|'rescheduled',
  $person, $lead, ['starts_at' => ..., 'property_address' => ...])` returns
  `subject`, `html`, `text`, `sms` and `data` (for `BookingEmail::send()`);
  it sends nothing.
- Check: `php tests/service-templates-check.php`.

### Lead stages and worker emails

The stages (migrations `2026_11_05_000100_add_txn_lead_stages`,
`2026_11_08_000100_create_roof_replacement_pipeline` and
`2026_11_18_000200_txn_pipeline_v2`), in board order:

| Stage | Code | Set by |
| --- | --- | --- |
| Raw Lead | `new` | import; lead check passed |
| Needs Review | `needs-review` | lead check found a problem |
| Waiting for Roof Report *(roof pipeline)* | `waiting-roof-report` | lead check: roof replacement |
| Roof Report Received *(roof pipeline)* | `roof-report-received` | staff, once the report is attached |
| Contacted | `contacted` | booking link sent |
| Appointment Scheduled | `appointment-set` | Cal.com booking or reschedule |
| Canceled | `appointment-canceled` | Cal.com cancellation |
| Visit Done | `prospect` | staff |
| Estimate Sent | `negotiation` | staff |
| Won - Job Sold | `won` | staff |
| Monthly Emails | `monthly-emails` | follow-ups ran out with no booking (hand-over hour, default 96h) |
| Lost | `lost` | staff (later: the customer unsubscribes from the monthly email) |

**Stage rules (roles).** Since migration `2026_11_19_000100_create_txn_stage_roles`
the automation finds its stages by **role**, not by name or code
(`Support\Contact\StageRoles`, table `txn_stage_roles`). Roles: New lead, Needs
review, Waiting for roof report, Roof report received, Contacted, Appointment
scheduled, Canceled, Monthly emails; Won and Lost stay Krayin's closing stages (by code). Admins
add, remove, rename and reorder stages in Settings > Pipelines and give roles in
**Settings > TXN Settings > Stage rules** (one stage per role per pipeline;
Waiting for roof report marks the roof pipeline). A stage without a role is
never touched by the automation. A role no stage holds makes that move skip,
and the screen warns about it (also about stages sharing a position, which
hides a board column). Every change is logged in `txn_settings_log`.
Permissions: `settings.txn.stage_rules` (view) and `.edit` (save).

Codes are the old ones (v2 only renamed stages). v2 removed Pre-Qualified and Krayin's
Follow Up (their leads → Raw Lead) and Appointment Rescheduled / Appointment
Confirmed (→ Appointment Scheduled), and moved open leads with the "Needs
review" tag to Needs Review. Every stage and every moved lead was saved first
(tables `txn_stage_snapshots` and `txn_stage_moves`), so rolling the migration
back restores the old stages and puts back each lead that hasn't moved since.

Roof replacement can't be booked before the roof report, so roof leads live
in their own **Roof Replacement** pipeline (same codes, plus the two roof
stages). On the Leads board switch pipelines with Krayin's pipeline selector.
A lead whose service is corrected away from roof replacement goes back to the
default pipeline's Raw Lead. The roof pipeline is found by its stage code, so
it can be renamed in Settings.

`Support\Contact\LeadStageService` moves the person's leads, never won or lost
ones (by stage code, within the lead's own pipeline unless noted):

| Event | Stage |
| --- | --- |
| Lead check found a problem | Needs Review, only from Raw Lead or Waiting for Roof Report |
| Lead check passed after a fix | Raw Lead, only from Needs Review |
| Lead check: roof replacement | Roof Replacement pipeline → Waiting for Roof Report, only from Raw Lead or Needs Review |
| Lead check: roof-pipeline lead whose service is no longer roof replacement | Default pipeline → Raw Lead |
| Booking link emailed (not when sending failed) | Contacted, only from Raw Lead, Needs Review, Roof Report Received, Canceled or Monthly Emails |
| Booking synced for the first time, or moved to another time | Appointment Scheduled |
| Booking cancelled | Canceled |
| Follow-ups ran out | Monthly Emails, only from Contacted |

Visit Done, Estimate Sent and Won are set by staff on the board (Cal.com
visits are read-only in Krayin). Each move is written to the lead's history
("Updated Stage : A → B", with the time), since Krayin logs stage changes made
in its UI but not ones made in code; the v2 migration's own moves are logged
in `txn_stage_moves` instead.

`Support\Contact\WorkerVisitNotifier` emails the workers (their roster email)
after the sync saves the change: booked → the assigned worker; moved → the
worker gets the new time and the old one, and when the new time is another
worker's, the old worker is told it is off their schedule and the new worker
gets "New visit"; cancelled → the assigned worker. A booking already cancelled
when first seen emails nobody. Emails go through Krayin's mail transport, so
the mail guard below applies (worker emails are `@test.invalid`, so they are
logged as not sent while testing). A failed email is logged and doesn't stop
the sync. Changing a visit's worker in Krayin sends no email.

Cal.com-sourced activities are read-only in Krayin except for worker
assignment. Changing the assigned worker is stored as a local override and is
preserved during booking sync; it does not change the Cal.com booking or email
the customer. These activities cannot be deleted or marked done from Krayin.
Customer rescheduling and cancellation remain in Cal.com. The visit's menu
(Person and Lead pages) has **Cancel booking**, which only opens a dialog saying
how: the customer's Cal.com confirmation email or Bookings in Cal.com, then
"Sync Cal.com bookings". Deleting, marking done or editing such a visit
(including bulk actions on the Activities list) is refused with the same
explanation (`ActivityController::CALCOM_CANCEL_MESSAGE`). The separate
internal-appointment cancellation workflow is not part of this change.

Krayin isn't reachable from the internet, so Cal.com webhooks can't reach it,
and the sync is manual by decision (no background job). Bookings come in when
someone clicks **Sync Cal.com** in the top bar (every page) or **Sync Cal.com
bookings** (Person page, Workers list, a worker's Schedule;
`Http\Controllers\Contact\CalcomSyncController`, route
`admin.contacts.calcom_sync`, needs the Persons "view" permission) or runs
`php artisan calcom:sync-bookings`. Until then a new, moved or cancelled booking
is not in Krayin: no visit, no stage change, no worker email. The buttons and
the command share a lock, so two syncs never run at once. Copy
`routes\console.php` to `/var/www/laravel-crm/routes/console.php`.

Run artisan in the container as `www-data`
(`docker exec -u www-data krayin-container php /var/www/laravel-crm/artisan ...`):
cache files and folders created by root can't be written by PHP-FPM, and the
button then fails with a 500 ("Permission denied" in `laravel.log`). Optional environment values:
`CALCOM_SYNC_LOOKBACK_DAYS` (default 30) and `CALCOM_ACTIVITY_USER_ID`, the
owner used when the person has no sales owner (default 1).

The Cal.com API key is read from the Laravel environment through
`config\calcom.php`; never put the key in this patch or browser code. Copy that
config file to `/var/www/laravel-crm/config/calcom.php`, then configure
`CALCOM_API_KEY` in the container (the time zone is set in Settings > TXN Settings > Service area & scheduling)
environment. Clear Laravel's config cache after changing environment values.
Customer link creation and email are disabled by default. For a one-contact
test, set `CALCOM_ALLOW_CUSTOMER_EMAIL=true`,
`CALCOM_TEST_PERSON_ID=<person-id>`, and
`CALCOM_TEST_RECIPIENT_EMAIL=<exact-stored-email>` in the Krayin environment.
The server checks all three and uses a cache-backed single-attempt guard.
Krayin's SMTP settings must also be capable of sending mail. If sending fails
after Cal.com creates the event, the link is shown on the Person page for
manual copying.

### AI replies (customer writes by Yelp, email or text)

**The AI sends times and books the time a customer picks** (booking by the AI
switched back on 2026-12-09; from 2026-12-02 to then a chosen time waited for
an admin). A customer who writes before
being offered times gets times and a link (`offerFirstTimes`); any message
asking for times (intent `wants_times`: "when are you available?", "none of
these work", "sorry I was busy") gets a **new link with fresh times**, the
older link is shut off (`LinkRenewer`) and the follow-up cycle starts again
from the new link. A **chosen time** is booked by the AI with no person in
between (`chose`): details the booking page needs are asked for first
(template "details needed", at most `max_detail_asks` times); then the customer
gets **"please confirm"** with the time and every detail the booking will use
(template `confirm_booking`, column `calcom_booking_links.ai_confirm_sent_at`),
and the AI books only when they say yes (intent `confirm`, or the same time
named again). A correction or another offered time sends "please confirm"
again; a plain no goes to a person; a time taken before the yes gets fresh
times in a new link. Setting "Ask the customer to confirm the time and details
before booking" (`automation.ai.confirm_before_booking`, on) off = booked as
soon as the time and details are known (since 2026-12-09). Everything else (questions,
reschedule/cancel, anything unclear, a booking that failed) goes to **Human Review Needed** (sidebar;
route `admin.leads.ai_reviews`, permission `ai_reviews`, formerly "AI
reviews"), where an admin can also book a time (Approve). That page
also lists **new leads with a problem** (Needs review stage, with the lead
check's reason; `Support\Contact\HumanReview`). The sidebar item shows how
many wait (replies + Needs review leads), lead cards on the Leads board whose
reply waits get a **Needs reply** tag, and the staff email "A customer reply
needs a human" is ticked by default. **AI guard** (Safety,
`txn.guard_ai_booking`, on by default): the AI sends and books nothing except
for the test contacts (`calcom.test_person_ids`); every message goes to Human
Review Needed with what the AI would have done (a chosen time: Approve). The AI
no longer counts rounds (`max_rounds` is unused; new times always come in a new
link). The description below is the earlier behaviour, kept for reference; the
"Picks an offered time" part applies again.

Instead of clicking the booking link, a customer can answer "the second one",
"Tuesday at 11 works" or "none of these work" on Yelp, by email or by text.
`Support\Ai\ReplyBookingEngine` (queue job `HandleCustomerReply`) handles each
customer message that the Yelp, Email replies and Incoming texts intakes save,
**only** when the customer has an open (not yet booked) booking link:

- **The AI only classifies** (`ReplyClassifier`): one call per message with the
  numbered offered times, the details still needed and the first
  `max_chars` characters of the message; it returns intent / choice /
  confidence / details as strict JSON. A choice outside the offered times or an
  unknown detail is thrown away. Nothing the AI writes is ever sent: every
  message to the customer is a template (Automation > AI reply booking).
- **Picks an offered time** → details the booking page asks for (phone,
  address fields; from Cal.com's event type) and not stored on the contact are
  asked for (template "details needed", at most `max_detail_asks` times), then
  the time is booked through the Cal.com API (`CalcomBookingLinkService::createBooking`),
  synced into Krayin at once (`CalcomBookingSyncService::upsert`: activity,
  worker, stage, answers saved on the contact), the other times are removed
  from the link, and the confirmation goes out on the same channel.
- **None of the times work** → a new set from `SlotSuggestionService` (earlier
  times left out) replaces the times on the same link; `max_rounds` sets in
  all (3 × 3 = 9 times by default). A chosen time taken in the meantime gives
  new times without counting a round.
- **AI booking guard** (Safety, `txn.guard_ai_booking`, on by default): on =
  every booking waits on **Leads > AI reviews** for an admin (**Book this time**
  / **Mark handled**; the admin can change the time and the details); off =
  booked at once. Whatever the guard: low confidence, AI or Cal.com failure,
  questions, reschedule/cancel, out of rounds, details still missing, no free
  times, the daily AI limit (`daily_limit_per_lead`) → AI reviews, with the
  reason; staff are notified (staff event "A customer reply needs an admin").
- Provider: OpenAI (default `gpt-4o-mini`) or Anthropic (default
  `claude-haiku-5-5`), switchable with the model on the Automation screen; the
  API keys (with a Test button) are on Connections > AI provider. A
  ChatGPT subscription does not include API access: the key is from
  platform.openai.com. Every channel's guard still applies to the answers.
- Events (Event log, group "AI replies"): `ai_reply_read`, `ai_booked`,
  `ai_new_times`, `ai_details_asked`, `ai_confirm_asked`, `ai_review_created`, `ai_review_decided`.
- Check: `tests/ai-reply-check.php` (AI, Cal.com and Geocodio faked, rolled back).
