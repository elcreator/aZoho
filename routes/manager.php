<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Http\Controllers\ConnectionsController;
use Elcreator\aZoho\Http\Controllers\TabActionsController;
use Illuminate\Support\Facades\Route;

/**
 * Manager module routes (§25.1), included by `registerRoutingModule()` inside the
 * `modules/{md5('aZoho')}` prefix, the `mgr` middleware (manager session, CSRF) and the module
 * ACL. Every change is a POST. The page checks `azoho_view`, every action `azoho_manage` (those of refunds `azoho_credit_notes`), from the stored role.
 */

$uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

Route::get('/', [ConnectionsController::class, 'index'])->name('azoho.manager.index');
Route::get('/oauth/scopes', [ConnectionsController::class, 'scopes'])->name('azoho.manager.scopes');
Route::post('/connections', [ConnectionsController::class, 'create'])->name('azoho.manager.connection_create');
Route::post('/connections/{id}/oauth/start', [ConnectionsController::class, 'oauthStart'])->where('id', $uuid)->name('azoho.manager.oauth_start');
Route::post('/connections/{id}/oauth/self-client', [ConnectionsController::class, 'selfClient'])->where('id', $uuid)->name('azoho.manager.oauth_self_client');
Route::get('/connections/{id}/organizations', [ConnectionsController::class, 'organizations'])->where('id', $uuid)->name('azoho.manager.organizations');
Route::post('/connections/{id}/organization', [ConnectionsController::class, 'selectOrganization'])->where('id', $uuid)->name('azoho.manager.organization');
Route::post('/connections/{id}/metadata/refresh', [ConnectionsController::class, 'refreshMetadata'])->where('id', $uuid)->name('azoho.manager.metadata_refresh');
// The form of the Zoho tab: queues the refresh that metadata/refresh does at once.
Route::post('/connections/{id}/metadata/enqueue', [TabActionsController::class, 'refreshMetadata'])->where('id', $uuid)->name('azoho.manager.metadata_enqueue');
// Queues the export of one order, as `azoho:invoice:export` does at once; {type} is e.g. scommerce.order.
Route::post('/orders/{type}/{order}/push', [TabActionsController::class, 'pushOrder'])->where(['type' => '[a-z0-9_]{1,57}\.order', 'order' => '[A-Za-z0-9_-]{1,64}'])->name('azoho.manager.order_push');
// Looks again at the waiting cancellation of the order, which voids its invoice when nothing forbids it.
Route::post('/orders/{type}/{order}/void', [TabActionsController::class, 'voidOrder'])->where(['type' => '[a-z0-9_]{1,57}\.order', 'order' => '[A-Za-z0-9_-]{1,64}'])->name('azoho.manager.order_void');
// Accepts that the invoice of the order differs from it, as both are now; changes nothing in Zoho.
Route::post('/orders/{type}/{order}/accept-difference', [TabActionsController::class, 'acceptDifference'])->where(['type' => '[a-z0-9_]{1,57}\.order', 'order' => '[A-Za-z0-9_-]{1,64}'])->name('azoho.manager.order_accept_difference');
// The accountant's (azoho_credit_notes): approve the reconciliation of a refund, dismiss its task, and make tasks of the refunds skipped while refund.export was off.
Route::post('/refund-tasks/{task}/approve', [TabActionsController::class, 'approveRefund'])->where('task', '[1-9][0-9]{0,17}')->name('azoho.manager.refund_approve');
Route::post('/refund-tasks/{task}/dismiss', [TabActionsController::class, 'dismissRefund'])->where('task', '[1-9][0-9]{0,17}')->name('azoho.manager.refund_dismiss');
Route::post('/connections/{id}/refund-tasks/queue', [TabActionsController::class, 'queueRefunds'])->where('id', $uuid)->name('azoho.manager.refund_queue');
Route::post('/connections/{id}/disconnect', [ConnectionsController::class, 'disconnect'])->where('id', $uuid)->name('azoho.manager.disconnect');
