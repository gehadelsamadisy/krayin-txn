<?php

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Contact\AppointmentController;
use Webkul\Admin\Http\Controllers\Contact\CalcomSyncController;
use Webkul\Admin\Http\Controllers\Contact\OrganizationController;
use Webkul\Admin\Http\Controllers\Contact\Persons\ActivityController;
use Webkul\Admin\Http\Controllers\Contact\Persons\PersonController;
use Webkul\Admin\Http\Controllers\Contact\Persons\TagController;
use Webkul\Admin\Http\Controllers\Contact\WorkerController;

Route::prefix('contacts')->group(function () {
    Route::post('calcom-sync', [CalcomSyncController::class, 'sync'])->name('admin.contacts.calcom_sync');

    /**
     * Persons routes.
     */
    Route::controller(PersonController::class)->prefix('persons')->group(function () {
        Route::get('', 'index')->name('admin.contacts.persons.index');

        Route::put('columns', 'updateColumns')->name('admin.contacts.persons.columns.update');

        Route::get('create', 'create')->name('admin.contacts.persons.create');

        Route::post('create', 'store')->name('admin.contacts.persons.store');

        Route::get('view/{id}', 'show')->name('admin.contacts.persons.view');

        Route::get('{id}/booking-link', 'createBookingLink')->name('admin.contacts.persons.booking_link.create');

        Route::post('{id}/booking-link/create-link', 'createBookingLinkOnly')->name('admin.contacts.persons.booking_link.create_link');

        Route::post('{id}/booking-link', 'sendBookingLink')->name('admin.contacts.persons.booking_link.send');

        Route::get('{id}/booking-link/suggest', 'suggestBookingSlots')->name('admin.contacts.persons.booking_link.suggest');

        Route::get('edit/{id}', 'edit')->name('admin.contacts.persons.edit');

        Route::put('edit/{id}', 'update')->name('admin.contacts.persons.update');

        Route::get('search', 'search')->name('admin.contacts.persons.search');

        Route::middleware(['throttle:100,60'])->delete('{id}', 'destroy')->name('admin.contacts.persons.delete');

        Route::post('mass-destroy', 'massDestroy')->name('admin.contacts.persons.mass_delete');

        /**
         * Tag routes.
         */
        Route::controller(TagController::class)->prefix('{id}/tags')->group(function () {
            Route::post('', 'attach')->name('admin.contacts.persons.tags.attach');

            Route::delete('', 'detach')->name('admin.contacts.persons.tags.detach');
        });

        /**
         * Activity routes.
         */
        Route::controller(ActivityController::class)->prefix('{id}/activities')->group(function () {
            Route::get('', 'index')->name('admin.contacts.persons.activities.index');
        });
    });

    /**
     * Organization routes.
     */
    Route::controller(OrganizationController::class)->prefix('organizations')->group(function () {
        Route::get('', 'index')->name('admin.contacts.organizations.index');

        Route::get('create', 'create')->name('admin.contacts.organizations.create');

        Route::post('create', 'store')->name('admin.contacts.organizations.store');

        Route::get('edit/{id?}', 'edit')->name('admin.contacts.organizations.edit');

        Route::put('edit/{id}', 'update')->name('admin.contacts.organizations.update');

        Route::delete('{id}', 'destroy')->name('admin.contacts.organizations.delete');

        Route::put('mass-destroy', 'massDestroy')->name('admin.contacts.organizations.mass_delete');
    });

    Route::controller(WorkerController::class)->prefix('workers')->group(function () {
        Route::get('', 'index')->name('admin.contacts.workers.index');

        Route::get('create', 'create')->name('admin.contacts.workers.create');

        Route::get('routes', 'routes')->name('admin.contacts.workers.routes');

        // Shortcuts behind the sidebar items and header buttons "Schedules" and
        // "Routes" (own permissions, see acl.php). Before the {worker}/... routes
        // so "go" is never read as a worker id.
        Route::get('go/schedule', 'goSchedule')->name('admin.contacts.workers.go_schedule');

        Route::get('go/routes', 'goRoutes')->name('admin.contacts.workers.go_routes');

        Route::get('check-address', 'checkAddress')->name('admin.contacts.workers.check_address');

        Route::post('', 'store')->name('admin.contacts.workers.store');

        Route::get('{worker}/bookings/create', 'createBooking')->name('admin.contacts.workers.bookings.create');

        Route::post('{worker}/bookings', 'storeBooking')->name('admin.contacts.workers.bookings.store');

        Route::get('{worker}/edit', 'edit')->name('admin.contacts.workers.edit');

        Route::get('{worker}/schedule', 'schedule')->name('admin.contacts.workers.schedule');

        Route::get('{worker}/time-off/{timeOff}', 'editTimeOff')->scopeBindings()->name('admin.contacts.workers.time_off.edit');

        Route::put('{worker}/time-off/{timeOff}', 'updateTimeOff')->scopeBindings()->name('admin.contacts.workers.time_off.update');

        Route::delete('{worker}/time-off/{timeOff}', 'destroyTimeOff')->scopeBindings()->name('admin.contacts.workers.time_off.delete');

        Route::put('{worker}', 'update')->name('admin.contacts.workers.update');

        Route::delete('{worker}', 'destroy')->name('admin.contacts.workers.delete');
    });

    // Company hours and holidays moved to Settings > TXN Settings > Working hours & holidays.
    Route::get('workers/settings', fn () => redirect()->route('admin.settings.txn.working_hours'))->name('admin.contacts.workers.settings');

    // Customer appointments booked, moved and cancelled in Krayin (permissions in acl.php: appointments.*).
    // The parameter is {id}, not {activity}: Krayin binds {activity} to the Activity model.
    Route::controller(AppointmentController::class)->prefix('appointments')->group(function () {
        Route::get('book', 'create')->name('admin.appointments.create');

        Route::post('', 'store')->name('admin.appointments.store');

        Route::get('customers', 'customers')->name('admin.appointments.customers');

        Route::get('suggest', 'suggest')->name('admin.appointments.suggest');

        Route::get('check', 'check')->name('admin.appointments.check');

        Route::get('{id}', 'show')->whereNumber('id')->name('admin.appointments.show');

        // Field visits: "Can't finish" reports (Support\Portal\VisitThread) and the visit's files (LeadFiles).
        Route::post('{id}/problem-handled', 'problemHandled')->whereNumber('id')->name('admin.appointments.problem.handled');

        // {fileId}, not {file}: Krayin binds {file} to its own activity files.
        Route::get('files/{fileId}', 'file')->whereNumber('fileId')->name('admin.appointments.files.show');

        Route::post('{id}/reschedule', 'reschedule')->whereNumber('id')->name('admin.appointments.reschedule');

        Route::post('{id}/cancel', 'cancel')->whereNumber('id')->name('admin.appointments.cancel');
    });

    // Workers chat: one conversation per worker with the office (permission workers_chat).
    Route::controller(\Webkul\Admin\Http\Controllers\Contact\WorkersChatController::class)->prefix('workers-chat')->group(function () {
        Route::get('', 'index')->name('admin.workers_chat.index');

        Route::get('stream', 'stream')->name('admin.workers_chat.stream');

        Route::post('{worker}', 'send')->whereNumber('worker')->name('admin.workers_chat.send');
    });

    // Unread messages for the sidebar badges + new-message popup (every admin page; per-section permissions inside).
    Route::get('unread', [\Webkul\Admin\Http\Controllers\Contact\UnreadController::class, 'index'])->name('admin.txn.unread');
});

// TXN: Customize sidebar, each user their own order and hidden items (no permission needed: own sidebar only).
Route::controller(\Webkul\Admin\Http\Controllers\SidebarController::class)->prefix('sidebar')->group(function () {
    Route::get('', 'edit')->name('admin.sidebar.edit');

    Route::put('', 'update')->name('admin.sidebar.update');

    Route::delete('', 'reset')->name('admin.sidebar.reset');
});

// TXN: the bell, notifications inside Krayin for every user (own notifications only; workers too).
Route::controller(\Webkul\Admin\Http\Controllers\NotificationController::class)->prefix('notifications')->group(function () {
    Route::get('', 'index')->name('admin.notifications.index');

    Route::get('list', 'list')->name('admin.notifications.list');

    Route::get('{id}/open', 'open')->whereNumber('id')->name('admin.notifications.open');

    Route::post('read-all', 'readAll')->name('admin.notifications.read_all');
});

// TXN: Reminders, each office user's own (Support\Reminders). No role permission needed (own reminders only;
// worker-only logins get 403); "go" is the sidebar shortcut with its own permission "reminders" (acl.php).
Route::controller(\Webkul\Admin\Http\Controllers\RemindersController::class)->prefix('reminders')->group(function () {
    Route::get('', 'index')->name('admin.reminders.index');

    Route::get('go', 'go')->name('admin.reminders.go');

    Route::post('', 'store')->name('admin.reminders.store');

    Route::put('{id}', 'update')->whereNumber('id')->name('admin.reminders.update');

    Route::delete('{id}', 'destroy')->whereNumber('id')->name('admin.reminders.delete');

    Route::post('{id}/done', 'done')->whereNumber('id')->name('admin.reminders.done');

    Route::post('{id}/stop', 'stop')->whereNumber('id')->name('admin.reminders.stop');

    // The popup on every page: ring what is due, list what is ringing; its buttons.
    Route::get('ringing', 'ringing')->name('admin.reminders.ringing');

    Route::post('{id}/act', 'act')->whereNumber('id')->name('admin.reminders.act');

    // The composer's live summary ("Every Mon and Wed at 9:00 AM" + the next times).
    Route::post('preview', 'preview')->name('admin.reminders.preview');
});

// TXN: My work (worker portal) + worker login accounts.
require __DIR__.'/portal-routes.php';
