# Manual test plan (before delivery)

Tick each box as you go. Each test says what to do (**Do**) and what you
should see (**Expect**). If something differs, write down the page, what you
did and a screenshot.

**Rules for the whole test**
- Keep every guard **on** (Settings > TXN Settings > Safety): only the test
  email address, test phone and test Yelp chats may receive anything.
- Use only the demo leads (DEMO-1, DEMO-2, DEMO-3) and contacts whose email is
  the test address. Never add a real customer as an activity participant
  (Krayin emails participants).
- Test on the office address **and** on the public address
  (the Cloudflare https address). Test the worker pages on a **phone**.
- Before starting: `./scripts/deploy.sh` finished with every automatic check
  passing (it prints "N checks, N passed, 0 failed" per file).

---

## J. Journey test: one Yelp lead from arrival to the end

Do this first. One test lead goes through every step a real Yelp lead can
take. Sections 0–15 below then check each feature on its own.

**The test lead.** Use a Yelp chat that is on the test list (Settings > Safety
> Yelp replies), e.g. Whalter's chat. Create a new lead in Krayin:
- title: `Gutter cleaning [TXN-YELP-<that chat's Yelp lead id>]` (the tag is
  what makes Krayin treat it as a Yelp lead and find its chat);
- contact: Whalter (email = the test relay address, phone = the test phone);
- address inside the service area; pipeline stage **Raw Lead**.
Write the lead's number here: ______

### J0. Before you start
- [ ] Deploy finished (`git pull && ./scripts/deploy.sh`, PHP-FPM reloaded),
      every check passed.
- [ ] Safety: every guard **on**; the test chat id is in **Yelp replies**; the
      test relay address is in the email list; the test phone in the SMS list.
- [ ] Automation > Yelp messages: **receiving on**, **replies on**, reply Zap
      address filled, **"Send automatic replies in the Yelp chat" on**.
- [ ] Automation: **master switch on**, **Email engine on** (with reminder,
      final, monthly hand-over), SMS engine as wanted, **AI reply booking on**
      with the AI booking guard on.
- [ ] Follow-ups > **STOP replies**: on; confirmation **on** for this test.
- [ ] Bulk emails > Monthly email > **Yelp leads: "In the Yelp chat"**.
- [ ] Open the Yelp chat on a phone or in Yelp's inbox, so you can see what
      the customer sees.

### J1. The lead arrives
- [ ] Press **Check new leads**. Expect: the lead stays in Raw Lead (no
      "Needs Review" tag); event log "checked … leads".
- [ ] Open the lead. Expect: the page loads fully. The activity list shows,
      with no endless spinner (fixed in a49a026), plus the Events card,
      Appointments card, Yelp chat button and "Open in Maps".

### J2. Booking link goes out
Either let the **Email engine** send it on its own (lead in Raw Lead, engine
on), or press **Send link** on the lead (create the link, then send).
- [ ] Expect in **Yelp**: a message with the booking link. The wording is the
      "Booking link" text on Settings > Emails > Text messages.
- [ ] Expect in Krayin: success message "sent in the Yelp chat"; event log
      "Sent the booking link to … : in the Yelp chat"; lead → **Contacted**.
- [ ] Expect: **no email** at the relay address for this step.
- [ ] If the event log says **"Yelp chat: … so by email"**, the text after
      "Yelp chat:" is the reason (off / blocked / no_hook / failed). Fix it
      and run J2 again.
- [ ] Leads > **Scheduled Follow Ups** lists the 24 h reminder, the 72 h final
      and the 96 h move to Monthly Emails for this lead.

### J3. Customer replies with a question
- [ ] In Yelp, as the customer, write "what times do you have next week?".
- [ ] Expect: the message shows in Leads > Yelp messages and on the lead
      within seconds; the AI sends new times + a new link **in the chat**
      (or puts it in Human Review Needed, depending on the AI settings).
- [ ] Write "do you clean pools?". Expect: **Human Review Needed**, nothing
      sent by the AI.

### J4. Follow-ups (no booking yet)
- [ ] Scheduled Follow Ups > **Send now** on the 24 h reminder. Expect: the
      reminder with a new link **in the Yelp chat**; the old link no longer
      opens.
- [ ] **Send now** on the 72 h final. Expect: the final message in the chat
      (no link).

Now split. Do **J5** first, then reset the lead (move it back to Raw Lead,
cancel the visit) and do **J6**, then **J7**.

### J5. Path A: the customer books
- [ ] Open the latest link and book a time.
- [ ] Expect (webhook, or "Sync Cal.com"): lead → **Appointment Scheduled**;
      booking confirmation **in the Yelp chat**; remaining follow-ups
      cancelled ("Customer booked"); the worker gets their notice; the visit
      shows on Workers Schedules and Routes.
- [ ] Visit reminder on and booked 4+ days ahead: a "Visit reminder" row
      appears; **Send now** → "we're coming" message in the chat.
- [ ] Staff **Reschedule** the visit → customer told in the chat; **Cancel**
      → customer told in the chat.
- [ ] Worker (phone, My work): open the visit, **Mark done**, add a note and a
      photo.

### J6. Path B: the customer never books → Monthly Emails
- [ ] Send the link again (J2), then on Scheduled Follow Ups **Send now** on
      the 96 h step. Expect: lead → **Monthly Emails** (not Lost); nothing
      sent to the customer.
- [ ] Leads > Bulk emails > **Send monthly email**. Expect: the monthly
      message **in the Yelp chat** as plain text (subject, text, button link,
      then "Reply STOP if you don't want these messages."); the send's list
      shows the lead "In the Yelp chat"; a "Monthly email sent" note on the
      lead.
- [ ] Set Monthly email > Yelp leads to **"Don't send to Yelp leads"**, send
      again (next month, or cancel the first). Expect: the lead **skipped**
      with "Yelp lead: the monthly email is off for Yelp leads".
- [ ] Set it to **"By email"**. Expect: an email to the relay address. See J9
      for whether Yelp shows it.

### J7. The customer writes STOP
- [ ] With the lead in Contacted (follow-ups running) or Monthly Emails, write
      **STOP** in the Yelp chat.
- [ ] Expect within seconds: event log "… replied STOP (Yelp chat): follow-ups
      stopped …, N address(es) unsubscribed, 1 lead(s) marked Lost,
      confirmation sent in the Yelp chat"; lead → **Lost** with reason
      "Customer replied STOP"; a note on the lead; pending rows on Scheduled
      Follow Ups cancelled; the address on Bulk emails > Unsubscribed
      ("Replied STOP"); **no AI answer**; one confirmation message in the
      chat.
- [ ] **"please don't stop"** in the chat does **nothing** of the above.
- [ ] **STOP with a booked visit** (do J5, then write STOP): the lead stays
      Appointment Scheduled with a note "please check with the customer";
      follow-ups and reminders stopped; staff notified.
- [ ] **Undo**: Bulk emails > Unsubscribed > remove the address; move the lead
      back by hand. Expect: monthly email reaches it again.
- [ ] Switch STOP replies **off** and write STOP again: treated like any
      message (goes to the AI / Human Review). Switch it back on.

### J8. The same journey for an Angi lead (short)
- [ ] New lead with `[TXN-ANGI-…]` in the title, contact with the test email.
- [ ] Booking link, follow-ups and confirmation arrive **by email** (and SMS
      if a phone is set), never in a Yelp chat.
- [ ] Reply STOP **by email** (email replies running). Same result as J7,
      "(email reply)"; no confirmation sent by email.
- [ ] Monthly email goes **by email** whatever the Yelp setting says.

### J9. Email to a Yelp relay address (one-time check)
- [ ] Send one email from the Krayin sender (`help@msd365support.com`) to the
      test relay address.
- [ ] Expect: it shows in the Yelp chat. **If it doesn't**, Yelp only accepts
      the address registered on the Yelp business account: either add the
      sender there, or keep Yelp leads on the Yelp chat only (Monthly email >
      Yelp leads: "In the Yelp chat" or "Don't send").

### J10. Clean up
- [ ] Switch off what was switched on only for the test (engines, AI,
      confirmation), as agreed with the client.
- [ ] Delete or rename the test lead ("TEST").

---

## 0. Start-up

- [ ] **Login works on both addresses.**
      Do: sign in at the office address, then at the public https address.
      Expect: the dashboard opens; the leads board loads (not empty because of
      a blocked request).
- [ ] **No red/amber bar on the dashboard** unless a service really has no key
      or is failing. Expect: any bar names the service and the problem.
- [ ] **Every sidebar item opens** without an error: Dashboard, Leads, Workers
      Schedules, Workers Routes, Yelp messages, SMS messages, Scheduled Follow
      Ups, Bulk emails, Human Review Needed, Mail, Activities, Contacts
      (Persons, Workers, Workers chat), Settings.
- [ ] **Dark mode**: switch it on (profile menu) and open the TXN pages
      (settings, Bulk emails, Yelp messages, My work). Expect: everything
      readable, no white boxes with white text.

## 1. Roles and permissions

- [ ] **Administrator** sees every item above.
- [ ] **Office role** (a non-admin user): opens leads and appointments, but has
      **no** Reschedule / Cancel buttons on an appointment, and opening those
      addresses directly gives "not allowed".
- [ ] **Worker login** (Contacts > Workers > Edit > Login account): after
      signing in, the sidebar shows **only My work**; typing /admin/leads in the
      address bar is refused; the dashboard sends them to My work.
- [ ] **Customize sidebar** (bottom of the sidebar): reorder and hide items,
      save. Expect: applied for that user only; Settings can never be hidden;
      "Reset to standard" restores it.

## 2. TXN Settings (each screen opens and saves)

For each screen: open it, change one value, save, reload. Expect: the value is
kept, a success message shows, and the change is listed with your name.
Then press "Reset" for that value. Expect: back to the default.

- [ ] Company & sender (company name, rep name, phones, colour)
- [ ] Services (add one with keywords; it is used by the lead check)
- [ ] Service area & scheduling (centre address, radius, slot times, time zone
      needs the confirm box)
- [ ] Working hours & holidays
- [ ] Follow-ups (hours; a reminder after the final email is refused)
- [ ] Emails (each email's preview updates; an unknown {placeholder} is refused)
- [ ] Bulk emails
- [ ] Connections (locked until "Edit keys"; a saved key shows only "ends …")
- [ ] Mailboxes
- [ ] Safety (turning a guard off needs SEND TO CUSTOMERS typed; a banner shows
      while it is off; turn it back on)
- [ ] Automation (each switch saves and shows in the event log)
- [ ] Stage rules (a role on two stages is refused)

## 3. Leads

- [ ] **Import leads (CSV)** with 3 rows: one good gutter lead, one unknown
      service, one without email. Expect: good → Raw Lead; the other two →
      Needs Review with a tag saying why.
- [ ] **Fix and re-check**: correct the Needs Review lead, press "Check new
      leads". Expect: moves to Raw Lead, tag removed.
- [ ] **Roof replacement lead** goes to the Roof pipeline, "Waiting for Roof
      Report".
- [ ] **Out-of-area address** → Needs Review ("… mi from …").
- [ ] **Leads board sort** (newest, oldest, name A–Z, Z–A) and paging: no
      duplicates between pages.
- [ ] **Lead page** shows the Events card, Appointments card, Yelp chat button
      (Yelp leads), and "Open in Maps".

## 4. Booking link and Cal.com

- [ ] **Send booking link** to DEMO-1 (an Angi or non-Yelp lead; a Yelp lead
      gets it in the Yelp chat, see J2). Expect: email at the test address with
      times in the company time zone, a "Choose your time" button; lead →
      Contacted; copy in Mail > Sent on the lead.
- [ ] **Book a time** through that link. Expect (after the webhook or "Sync
      Cal.com"): lead → Appointment Scheduled; confirmation email with date,
      time and address; worker gets their text/notification; the visit shows on
      Workers Schedules and Workers Routes.
- [ ] **Reschedule in Cal.com** → stays Appointment Scheduled, new time shown.
- [ ] **Cancel in Cal.com** → lead Canceled, cancellation email.
- [ ] **New link after a cancellation** → back to Contacted, old link shut off.

## 5. Booking from Krayin (manual)

- [ ] **Book** from the lead's Appointments card with a suggested time.
      Expect: booked in Cal.com and Krayin, shows on the schedule and map.
- [ ] **Same worker, same time again** → refused ("already booked");
      **Book anyway** books it.
- [ ] **Outside working hours** (e.g. 8 PM) → the live check warns.
- [ ] **Reschedule** (admin): needs a reason; customer told (text / Yelp chat /
      email for Krayin-only bookings); history kept on the visit.
- [ ] **Cancel** (admin): refused unless CANCEL is typed; then "Cancelled:" in
      the title, customer told.

## 6. Workers, hours, holidays

- [ ] **Worker start address**: "Check address" places the map pin correctly.
- [ ] **Company hours with a lunch break**: no times offered inside the break.
- [ ] **Holiday** (one day and a two-day range, and a yearly one): no times
      offered on those days; a worker's own changed day still works.
- [ ] **Part-day time off** removes only that slot.
- [ ] **Delete worker**: allowed for an unused worker; refused (with the
      reason) for one with a visit or an open booking link.
- [ ] **Workers Routes**: each stop has "Open in Maps".

## 7. Follow-ups (Email engine on)

Switch on Automation: master switch + Email engine.

- [ ] **New ready lead** (DEMO-2) → link sent automatically, lead Contacted.
- [ ] **Scheduled Follow Ups** lists the reminder (24 h), final (72 h) and the
      move to Monthly Emails (96 h) with exact times.
- [ ] **Send now** on the reminder → email arrives, row "Sent"; never twice.
- [ ] **Change time** on a row → moved; the event log says so.
- [ ] **Customer books** → remaining rows cancelled with the reason.
- [ ] **Hand-over step (Send now on "Monthly emails")** → lead moves to
      **Monthly Emails** (not Lost); nothing is sent to the customer.
- [ ] **Stop follow-ups** (Waiting for booking page) → pending rows cancelled.
- [ ] Switch the Email engine **off** again at the end.

## 8. "We're coming" visit reminder

- [ ] Automation: Email engine + **Visit reminder** on.
- [ ] Book DEMO-1 4+ days ahead. Expect: a **Visit reminder** row on Scheduled
      Follow Ups, due 24 h before; event log "Scheduled the visit reminder".
- [ ] **Send now** → "we're coming" email with day, time and address.
- [ ] Move the visit → reminder moves. Cancel it → reminder cancelled.
- [ ] Book one for tomorrow → no reminder ("booked less than 48 hours before").
- [ ] Switch Visit reminder off at the end.

## 9. Customer replies

- [ ] **Yelp message in** (from an allowed test chat): appears in Leads > Yelp
      messages live (no refresh), red count in the sidebar, on the lead card.
- [ ] **Reply from Krayin** in an allowed chat → "waiting for Yelp", then
      "Seen in Yelp" when Yelp's copy comes back.
- [ ] **Email reply** to a booking email (from the test address) → appears in
      Mail > Inbox, on the lead, unread count in the sidebar.
- [ ] **Customer writes first** (no times offered yet) → times + link sent back
      on the same channel.
- [ ] **Customer picks a time** ("2" / "Tuesday 11") with the AI booking guard
      on → waits in **Human Review Needed**; **Approve** books it and sends the
      confirmation in the same thread.
- [ ] **A question** ("do you do pools?") → Human Review Needed, nothing booked.
- [ ] **SMS messages**: page opens (receiving is built but Twilio still points
      at TXNHome — skip the live test unless switched over).

## 10. Worker portal (on a phone)

- [ ] **Day / Week / Route / Full schedule** show only that worker's visits.
- [ ] **Visit page**: customer, phone (tap to call), gate code / notes, Open in
      Maps (picks Google/Apple/Waze on the phone).
- [ ] **Mark done**, **Undo**, **Add note**.
- [ ] **Can't finish** ("Other" needs a note) → posted in the worker's chat;
      staff see it on the appointment and in Workers chat.
- [ ] **Photos & files**: upload a phone photo (3+ MB) and a PDF from the
      visit page; both show on the **lead page > Files** card and on the
      appointment page; another worker can't open them. Delete one you added.
- [ ] **Lead page > Files**: the office adds a Word file and a PDF; the worker
      on that lead's visit sees and opens them but can't delete them; the
      office deletes one.
- [ ] **Chat**: worker writes → admin sees a red count in the sidebar; admin
      answers → worker gets a text with the link and a count on Chat.
- [ ] **Bell**: worker is told about a new / moved / cancelled visit; opening
      one goes to the right page; "Mark all read".
- [ ] Another worker's visit address typed in the browser → refused.

## 11. Notifications for staff

- [ ] **Bell** in the top bar: new visits, cancellations, "Can't finish"
      reports; opening one goes to the appointment and marks it read.
- [ ] **Red counts in the sidebar** update by themselves within ~10 s (Workers
      chat, Yelp messages, SMS messages, Mail, Human Review Needed).

## 12. Bulk emails

Bulk emails settings: postal address filled, public address
the public https address, Bulk email on.

- [ ] **Import** a list (test address + a fake + "not-an-email" + a duplicate)
      → "2 added, 1 invalid, 1 duplicate".
- [ ] **Template**: Preview shows name, button, postal address, Unsubscribe;
      **Send test** arrives.
- [ ] **Send** → confirm screen counts → test address Sent, fake Skipped
      (guard), send Done; pace ~15 a minute.
- [ ] **Unsubscribe link** (open on a phone, off the office Wi-Fi) → "Are you
      sure?" → **Cancel** = still subscribed; **Yes** = "sad to see you go";
      address on Bulk emails > Unsubscribed.
- [ ] **Send again** → that address skipped "Unsubscribed". **Unblock** it.
- [ ] **Reply STOP** (needs email replies running) → unsubscribed "Replied
      STOP", open leads Lost, follow-ups stopped (any time, not only after a
      bulk email; see J7); "please don't stop" does nothing.
- [ ] **Monthly email**: DEMO-1 in Monthly Emails → Send monthly email → note on
      the lead; unsubscribing moves DEMO-1 to Lost. Yelp leads follow
      "Monthly email: Yelp leads" (chat / email / don't send; see J6).
- [ ] **Stop** and **Resume** a running send.

## 13. Safety guards (prove nothing escapes)

- [ ] With every guard on, send a booking link to a contact whose email is
      **not** the test address. Expect: blocked, logged "blocked by the email
      guard", nothing received.
- [ ] Same for SMS (number not allowed) and Cal.com (not a test contact).
- [ ] Event log shows each block with the reason.

## 14. Event log, health, export

- [ ] **Leads > Event log**: filters work; **CSV export** downloads.
- [ ] **Service health**: Connections shows each service as OK / No key / Not
      working with the real error; "Test" buttons work (Twilio test sends no
      SMS).

## 15. Handover checks (do last)

- [ ] Real keys only on the server `.env` / Connections — none in the GitHub
      repo.
- [ ] The client has their own admin account; personal test accounts removed
      or disabled.
- [ ] Demo leads, demo contacts, test lists and test templates removed (or
      clearly named "TEST").
- [ ] Guards: decide with the client when each is switched off (Safety), and
      who may do it.
- [ ] Backups: last nightly backup exists; off-site copy target set; restore
      test passed.
- [ ] Public address works from outside the office (login page and an
      unsubscribe link).
- [ ] Microsoft 365 app secret expiry date written down (sending stops when it
      expires).
