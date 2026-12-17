<?php

/*
 * TXN: My work (the worker portal) and the worker login card on
 * Contacts > Workers > Edit. Loaded from contacts-routes.php, so it is inside
 * Krayin's admin group (admin path, logged-in user, ACL by route name: acl.php
 * keys my_work*, contacts.workers.login).
 */

use Illuminate\Support\Facades\Route;
use Webkul\Admin\Http\Controllers\Contact\WorkerLoginController;
use Webkul\Admin\Http\Controllers\Portal\MyWorkController;

Route::controller(MyWorkController::class)->prefix('my-work')->group(function () {
    Route::get('', 'index')->name('admin.my_work.index');

    Route::get('week', 'week')->name('admin.my_work.week');

    Route::get('route', 'route')->name('admin.my_work.route');

    // The week as the office's timetable (Workers Schedules), own visits only.
    Route::get('schedule', 'schedule')->name('admin.my_work.schedule');

    // Workers chat: one conversation with the office (button in the top bar).
    Route::get('chat', 'chat')->name('admin.my_work.chat');

    Route::post('chat', 'chatSend')->name('admin.my_work.chat.send');

    Route::get('chat/stream', 'chatStream')->name('admin.my_work.chat.stream');

    // Unread office messages: the Chat button's count + the new-message popup.
    Route::get('chat/unread', 'chatUnread')->name('admin.my_work.chat.unread');

    Route::get('visits/{id}', 'show')->whereNumber('id')->name('admin.my_work.visits.show');

    Route::post('visits/{id}/done', 'done')->whereNumber('id')->name('admin.my_work.visits.done');

    Route::post('visits/{id}/notes', 'addNote')->whereNumber('id')->name('admin.my_work.visits.notes');

    Route::post('visits/{id}/problem', 'problem')->whereNumber('id')->name('admin.my_work.visits.problem');

    // Photos and any other files (Support\Portal\LeadFiles), shared with the visit's lead.
    Route::post('visits/{id}/files', 'files')->whereNumber('id')->name('admin.my_work.visits.files');

    // {fileId}, not {file}: Krayin binds {file} to its own activity files.
    Route::get('files/{fileId}', 'file')->whereNumber('fileId')->name('admin.my_work.files.show');

    Route::delete('files/{fileId}', 'deleteFile')->whereNumber('fileId')->name('admin.my_work.files.delete');
});

Route::controller(WorkerLoginController::class)->prefix('contacts/workers/{worker}/login')->group(function () {
    Route::post('link', 'link')->name('admin.contacts.workers.login.link');

    Route::post('create', 'create')->name('admin.contacts.workers.login.create');

    Route::delete('', 'unlink')->name('admin.contacts.workers.login.unlink');
});
