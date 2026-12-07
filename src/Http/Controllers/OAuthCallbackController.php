<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http\Controllers;

use Elcreator\aZoho\OAuth\OAuthService;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\SiteUrls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET azoho/oauth/callback` (§7.2, §25.2): public, no manager session required, the one-time
 * state is the authorization. Always answers with a redirect to the fixed module page carrying
 * `oauth=ok` or `oauth=error&code=…`; nothing from Zoho is echoed.
 */
final class OAuthCallbackController
{
    public function __construct(private readonly OAuthService $oauth, private readonly ManagerAccess $access, private readonly SiteUrls $urls)
    {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        $outcome = $this->oauth->callback($request->query->all(), $this->access->currentUserId());
        $response = new RedirectResponse($this->urls->afterCallback($outcome['connection_id'], $outcome['error']));
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
