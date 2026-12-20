<?php

return [
    [
        'key' => 'dashboard',
        'name' => 'admin::app.layouts.dashboard',
        'route' => 'admin.dashboard.index',
        'sort' => 1,
    ], [
        'key' => 'leads',
        'name' => 'admin::app.acl.leads',
        'route' => 'admin.leads.index',
        'sort' => 2,
    ], [
        'key' => 'leads.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.leads.create', 'admin.leads.store'],
        'sort' => 1,
    ], [
        'key' => 'leads.view',
        'name' => 'admin::app.acl.view',
        // TXN: the lead's Files card opens files with this too (Lead\LeadFilesController).
        'route' => ['admin.leads.view', 'admin.leads.files.show'],
        'sort' => 2,
    ], [
        'key' => 'leads.edit',
        'name' => 'admin::app.acl.edit',
        // TXN: adding and deleting files on the lead's Files card come with Edit.
        'route' => ['admin.leads.edit', 'admin.leads.update', 'admin.leads.mass_update', 'admin.leads.triage', 'admin.leads.triage_new', 'admin.leads.triage_review', 'admin.leads.import_csv', 'admin.leads.import_db', 'admin.leads.files.store', 'admin.leads.files.delete'],
        'sort' => 3,
    ], [
        'key' => 'leads.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.leads.delete', 'admin.leads.mass_delete'],
        'sort' => 4,
    ], [
        // TXN: Leads > Event log (PipelineEvents), with its CSV export.
        'key' => 'leads.event_log',
        'name' => 'Event log',
        'route' => ['admin.leads.event_log', 'admin.leads.event_log.export'],
        'sort' => 5,
    ], [
        // TXN: the "Reminders" sidebar shortcut. The page itself is open to every office user (own reminders only).
        'key' => 'reminders',
        'name' => 'Reminders (sidebar)',
        'route' => 'admin.reminders.go',
        'sort' => 2.05,
    ], [
        // TXN: Leads > Find & export (LeadFinderController): search leads by any field.
        'key' => 'leads.find',
        'name' => 'Find & export',
        'route' => 'admin.leads.find',
        'sort' => 5.5,
    ], [
        // CSV export, Copy emails, Add to a bulk list (that one also needs bulk_emails.edit).
        'key' => 'leads.find.export',
        'name' => 'Export, copy emails, add to a bulk list',
        'route' => ['admin.leads.find.export', 'admin.leads.find.emails', 'admin.leads.find.add_to_list'],
        'sort' => 1,
    ], [
        // TXN: Leads > Scheduled Follow Ups (follow-up schedule).
        'key' => 'leads.scheduled',
        'name' => 'Scheduled Follow Ups',
        'route' => ['admin.leads.scheduled'],
        'sort' => 6,
    ], [
        'key' => 'leads.scheduled.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.leads.scheduled.cancel', 'admin.leads.scheduled.send_now', 'admin.leads.scheduled.retime', 'admin.leads.waiting.stop'],
        'sort' => 1,
    ], [
        // TXN: Leads > Waiting for booking (actions use leads.scheduled.edit).
        'key' => 'leads.waiting',
        'name' => 'Waiting for booking',
        'route' => ['admin.leads.waiting'],
        'sort' => 7,
    ], [
        // TXN: Yelp messages (sidebar item, Leads > Yelp messages, the card on a lead).
        // Top-level so it can be a sidebar item (menu keys match these keys).
        'key' => 'yelp_messages',
        'name' => 'Yelp messages',
        'route' => ['admin.leads.yelp_messages', 'admin.leads.yelp_messages.stream'],
        'sort' => 2.3,
    ], [
        // TXN: typing replies under a Yelp chat (sent through the reply Zap).
        'key' => 'yelp_messages.reply',
        'name' => 'Reply',
        'route' => ['admin.leads.yelp_messages.reply'],
        'sort' => 1,
    ], [
        // TXN: texts with customers (sidebar item, Leads > SMS messages).
        'key' => 'sms_messages',
        'name' => 'SMS messages',
        'route' => ['admin.leads.sms_messages'],
        'sort' => 2.4,
    ], [
        // TXN: the "Scheduled Follow Ups" sidebar item. The page it opens still
        // needs the Scheduled Follow Ups permission under Leads.
        'key' => 'scheduled_follow_ups',
        'name' => 'Scheduled Follow Ups (sidebar)',
        'route' => 'admin.leads.scheduled.go',
        'sort' => 2.45,
    ], [
        // TXN: Leads > Bulk emails (BulkEmailsController): see lists, templates, sends.
        'key' => 'bulk_emails',
        'name' => 'Bulk emails',
        'route' => ['admin.leads.bulk_emails', 'admin.leads.bulk_emails.list', 'admin.leads.bulk_emails.template', 'admin.leads.bulk_emails.template.preview', 'admin.leads.bulk_emails.confirm', 'admin.leads.bulk_emails.send', 'admin.leads.bulk_emails.unsubscribed'],
        'sort' => 2.47,
    ], [
        // Start, stop and resume sends; test emails; the monthly email.
        'key' => 'bulk_emails.send',
        'name' => 'Send',
        'route' => ['admin.leads.bulk_emails.start', 'admin.leads.bulk_emails.monthly', 'admin.leads.bulk_emails.cancel', 'admin.leads.bulk_emails.resume', 'admin.leads.bulk_emails.template.test'],
        'sort' => 1,
    ], [
        // Lists (import), templates and the unsubscribed list.
        'key' => 'bulk_emails.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.leads.bulk_emails.lists.store', 'admin.leads.bulk_emails.lists.add', 'admin.leads.bulk_emails.lists.update', 'admin.leads.bulk_emails.lists.delete', 'admin.leads.bulk_emails.lists.remove_member', 'admin.leads.bulk_emails.template.create', 'admin.leads.bulk_emails.template.store', 'admin.leads.bulk_emails.template.update', 'admin.leads.bulk_emails.template.delete', 'admin.leads.bulk_emails.block', 'admin.leads.bulk_emails.unblock'],
        'sort' => 2,
    ], [
        // TXN: Human Review Needed (customer replies and new leads a person
        // has to handle; table txn_ai_reviews + leads in Needs review).
        'key' => 'ai_reviews',
        'name' => 'Human Review Needed',
        'route' => ['admin.leads.ai_reviews'],
        'sort' => 2.5,
    ], [
        // TXN: Approve (books in Cal.com) / Mark handled on an AI review.
        'key' => 'ai_reviews.decide',
        'name' => 'Approve or reject',
        'route' => ['admin.leads.ai_reviews.decide'],
        'sort' => 1,
    ], [
        // TXN: replying to a text conversation (SmsSender, SMS guard).
        'key' => 'sms_messages.reply',
        'name' => 'Reply',
        'route' => ['admin.leads.sms_messages.reply'],
        'sort' => 1,
    ], [
        // TXN: the "Schedules" / "Routes" sidebar items and header buttons.
        // The pages they open still need the Workers permission.
        'key' => 'worker_schedules',
        'name' => 'Workers Schedules',
        'route' => 'admin.contacts.workers.go_schedule',
        'sort' => 2.1,
    ], [
        'key' => 'worker_routes',
        'name' => 'Workers Routes',
        'route' => 'admin.contacts.workers.go_routes',
        'sort' => 2.2,
    ], [
        // TXN: customer appointments made, moved and cancelled in Krayin
        // (AppointmentController). Moving and cancelling are for admins:
        // only give those two to the Administrator role.
        'key' => 'appointments',
        'name' => 'Appointments',
        'route' => ['admin.appointments.show', 'admin.appointments.check', 'admin.appointments.suggest', 'admin.appointments.customers', 'admin.appointments.problem.handled', 'admin.appointments.files.show'],
        'sort' => 2.3,
    ], [
        // TXN: Workers chat (sidebar; Contact\WorkersChatController): one
        // conversation per worker with the office. Admins have it anyway.
        'key' => 'workers_chat',
        'name' => 'Workers chat',
        'route' => ['admin.workers_chat.index', 'admin.workers_chat.send', 'admin.workers_chat.stream'],
        'sort' => 2.35,
    ], [
        'key' => 'appointments.create',
        'name' => 'Book an appointment',
        'route' => ['admin.appointments.create', 'admin.appointments.store'],
        'sort' => 1,
    ], [
        'key' => 'appointments.reschedule',
        'name' => 'Reschedule (admins only)',
        // Checked in AppointmentController (a real 403), not by route: Krayin's
        // route check would show its error page with status 200.
        'route' => [],
        'sort' => 2,
    ], [
        'key' => 'appointments.cancel',
        'name' => 'Cancel (admins only)',
        'route' => [],
        'sort' => 3,
    ], [
        // TXN: My work, the worker portal (Portal\MyWorkController): the
        // logged-in worker's own day, week and route. Role "Worker" has only
        // these keys (Support\Portal\WorkerPortal::PERMISSIONS).
        'key' => 'my_work',
        'name' => 'My work',
        'route' => ['admin.my_work.index', 'admin.my_work.week', 'admin.my_work.route', 'admin.my_work.schedule', 'admin.my_work.chat', 'admin.my_work.chat.send', 'admin.my_work.chat.stream', 'admin.my_work.chat.unread'],
        'sort' => 2.6,
    ], [
        'key' => 'my_work.visits',
        'name' => 'Visit details',
        'route' => ['admin.my_work.visits.show', 'admin.my_work.files.show'],
        'sort' => 1,
    ], [
        'key' => 'my_work.visits.update',
        'name' => "Mark done, Can't finish, notes, files",
        'route' => ['admin.my_work.visits.done', 'admin.my_work.visits.notes', 'admin.my_work.visits.problem', 'admin.my_work.visits.files', 'admin.my_work.files.delete'],
        'sort' => 1,
    ], [
        'key' => 'quotes',
        'name' => 'admin::app.acl.quotes',
        'route' => 'admin.quotes.index',
        'sort' => 3,
    ], [
        'key' => 'quotes.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.quotes.create', 'admin.quotes.store'],
        'sort' => 1,
    ], [
        'key' => 'quotes.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.quotes.edit', 'admin.quotes.update'],
        'sort' => 2,
    ], [
        'key' => 'quotes.print',
        'name' => 'admin::app.acl.print',
        'route' => 'admin.quotes.print',
        'sort' => 3,
    ], [
        'key' => 'quotes.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.quotes.delete', 'admin.quotes.mass_delete'],
        'sort' => 4,
    ], [
        'key' => 'mail',
        'name' => 'admin::app.acl.mail',
        'route' => 'admin.mail.index',
        'sort' => 4,
    ], [
        'key' => 'mail.inbox',
        'name' => 'admin::app.acl.inbox',
        'route' => 'admin.mail.index',
        'sort' => 1,
    ], [
        'key' => 'mail.draft',
        'name' => 'admin::app.acl.draft',
        'route' => 'admin.mail.index',
        'sort' => 2,
    ], [
        'key' => 'mail.outbox',
        'name' => 'admin::app.acl.outbox',
        'route' => 'admin.mail.index',
        'sort' => 3,
    ], [
        'key' => 'mail.sent',
        'name' => 'admin::app.acl.sent',
        'route' => 'admin.mail.index',
        'sort' => 4,
    ], [
        'key' => 'mail.trash',
        'name' => 'admin::app.acl.trash',
        'route' => 'admin.mail.index',
        'sort' => 5,
    ], [
        'key' => 'mail.compose',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.mail.store'],
        'sort' => 6,
    ], [
        'key' => 'mail.view',
        'name' => 'admin::app.acl.view',
        'route' => 'admin.mail.view',
        'sort' => 7,
    ], [
        'key' => 'mail.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.mail.update',
        'sort' => 8,
    ], [
        'key' => 'mail.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.mail.delete', 'admin.mail.mass_delete'],
        'sort' => 9,
    ], [
        'key' => 'activities',
        'name' => 'admin::app.acl.activities',
        'route' => 'admin.activities.index',
        'sort' => 5,
    ], [
        'key' => 'activities.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.activities.create', 'admin.activities.store'],
        'sort' => 1,
    ], [
        'key' => 'activities.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.activities.edit', 'admin.activities.update', 'admin.activities.mass_update'],
        'sort' => 2,
    ], [
        'key' => 'activities.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.activities.delete', 'admin.activities.mass_delete'],
        'sort' => 3,
    ], [
        'key' => 'contacts',
        'name' => 'admin::app.acl.contacts',
        'route' => 'admin.contacts.users.index',
        'sort' => 6,
    ], [
        'key' => 'contacts.persons',
        'name' => 'admin::app.acl.persons',
        'route' => ['admin.contacts.persons.index', 'admin.contacts.persons.columns.update'],
        'sort' => 1,
    ], [
        'key' => 'contacts.persons.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.contacts.persons.create', 'admin.contacts.persons.store'],
        'sort' => 2,
    ], [
        'key' => 'contacts.persons.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.contacts.persons.edit', 'admin.contacts.persons.update'],
        'sort' => 3,
    ], [
        'key' => 'contacts.persons.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.contacts.persons.delete', 'admin.contacts.persons.mass_delete'],
        'sort' => 4,
    ], [
        'key' => 'contacts.persons.view',
        'name' => 'admin::app.acl.view',
        'route' => [
            'admin.contacts.persons.view',
            'admin.contacts.persons.booking_link.create',
            'admin.contacts.persons.booking_link.send',
            'admin.contacts.calcom_sync',
        ],
        'sort' => 5,
    ], [
        'key' => 'contacts.workers',
        'name' => 'Workers',
        'route' => ['admin.contacts.workers.index', 'admin.contacts.workers.schedule', 'admin.contacts.workers.routes', 'admin.contacts.workers.check_address'],
        'sort' => 3,
    ], [
        'key' => 'contacts.workers.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.contacts.workers.create', 'admin.contacts.workers.store'],
        'sort' => 1,
    ], [
        'key' => 'contacts.workers.edit',
        'name' => 'admin::app.acl.edit',
        'route' => [
            'admin.contacts.workers.edit',
            'admin.contacts.workers.update',
            'admin.contacts.workers.time_off.edit',
            'admin.contacts.workers.time_off.update',
            'admin.contacts.workers.time_off.delete',
            'admin.contacts.workers.bookings.create',
            'admin.contacts.workers.bookings.store',
        ],
        'sort' => 2,
    ], [
        'key' => 'contacts.workers.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.contacts.workers.delete'],
        'sort' => 3,
    ], [
        // TXN: a worker's login account for My work (WorkerLoginController).
        'key' => 'contacts.workers.login',
        'name' => 'Login account',
        'route' => ['admin.contacts.workers.login.link', 'admin.contacts.workers.login.create', 'admin.contacts.workers.login.unlink'],
        'sort' => 4,
    ], [
        'key' => 'contacts.organizations',
        'name' => 'admin::app.acl.organizations',
        'route' => 'admin.contacts.organizations.index',
        'sort' => 2,
    ], [
        'key' => 'contacts.organizations.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.contacts.organizations.create', 'admin.contacts.organizations.store'],
        'sort' => 1,
    ], [
        'key' => 'contacts.organizations.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.contacts.organizations.edit', 'admin.contacts.organizations.update'],
        'sort' => 2,
    ], [
        'key' => 'contacts.organizations.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.contacts.organizations.delete', 'admin.contacts.organizations.mass_delete'],
        'sort' => 3,
    ], [
        'key' => 'products',
        'name' => 'admin::app.acl.products',
        'route' => 'admin.products.index',
        'sort' => 7,
    ], [
        'key' => 'products.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.products.create', 'admin.products.store'],
        'sort' => 1,
    ], [
        'key' => 'products.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.products.edit', 'admin.products.update'],
        'sort' => 2,
    ], [
        'key' => 'products.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.products.delete', 'admin.products.mass_delete'],
        'sort' => 3,
    ], [
        'key' => 'products.view',
        'name' => 'admin::app.acl.view',
        'route' => 'admin.products.view',
        'sort' => 3,
    ], [
        'key' => 'settings',
        'name' => 'admin::app.acl.settings',
        'route' => 'admin.settings.index',
        'sort' => 8,
    ], [
        'key' => 'settings.user',
        'name' => 'admin::app.acl.user',
        'route' => ['admin.settings.groups.index', 'admin.settings.roles.index', 'admin.settings.users.index'],
        'sort' => 1,
    ], [
        'key' => 'settings.user.groups',
        'name' => 'admin::app.acl.groups',
        'route' => 'admin.settings.groups.index',
        'sort' => 1,
    ], [
        'key' => 'settings.user.groups.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.groups.create', 'admin.settings.groups.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.user.groups.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.groups.edit', 'admin.settings.groups.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.user.groups.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.groups.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.user.roles',
        'name' => 'admin::app.acl.roles',
        'route' => 'admin.settings.roles.index',
        'sort' => 2,
    ], [
        'key' => 'settings.user.roles.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.roles.create', 'admin.settings.roles.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.user.roles.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.roles.edit', 'admin.settings.roles.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.user.roles.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.roles.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.user.users',
        'name' => 'admin::app.acl.users',
        'route' => 'admin.settings.users.index',
        'sort' => 3,
    ], [
        'key' => 'settings.user.users.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.users.create', 'admin.settings.users.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.user.users.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.users.edit', 'admin.settings.users.update', 'admin.settings.users.mass_update'],
        'sort' => 2,
    ], [
        'key' => 'settings.user.users.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.settings.users.delete', 'admin.settings.users.mass_delete'],
        'sort' => 3,
    ], [
        'key' => 'settings.lead',
        'name' => 'admin::app.acl.lead',
        'route' => ['admin.settings.pipelines.index', 'admin.settings.sources.index', 'admin.settings.types.index'],
        'sort' => 2,
    ], [
        'key' => 'settings.lead.pipelines',
        'name' => 'admin::app.acl.pipelines',
        'route' => 'admin.settings.pipelines.index',
        'sort' => 1,
    ], [
        'key' => 'settings.lead.pipelines.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.pipelines.create', 'admin.settings.pipelines.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.lead.pipelines.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.pipelines.edit', 'admin.settings.pipelines.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.lead.pipelines.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.pipelines.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.lead.sources',
        'name' => 'admin::app.acl.sources',
        'route' => 'admin.settings.sources.index',
        'sort' => 2,
    ], [
        'key' => 'settings.lead.sources.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.sources.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.lead.sources.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.sources.edit', 'admin.settings.sources.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.lead.sources.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.sources.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.lead.types',
        'name' => 'admin::app.acl.types',
        'route' => 'admin.settings.types.index',
        'sort' => 3,
    ], [
        'key' => 'settings.lead.types.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.types.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.lead.types.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.types.edit', 'admin.settings.types.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.lead.types.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.types.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.inventory',
        'name' => 'admin::app.acl.inventory',
        'route' => ['admin.settings.warehouse.index'],
        'sort' => 3,
    ], [
        'key' => 'settings.inventory.warehouse',
        'name' => 'admin::app.acl.warehouses',
        'route' => ['admin.settings.warehouse.index'],
        'sort' => 1,
    ], [
        'key' => 'settings.inventory.warehouse.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.warehouse.create', 'admin.settings.warehouse.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.inventory.warehouse.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.warehouse.edit', 'admin.settings.warehouse.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.inventory.warehouse.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.warehouse.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.automation',
        'name' => 'admin::app.acl.automation',
        'route' => ['admin.settings.attributes.index', 'admin.settings.email_templates.index', 'admin.settings.workflows.index'],
        'sort' => 4,
    ], [
        'key' => 'settings.automation.attributes',
        'name' => 'admin::app.acl.attributes',
        'route' => 'admin.settings.attributes.index',
        'sort' => 1,
    ], [
        'key' => 'settings.automation.attributes.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.attributes.create', 'admin.settings.attributes.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.automation.attributes.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.attributes.edit', 'admin.settings.attributes.update', 'admin.settings.attributes.mass_update'],
        'sort' => 2,
    ], [
        'key' => 'settings.automation.attributes.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.attributes.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.automation.email_templates',
        'name' => 'admin::app.acl.email-templates',
        'route' => 'admin.settings.email_templates.index',
        'sort' => 2,
    ], [
        'key' => 'settings.automation.email_templates.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.email_templates.create', 'admin.settings.email_templates.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.automation.email_templates.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.email_templates.edit', 'admin.settings.email_templates.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.automation.email_templates.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.email_templates.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.automation.workflows',
        'name' => 'admin::app.acl.workflows',
        'route' => 'admin.settings.workflows.index',
        'sort' => 3,
    ], [
        'key' => 'settings.automation.workflows.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.workflows.create', 'admin.settings.workflows.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.automation.workflows.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.workflows.edit', 'admin.settings.workflows.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.automation.workflows.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.workflows.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.automation.events',
        'name' => 'admin::app.acl.event',
        'route' => 'admin.settings.marketing.events.index',
        'sort' => 4,
    ], [
        'key' => 'settings.automation.events.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.marketing.events.create', 'admin.settings.marketing.events.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.automation.events.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.marketing.events.edit', 'admin.settings.marketing.events.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.automation.events.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.settings.marketing.events.delete', 'admin.settings.marketing.events.mass_delete'],
        'sort' => 3,
    ], [
        'key' => 'settings.automation.campaigns',
        'name' => 'admin::app.acl.campaigns',
        'route' => 'admin.settings.marketing.campaigns.index',
        'sort' => 5,
    ], [
        'key' => 'settings.automation.campaigns.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.marketing.campaigns.create', 'admin.settings.marketing.campaigns.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.automation.campaigns.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.marketing.campaigns.edit', 'admin.settings.marketing.campaigns.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.automation.campaigns.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.settings.marketing.campaigns.delete', 'admin.settings.marketing.campaigns.mass_delete'],
        'sort' => 3,
    ], [
        'key' => 'settings.automation.webhooks',
        'name' => 'admin::app.acl.webhook',
        'route' => 'admin.settings.webhooks.index',
        'sort' => 6,
    ], [
        'key' => 'settings.automation.webhooks.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.webhooks.create', 'admin.settings.webhooks.store'],
        'sort' => 1,
    ], [
        'key' => 'settings.automation.webhooks.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.webhooks.edit', 'admin.settings.webhooks.update'],
        'sort' => 2,
    ], [
        'key' => 'settings.automation.webhooks.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.webhooks.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.automation.data_transfer',
        'name' => 'admin::app.acl.data-transfer',
        'route' => 'admin.settings.data_transfer.imports.index',
        'sort' => 7,
    ], [
        'key' => 'settings.automation.data_transfer.imports',
        'name' => 'admin::app.acl.imports',
        'route' => 'admin.settings.data_transfer.imports.index',
        'sort' => 1,
    ], [
        'key' => 'settings.automation.data_transfer.imports.create',
        'name' => 'admin::app.acl.create',
        'route' => 'admin.settings.data_transfer.imports.create',
        'sort' => 1,
    ], [
        'key' => 'settings.automation.data_transfer.imports.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.data_transfer.imports.edit',
        'sort' => 2,
    ], [
        'key' => 'settings.automation.data_transfer.imports.delete',
        'name' => 'admin::app.acl.delete',
        'route' => 'admin.settings.data_transfer.imports.delete',
        'sort' => 3,
    ], [
        'key' => 'settings.automation.data_transfer.imports.import',
        'name' => 'admin::app.acl.import',
        'route' => 'admin.settings.data_transfer.imports.imports',
        'sort' => 4,
    ], [
        'key' => 'settings.other_settings',
        'name' => 'admin::app.acl.other-settings',
        'route' => 'admin.settings.tags.index',
        'sort' => 5,
    ], [
        'key' => 'settings.other_settings.tags',
        'name' => 'admin::app.acl.tags',
        'route' => 'admin.settings.tags.index',
        'sort' => 1,
    ], [
        'key' => 'settings.other_settings.tags.create',
        'name' => 'admin::app.acl.create',
        'route' => ['admin.settings.tags.create', 'admin.settings.tags.store', 'admin.leads.tags.attach'],
        'sort' => 1,
    ], [
        'key' => 'settings.other_settings.tags.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.tags.edit', 'admin.settings.tags.update'],
        'sort' => 1,
    ], [
        'key' => 'settings.other_settings.tags.delete',
        'name' => 'admin::app.acl.delete',
        'route' => ['admin.settings.tags.delete', 'admin.settings.tags.mass_delete', 'admin.leads.tags.detach'],
        'sort' => 2,
    ], [
        // TXN Settings (Settings > TXN Settings).
        'key' => 'settings.txn',
        'name' => 'TXN Settings',
        'route' => 'admin.settings.txn.stage_rules',
        'sort' => 6,
    ], [
        'key' => 'settings.txn.stage_rules',
        'name' => 'Stage rules',
        'route' => 'admin.settings.txn.stage_rules',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.stage_rules.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.stage_rules.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.company',
        'name' => 'Company & sender',
        'route' => 'admin.settings.txn.company',
        'sort' => 2,
    ], [
        'key' => 'settings.txn.company.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.company.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.services',
        'name' => 'Services',
        'route' => 'admin.settings.txn.services',
        'sort' => 3,
    ], [
        'key' => 'settings.txn.services.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.services.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.area',
        'name' => 'Service area & scheduling',
        'route' => 'admin.settings.txn.area',
        'sort' => 4,
    ], [
        'key' => 'settings.txn.area.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.area.update',
        'sort' => 1,
    ], [
        // TXN: company hours, holidays and special hours (WorkerController::settings).
        'key' => 'settings.txn.working_hours',
        'name' => 'Working hours & holidays',
        'route' => ['admin.settings.txn.working_hours', 'admin.contacts.workers.settings'],
        'sort' => 4.5,
    ], [
        'key' => 'settings.txn.working_hours.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.working_hours.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.follow_ups',
        'name' => 'Follow-ups',
        'route' => 'admin.settings.txn.follow_ups',
        'sort' => 5,
    ], [
        'key' => 'settings.txn.follow_ups.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.follow_ups.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.emails',
        'name' => 'Emails',
        'route' => 'admin.settings.txn.emails',
        'sort' => 6,
    ], [
        'key' => 'settings.txn.emails.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.emails.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.bulk_emails',
        'name' => 'Bulk emails',
        'route' => 'admin.settings.txn.bulk_emails',
        'sort' => 6.5,
    ], [
        'key' => 'settings.txn.bulk_emails.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.bulk_emails.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.connections',
        'name' => 'Connections',
        'route' => 'admin.settings.txn.connections',
        'sort' => 7,
    ], [
        'key' => 'settings.txn.connections.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.connections.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.mailboxes',
        'name' => 'Mailboxes',
        'route' => 'admin.settings.txn.mailboxes',
        'sort' => 7,
    ], [
        'key' => 'settings.txn.mailboxes.edit',
        'name' => 'admin::app.acl.edit',
        'route' => ['admin.settings.txn.mailboxes.store', 'admin.settings.txn.mailboxes.update', 'admin.settings.txn.mailboxes.delete', 'admin.settings.txn.mailboxes.test', 'admin.settings.txn.mailboxes.check'],
        'sort' => 1,
    ], [
        'key' => 'settings.txn.safety',
        'name' => 'Safety',
        'route' => 'admin.settings.txn.safety',
        'sort' => 8,
    ], [
        'key' => 'settings.txn.safety.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.safety.update',
        'sort' => 1,
    ], [
        'key' => 'settings.txn.automation',
        'name' => 'Automation',
        'route' => 'admin.settings.txn.automation',
        'sort' => 9,
    ], [
        'key' => 'settings.txn.automation.edit',
        'name' => 'admin::app.acl.edit',
        'route' => 'admin.settings.txn.automation.update',
        'sort' => 1,
    ], [
        'key' => 'configuration',
        'name' => 'admin::app.acl.configuration',
        'route' => 'admin.configuration.index',
        'sort' => 9,
    ],
];
