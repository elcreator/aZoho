<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Http\Controllers\OAuthCallbackController;
use Illuminate\Support\Facades\Route;

// Public (§25.2): no manager session needed, the one-time hashed state is the authorization.
Route::middleware('web')->get('azoho/oauth/callback', OAuthCallbackController::class)->name('azoho.oauth.callback');
