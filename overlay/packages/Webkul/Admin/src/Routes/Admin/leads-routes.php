<?php

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Lead\ActivityController;
use Webkul\Admin\Http\Controllers\Lead\EmailController;
use Webkul\Admin\Http\Controllers\Lead\LeadController;
use Webkul\Admin\Http\Controllers\Lead\LeadTriageController;
use Webkul\Admin\Http\Controllers\Lead\QuoteController;
use Webkul\Admin\Http\Controllers\Lead\TagController;
use Webkul\Admin\Http\Controllers\Settings\TxnSettingsController;
use Webkul\Admin\Http\Controllers\Settings\TxnStageRulesController;

// Lead check (LeadTriageService), CSV import (LeadCsvImportService) and
// import from the lead database (LeadDbImportService).
Route::controller(LeadTriageController::class)->prefix('leads')->group(function () {
    Route::post('check-new', 'checkNew')->name('admin.leads.triage_new');

    Route::post('check-review', 'checkReview')->name('admin.leads.triage_review');

    Route::post('import-csv', 'import')->name('admin.leads.import_csv');

    Route::post('import-db', 'importDb')->name('admin.leads.import_db');

    Route::post('{id}/check', 'check')->name('admin.leads.triage');
});

// Leads > Event log: every pipeline step, by staff or automation (PipelineEvents).
Route::controller(\Webkul\Admin\Http\Controllers\Lead\EventLogController::class)->prefix('leads/event-log')->group(function () {
    Route::get('', 'index')->name('admin.leads.event_log');

    Route::get('export', 'export')->name('admin.leads.event_log.export');
});

// Leads > Find & export: search leads by any field, export / copy / add to a bulk list (LeadFinder).
// Permissions: leads.find (search), leads.find.export (the three actions; a list also needs bulk_emails.edit).
Route::controller(\Webkul\Admin\Http\Controllers\Lead\LeadFinderController::class)->prefix('leads/find')->group(function () {
    Route::get('', 'index')->name('admin.leads.find');

    Route::post('export', 'export')->name('admin.leads.find.export');

    Route::post('emails', 'emails')->name('admin.leads.find.emails');

    Route::post('add-to-list', 'addToList')->name('admin.leads.find.add_to_list');
});

// Leads > Scheduled messages: the follow-up schedule (MessageScheduler).
Route::controller(\Webkul\Admin\Http\Controllers\Lead\ScheduledMessagesController::class)->prefix('leads/scheduled')->group(function () {
    Route::get('', 'index')->name('admin.leads.scheduled');
    // Sidebar "Scheduled Follow Ups" (own permission): straight to the page above.
    Route::get('go', 'go')->name('admin.leads.scheduled.go');

    Route::post('{id}/cancel', 'cancel')->name('admin.leads.scheduled.cancel');

    Route::post('{id}/send-now', 'sendNow')->name('admin.leads.scheduled.send_now');

    Route::post('{id}/retime', 'retime')->name('admin.leads.scheduled.retime');
});

// Leads > Waiting for booking: leads in Contacted, link sent, not booked yet.
Route::controller(\Webkul\Admin\Http\Controllers\Lead\WaitingController::class)->prefix('leads/waiting')->group(function () {
    Route::get('', 'index')->name('admin.leads.waiting');

    Route::post('{followUpId}/stop', 'stop')->name('admin.leads.waiting.stop');
});

// Leads > Yelp messages: Yelp chats saved from Zapier (lead database, yelp_message).
Route::get('leads/yelp-messages', [\Webkul\Admin\Http\Controllers\Lead\YelpMessagesController::class, 'index'])->name('admin.leads.yelp_messages');

// The page's live connection: new messages are pushed to it as they arrive (server-sent events).
Route::get('leads/yelp-messages/stream', [\Webkul\Admin\Http\Controllers\Lead\YelpMessagesController::class, 'stream'])->name('admin.leads.yelp_messages.stream');
// A reply typed under a Yelp chat (YelpReplySender -> the reply Zap).
Route::post('leads/yelp-messages/{chat}/reply', [\Webkul\Admin\Http\Controllers\Lead\YelpMessagesController::class, 'reply'])->name('admin.leads.yelp_messages.reply');

// Leads > SMS messages: texts with customers (txn_sms_messages, Support\Replies\SmsInbox).
Route::get('leads/sms-messages', [\Webkul\Admin\Http\Controllers\Lead\SmsMessagesController::class, 'index'])->name('admin.leads.sms_messages');
// A reply typed under a conversation (SmsSender; the SMS guard applies).
Route::post('leads/sms-messages/reply', [\Webkul\Admin\Http\Controllers\Lead\SmsMessagesController::class, 'reply'])->name('admin.leads.sms_messages.reply');

// Leads > AI reviews: customer replies the AI booking engine handed to an admin (txn_ai_reviews).
Route::get('leads/ai-reviews', [\Webkul\Admin\Http\Controllers\Lead\AiReviewsController::class, 'index'])->name('admin.leads.ai_reviews');
// Approve (book) or mark handled (permission ai_reviews.decide).
Route::post('leads/ai-reviews/{id}/decide', [\Webkul\Admin\Http\Controllers\Lead\AiReviewsController::class, 'decide'])->name('admin.leads.ai_reviews.decide');

// Leads > Bulk emails: one template to a whole list (Support\BulkEmail).
// Permissions: bulk_emails (see), bulk_emails.send, bulk_emails.edit (acl.php).
Route::controller(\Webkul\Admin\Http\Controllers\Lead\BulkEmailsController::class)->prefix('leads/bulk-emails')->group(function () {
    Route::get('', 'index')->name('admin.leads.bulk_emails');

    Route::post('lists', 'storeList')->name('admin.leads.bulk_emails.lists.store');
    Route::get('lists/{id}', 'showList')->whereNumber('id')->name('admin.leads.bulk_emails.list');
    Route::post('lists/{id}/add', 'addToList')->whereNumber('id')->name('admin.leads.bulk_emails.lists.add');
    Route::put('lists/{id}', 'updateList')->whereNumber('id')->name('admin.leads.bulk_emails.lists.update');
    Route::delete('lists/{id}', 'destroyList')->whereNumber('id')->name('admin.leads.bulk_emails.lists.delete');
    Route::delete('lists/{id}/members/{memberId}', 'removeMember')->whereNumber(['id', 'memberId'])->name('admin.leads.bulk_emails.lists.remove_member');

    Route::get('templates/new', 'editTemplate')->name('admin.leads.bulk_emails.template.create');
    Route::post('templates', 'saveTemplate')->name('admin.leads.bulk_emails.template.store');
    Route::match(['get', 'post'], 'templates/preview/{id?}', 'preview')->whereNumber('id')->name('admin.leads.bulk_emails.template.preview');
    Route::get('templates/{id}', 'editTemplate')->whereNumber('id')->name('admin.leads.bulk_emails.template');
    Route::put('templates/{id}', 'saveTemplate')->whereNumber('id')->name('admin.leads.bulk_emails.template.update');
    Route::delete('templates/{id}', 'destroyTemplate')->whereNumber('id')->name('admin.leads.bulk_emails.template.delete');
    Route::post('templates/{id}/test', 'test')->whereNumber('id')->name('admin.leads.bulk_emails.template.test');

    Route::get('confirm', 'confirm')->name('admin.leads.bulk_emails.confirm');
    Route::post('sends', 'start')->name('admin.leads.bulk_emails.start');
    Route::post('monthly', 'monthly')->name('admin.leads.bulk_emails.monthly');
    Route::get('sends/{id}', 'showSend')->whereNumber('id')->name('admin.leads.bulk_emails.send');
    Route::post('sends/{id}/cancel', 'cancel')->whereNumber('id')->name('admin.leads.bulk_emails.cancel');
    Route::post('sends/{id}/resume', 'resume')->whereNumber('id')->name('admin.leads.bulk_emails.resume');

    Route::get('unsubscribed', 'unsubscribed')->name('admin.leads.bulk_emails.unsubscribed');
    Route::post('unsubscribed', 'block')->name('admin.leads.bulk_emails.block');
    Route::post('unsubscribed/remove', 'unblock')->name('admin.leads.bulk_emails.unblock');
});

// The "Files" card on a lead: any file type, from the office and from the workers' visits
// (Support\Portal\LeadFiles). Open: leads.view; add / delete: leads.edit (acl.php).
Route::controller(\Webkul\Admin\Http\Controllers\Lead\LeadFilesController::class)->prefix('leads')->group(function () {
    Route::post('{id}/files', 'store')->whereNumber('id')->name('admin.leads.files.store');

    // {fileId}, not {file}: Krayin binds {file} to its own activity files.
    Route::get('files/{fileId}', 'show')->whereNumber('fileId')->name('admin.leads.files.show');

    Route::delete('files/{fileId}', 'destroy')->whereNumber('fileId')->name('admin.leads.files.delete');
});

// Settings > TXN Settings > Stage rules: which stage each automatic move uses.
Route::controller(TxnStageRulesController::class)->prefix('settings/txn/stage-rules')->group(function () {
    Route::get('', 'index')->name('admin.settings.txn.stage_rules');

    Route::put('', 'update')->name('admin.settings.txn.stage_rules.update');
});

// Settings > TXN Settings: Company & sender, Services, Service area &
// scheduling, Follow-ups, Emails, Connections, Safety. One route pair per
// screen, so each has its own permission (acl.php); the screen is passed to
// the controller.
foreach (['company', 'services', 'area', 'follow-ups', 'emails', 'bulk-emails', 'connections', 'safety', 'automation'] as $txnScreen) {
    $txnName = 'admin.settings.txn.'.str_replace('-', '_', $txnScreen);

    Route::get("settings/txn/{$txnScreen}", [TxnSettingsController::class, 'show'])->defaults('screen', $txnScreen)->name($txnName);

    Route::put("settings/txn/{$txnScreen}", [TxnSettingsController::class, 'update'])->defaults('screen', $txnScreen)->name("{$txnName}.update");
}

// Settings > TXN Settings > Working hours & holidays: the company's weekly hours,
// holidays and special hours (WorkerController; Support\Contact\WorkerAvailability).
Route::get('settings/txn/working-hours', [\Webkul\Admin\Http\Controllers\Contact\WorkerController::class, 'settings'])->name('admin.settings.txn.working_hours');

Route::put('settings/txn/working-hours', [\Webkul\Admin\Http\Controllers\Contact\WorkerController::class, 'updateSettings'])->name('admin.settings.txn.working_hours.update');

// Connections: Test buttons (log in only; no SMS or email). Permission
// settings.txn.connections.edit is checked in the controller.
Route::post('settings/txn/connections/test', [TxnSettingsController::class, 'testConnection'])->name('admin.settings.txn.connections.test');

// Settings > TXN Settings > Mailboxes: mailboxes Krayin reads customer
// replies from, each with its own Microsoft 365 login (Support\Replies).
Route::controller(\Webkul\Admin\Http\Controllers\Settings\TxnMailboxesController::class)->prefix('settings/txn/mailboxes')->group(function () {
    Route::get('', 'index')->name('admin.settings.txn.mailboxes');

    Route::post('', 'store')->name('admin.settings.txn.mailboxes.store');

    Route::put('{id}', 'update')->whereNumber('id')->name('admin.settings.txn.mailboxes.update');

    Route::delete('{id}', 'destroy')->whereNumber('id')->name('admin.settings.txn.mailboxes.delete');

    Route::post('{id}/test', 'test')->whereNumber('id')->name('admin.settings.txn.mailboxes.test');

    Route::post('{id}/check', 'check')->whereNumber('id')->name('admin.settings.txn.mailboxes.check');
});

Route::controller(LeadController::class)->prefix('leads')->group(function () {
    Route::get('', 'index')->name('admin.leads.index');

    Route::get('create', 'create')->name('admin.leads.create');

    Route::post('create', 'store')->name('admin.leads.store');

    Route::post('create-by-ai', 'createByAI')->name('admin.leads.create_by_ai');

    Route::get('view/{id}', 'view')->name('admin.leads.view');

    Route::get('edit/{id}', 'edit')->name('admin.leads.edit');

    Route::put('edit/{id}', 'update')->name('admin.leads.update');

    Route::put('attributes/edit/{id}', 'updateAttributes')->name('admin.leads.attributes.update');

    Route::put('stage/edit/{id}', 'updateStage')->name('admin.leads.stage.update');

    Route::get('search', 'search')->name('admin.leads.search');

    Route::delete('{id}', 'destroy')->name('admin.leads.delete');

    Route::post('mass-update', 'massUpdate')->name('admin.leads.mass_update');

    Route::post('mass-destroy', 'massDestroy')->name('admin.leads.mass_delete');

    Route::get('get/{pipeline_id?}', 'get')->name('admin.leads.get');

    Route::delete('product/{lead_id}', 'removeProduct')->name('admin.leads.product.remove');

    Route::put('product/{lead_id}', 'addProduct')->name('admin.leads.product.add');

    Route::get('kanban/look-up', [LeadController::class, 'kanbanLookup'])->name('admin.leads.kanban.look_up');

    Route::controller(ActivityController::class)->prefix('{id}/activities')->group(function () {
        Route::get('', 'index')->name('admin.leads.activities.index');
    });

    Route::controller(TagController::class)->prefix('{id}/tags')->group(function () {
        Route::post('', 'attach')->name('admin.leads.tags.attach');

        Route::delete('', 'detach')->name('admin.leads.tags.detach');
    });

    Route::controller(EmailController::class)->prefix('{id}/emails')->group(function () {
        Route::post('', 'store')->name('admin.leads.emails.store');

        Route::delete('', 'detach')->name('admin.leads.emails.detach');
    });

    Route::controller(QuoteController::class)->prefix('{id}/quotes')->group(function () {
        Route::delete('{quote_id?}', 'delete')->name('admin.leads.quotes.delete');
    });
});
