<?php

return [
    /**
     * Dashboard.
     */
    [
        'key' => 'dashboard',
        'name' => 'admin::app.layouts.dashboard',
        'route' => 'admin.dashboard.index',
        'sort' => 1,
        'icon-class' => 'icon-dashboard',
    ],

    /**
     * Leads.
     */
    [
        'key' => 'leads',
        'name' => 'admin::app.layouts.leads',
        'route' => 'admin.leads.index',
        'sort' => 2,
        'icon-class' => 'icon-leads',
    ],

    /**
     * TXN: Reminders (each office user's own; RemindersController). Shortcut with
     * its own permission "reminders"; the top-bar alarm button is there for everyone.
     */
    [
        'key' => 'reminders',
        'name' => 'Reminders',
        'route' => 'admin.reminders.go',
        'sort' => 2.05,
        'icon-class' => 'icon-activity',
    ],

    /**
     * TXN: worker schedules and routes, one click away (shortcuts to the
     * Workers pages; own permissions in acl.php).
     */
    [
        'key' => 'worker_schedules',
        'name' => 'Workers Schedules',
        'route' => 'admin.contacts.workers.go_schedule',
        'sort' => 2.1,
        'icon-class' => 'icon-calendar',
    ], [
        'key' => 'worker_routes',
        'name' => 'Workers Routes',
        'route' => 'admin.contacts.workers.go_routes',
        'sort' => 2.2,
        'icon-class' => 'icon-settings-flow',
    ], [
        // TXN: Yelp chats saved from Zapier (YelpMessagesController; permission yelp_messages).
        'key' => 'yelp_messages',
        'name' => 'Yelp messages',
        'route' => 'admin.leads.yelp_messages',
        'sort' => 2.3,
        'icon-class' => 'icon-note',
    ], [
        // TXN: texts with customers (SmsMessagesController; permission sms_messages).
        'key' => 'sms_messages',
        'name' => 'SMS messages',
        'route' => 'admin.leads.sms_messages',
        'sort' => 2.4,
        'icon-class' => 'icon-note',
    ], [
        // TXN: the follow-up schedule (Scheduled messages page) one click away;
        // own permission scheduled_follow_ups (acl.php), the page itself still
        // needs leads.scheduled.
        'key' => 'scheduled_follow_ups',
        'name' => 'Scheduled Follow Ups',
        'route' => 'admin.leads.scheduled.go',
        'sort' => 2.45,
        'icon-class' => 'icon-calendar',
    ], [
        // TXN: one template to a whole list (BulkEmailsController; permission bulk_emails).
        'key' => 'bulk_emails',
        'name' => 'Bulk emails',
        'route' => 'admin.leads.bulk_emails',
        'sort' => 2.47,
        'icon-class' => 'icon-mail',
    ], [
        // TXN: replies waiting for a person (AiReviewsController; permission ai_reviews; shown as Human Review Needed).
        'key' => 'ai_reviews',
        'name' => 'Human Review Needed',
        'route' => 'admin.leads.ai_reviews',
        'sort' => 2.5,
        'icon-class' => 'icon-note',
    ], [
        // TXN: the worker portal (MyWorkController; permission my_work). For a
        // worker it is the only item, so Krayin opens it after login.
        'key' => 'my_work',
        'name' => 'My work',
        'route' => 'admin.my_work.index',
        'sort' => 2.6,
        'icon-class' => 'icon-calendar',
    ],

    /**
     * Quotes.
     */
    [
        'key' => 'quotes',
        'name' => 'admin::app.layouts.quotes',
        'route' => 'admin.quotes.index',
        'sort' => 3,
        'icon-class' => 'icon-quote',
    ],

    /**
     * Emails.
     */
    [
        'key' => 'mail',
        'name' => 'admin::app.layouts.mail.title',
        'route' => 'admin.mail.index',
        'params' => ['route' => 'inbox'],
        'sort' => 4,
        'icon-class' => 'icon-mail',
    ], [
        'key' => 'mail.inbox',
        'name' => 'admin::app.layouts.mail.inbox',
        'route' => 'admin.mail.index',
        'params' => ['route' => 'inbox'],
        'sort' => 2,
        'icon-class' => '',
    ], [
        'key' => 'mail.draft',
        'name' => 'admin::app.layouts.mail.draft',
        'route' => 'admin.mail.index',
        'params' => ['route' => 'draft'],
        'sort' => 3,
        'icon-class' => '',
    ], [
        'key' => 'mail.outbox',
        'name' => 'admin::app.layouts.mail.outbox',
        'route' => 'admin.mail.index',
        'params' => ['route' => 'outbox'],
        'sort' => 4,
        'icon-class' => '',
    ], [
        'key' => 'mail.sent',
        'name' => 'admin::app.layouts.mail.sent',
        'route' => 'admin.mail.index',
        'params' => ['route' => 'sent'],
        'sort' => 4,
        'icon-class' => '',
    ], [
        'key' => 'mail.trash',
        'name' => 'admin::app.layouts.mail.trash',
        'route' => 'admin.mail.index',
        'params' => ['route' => 'trash'],
        'sort' => 5,
        'icon-class' => '',
    ],

    /**
     * Activities.
     */
    [
        'key' => 'activities',
        'name' => 'admin::app.layouts.activities',
        'route' => 'admin.activities.index',
        'sort' => 5,
        'icon-class' => 'icon-activity',
    ],

    /**
     * Contacts.
     */
    [
        'key' => 'contacts',
        'name' => 'admin::app.layouts.contacts',
        'route' => 'admin.contacts.persons.index',
        'sort' => 6,
        'icon-class' => 'icon-contact',
    ], [
        // TXN: one conversation per worker with the office (WorkersChatController;
        // permission workers_chat). Unread count added by the layout (live).
        'key' => 'workers_chat',
        'name' => 'Workers chat',
        'route' => 'admin.workers_chat.index',
        'sort' => 6.1,
        'icon-class' => 'icon-note',
    ], [
        'key' => 'contacts.persons',
        'name' => 'admin::app.layouts.persons',
        'route' => 'admin.contacts.persons.index',
        'sort' => 1,
        'icon-class' => '',
    ], [
        'key' => 'contacts.organizations',
        'name' => 'admin::app.layouts.organizations',
        'route' => 'admin.contacts.organizations.index',
        'sort' => 2,
        'icon-class' => '',
    ], [
        'key' => 'contacts.workers',
        'name' => 'Workers',
        'route' => 'admin.contacts.workers.index',
        'sort' => 3,
        'icon-class' => '',
    ],

    /**
     * Products.
     */
    [
        'key' => 'products',
        'name' => 'admin::app.layouts.products',
        'route' => 'admin.products.index',
        'sort' => 7,
        'icon-class' => 'icon-product',
    ],

    /**
     * Settings.
     */
    [
        'key' => 'settings',
        'name' => 'admin::app.layouts.settings',
        'route' => 'admin.settings.index',
        'sort' => 8,
        'icon-class' => 'icon-setting',
    ], [
        'key' => 'settings.user',
        'name' => 'admin::app.layouts.user',
        'route' => 'admin.settings.groups.index',
        'info' => 'admin::app.layouts.user-info',
        'sort' => 1,
        'icon-class' => 'icon-settings-group',
    ], [
        'key' => 'settings.user.groups',
        'name' => 'admin::app.layouts.groups',
        'info' => 'admin::app.layouts.groups-info',
        'route' => 'admin.settings.groups.index',
        'sort' => 1,
        'icon-class' => 'icon-settings-group',
    ], [
        'key' => 'settings.user.roles',
        'name' => 'admin::app.layouts.roles',
        'info' => 'admin::app.layouts.roles-info',
        'route' => 'admin.settings.roles.index',
        'sort' => 2,
        'icon-class' => 'icon-role',
    ], [
        'key' => 'settings.user.users',
        'name' => 'admin::app.layouts.users',
        'info' => 'admin::app.layouts.users-info',
        'route' => 'admin.settings.users.index',
        'sort' => 3,
        'icon-class' => 'icon-user',
    ], [
        'key' => 'settings.lead',
        'name' => 'admin::app.layouts.lead',
        'info' => 'admin::app.layouts.lead-info',
        'route' => 'admin.settings.pipelines.index',
        'sort' => 2,
        'icon-class' => '',
    ], [
        'key' => 'settings.lead.pipelines',
        'name' => 'admin::app.layouts.pipelines',
        'info' => 'admin::app.layouts.pipelines-info',
        'route' => 'admin.settings.pipelines.index',
        'sort' => 1,
        'icon-class' => 'icon-settings-pipeline',
    ], [
        'key' => 'settings.lead.sources',
        'name' => 'admin::app.layouts.sources',
        'info' => 'admin::app.layouts.sources-info',
        'route' => 'admin.settings.sources.index',
        'sort' => 2,
        'icon-class' => 'icon-settings-sources',
    ], [
        'key' => 'settings.lead.types',
        'name' => 'admin::app.layouts.types',
        'info' => 'admin::app.layouts.types-info',
        'route' => 'admin.settings.types.index',
        'sort' => 3,
        'icon-class' => 'icon-settings-type',
    ], [
        'key' => 'settings.inventory',
        'name' => 'admin::app.layouts.inventory',
        'info' => 'admin::app.layouts.inventory-info',
        'route' => 'admin.settings.pipelines.index',
        'icon-class' => '',
        'sort' => 2,
    ], [
        'key' => 'settings.inventory.warehouse',
        'name' => 'admin::app.layouts.warehouses',
        'info' => 'admin::app.layouts.warehouses-info',
        'route' => 'admin.settings.warehouses.index',
        'sort' => 1,
        'icon-class' => 'icon-settings-warehouse',
    ], [
        'key' => 'settings.automation',
        'name' => 'admin::app.layouts.automation',
        'info' => 'admin::app.layouts.automation-info',
        'route' => 'admin.settings.attributes.index',
        'sort' => 3,
        'icon-class' => '',
    ], [
        'key' => 'settings.automation.attributes',
        'name' => 'admin::app.layouts.attributes',
        'info' => 'admin::app.layouts.attributes-info',
        'route' => 'admin.settings.attributes.index',
        'sort' => 1,
        'icon-class' => 'icon-attribute',
    ], [
        'key' => 'settings.automation.email_templates',
        'name' => 'admin::app.layouts.email-templates',
        'info' => 'admin::app.layouts.email-templates-info',
        'route' => 'admin.settings.email_templates.index',
        'sort' => 2,
        'icon-class' => 'icon-settings-mail',
    ], [
        'key' => 'settings.automation.events',
        'name' => 'admin::app.layouts.events',
        'info' => 'admin::app.layouts.events-info',
        'route' => 'admin.settings.marketing.events.index',
        'sort' => 2,
        'icon-class' => 'icon-calendar',
    ], [
        'key' => 'settings.automation.campaigns',
        'name' => 'admin::app.layouts.campaigns',
        'info' => 'admin::app.layouts.campaigns-info',
        'route' => 'admin.settings.marketing.campaigns.index',
        'sort' => 2,
        'icon-class' => 'icon-note',
    ], [
        'key' => 'settings.automation.webhooks',
        'name' => 'admin::app.layouts.webhooks',
        'info' => 'admin::app.layouts.webhooks-info',
        'route' => 'admin.settings.webhooks.index',
        'sort' => 2,
        'icon-class' => 'icon-settings-webhooks',
    ], [
        'key' => 'settings.automation.workflows',
        'name' => 'admin::app.layouts.workflows',
        'info' => 'admin::app.layouts.workflows-info',
        'route' => 'admin.settings.workflows.index',
        'sort' => 3,
        'icon-class' => 'icon-settings-flow',
    ], [
        'key' => 'settings.automation.data_transfer',
        'name' => 'admin::app.layouts.data_transfer',
        'info' => 'admin::app.layouts.data_transfer_info',
        'route' => 'admin.settings.data_transfer.imports.index',
        'sort' => 4,
        'icon-class' => 'icon-download',
    ], [
        'key' => 'settings.other_settings',
        'name' => 'admin::app.layouts.other-settings',
        'info' => 'admin::app.layouts.other-settings-info',
        'route' => 'admin.settings.tags.index',
        'sort' => 4,
        'icon-class' => 'icon-settings',
    ], [
        'key' => 'settings.other_settings.tags',
        'name' => 'admin::app.layouts.tags',
        'info' => 'admin::app.layouts.tags-info',
        'route' => 'admin.settings.tags.index',
        'sort' => 1,
        'icon-class' => 'icon-settings-tag',
    ], [
        // TXN: settings for the TXN automation (more screens will join this group).
        'key' => 'settings.txn',
        'name' => 'TXN Settings',
        'info' => 'Rules and settings for the TXN lead automation.',
        'route' => 'admin.settings.txn.stage_rules',
        'sort' => 5,
        'icon-class' => '',
    ], [
        'key' => 'settings.txn.stage_rules',
        'name' => 'Stage rules',
        'info' => 'Which pipeline stage each automatic move uses.',
        'route' => 'admin.settings.txn.stage_rules',
        'sort' => 1,
        'icon-class' => 'icon-settings-pipeline',
    ], [
        'key' => 'settings.txn.company',
        'name' => 'Company & sender',
        'info' => 'Company name, rep name, phone numbers and email colour.',
        'route' => 'admin.settings.txn.company',
        'sort' => 2,
        'icon-class' => 'icon-user',
    ], [
        'key' => 'settings.txn.services',
        'name' => 'Services',
        'info' => 'Service keywords, categories, flows and confirmation lines.',
        'route' => 'admin.settings.txn.services',
        'sort' => 3,
        'icon-class' => 'icon-settings-type',
    ], [
        'key' => 'settings.txn.area',
        'name' => 'Service area & scheduling',
        'info' => 'Service area, out-of-area message and the times offered.',
        'route' => 'admin.settings.txn.area',
        'sort' => 4,
        'icon-class' => 'icon-calendar',
    ], [
        'key' => 'settings.txn.working_hours',
        'name' => 'Working hours & holidays',
        'info' => 'Company working hours and days, holidays and special hours.',
        'route' => 'admin.settings.txn.working_hours',
        'sort' => 4.5,
        'icon-class' => 'icon-calendar',
    ], [
        'key' => 'settings.txn.follow_ups',
        'name' => 'Follow-ups',
        'info' => 'When reminders go out and when unbooked leads move to Monthly emails.',
        'route' => 'admin.settings.txn.follow_ups',
        'sort' => 5,
        'icon-class' => 'icon-settings-flow',
    ], [
        'key' => 'settings.txn.emails',
        'name' => 'Emails',
        'info' => 'The booking-link, reminder and final emails.',
        'route' => 'admin.settings.txn.emails',
        'sort' => 6,
        'icon-class' => 'icon-settings-mail',
    ], [
        'key' => 'settings.txn.bulk_emails',
        'name' => 'Bulk emails',
        'info' => 'Bulk email on/off, mail service, sender, pace, postal address, unsubscribe and STOP words, monthly email.',
        'route' => 'admin.settings.txn.bulk_emails',
        'sort' => 6.5,
        'icon-class' => 'icon-mail',
    ], [
        'key' => 'settings.txn.connections',
        'name' => 'Connections',
        'info' => 'API keys, tokens and logins (locked until "Edit keys").',
        'route' => 'admin.settings.txn.connections',
        'sort' => 7,
        'icon-class' => 'icon-settings-webhooks',
    ], [
        'key' => 'settings.txn.mailboxes',
        'name' => 'Mailboxes',
        'info' => 'Mailboxes Krayin reads customer replies from, each with its own Microsoft 365 login.',
        'route' => 'admin.settings.txn.mailboxes',
        'sort' => 7,
        'icon-class' => 'icon-mail',
    ], [
        'key' => 'settings.txn.safety',
        'name' => 'Safety',
        'info' => 'Whether emails, texts and booking links can reach customers.',
        'route' => 'admin.settings.txn.safety',
        'sort' => 8,
        'icon-class' => 'icon-role',
    ], [
        'key' => 'settings.txn.automation',
        'name' => 'Automation',
        'info' => 'Engines for booking links, texts and staff alerts; Cal.com webhook. All off until turned on.',
        'route' => 'admin.settings.txn.automation',
        'sort' => 9,
        'icon-class' => 'icon-settings-flow',
    ],

    /**
     * Configuration.
     */
    [
        'key' => 'configuration',
        'name' => 'admin::app.layouts.configuration',
        'route' => 'admin.configuration.index',
        'sort' => 9,
        'icon-class' => 'icon-configuration',
    ],
];
