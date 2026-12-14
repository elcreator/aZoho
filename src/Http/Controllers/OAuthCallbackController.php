<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http\Controllers;

use Elcreator\aZoho\OAuth\OAuthService;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\SiteUrls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET azoho/oauth/callback` (§7.2, §25.2): public, no manager session required, the one-time
 * state is the authorization. Always sends the browser on to the fixed module page carrying
 * `oauth=ok` or `oauth=error&code=…` (from Zoho through a page without a referrer, see below); nothing from Zoho is echoed.
 */
final class OAuthCallbackController
{
    public function __construct(private readonly OAuthService $oauth, private readonly ManagerAccess $access, private readonly SiteUrls $urls)
    {
    }

    public function __invoke(Request $request): RedirectResponse|Response
    {
        $outcome = $this->oauth->callback($request->query->all(), $this->access->currentUserId());
        $target = $this->urls->afterCallback($outcome['connection_id'], $outcome['error']);

        if (!self::crossSite($request)) {
            $response = new RedirectResponse($target);
            $response->headers->set('Cache-Control', 'no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        }

        // A redirect keeps Zoho's Referer, and the manager's referer check (validate_referer) then answers "Request
        // blocked". Referrer-Policy on the redirect does not help where the web server adds its own after it (the
        // browser obeys the last), so a page without a referrer navigates on instead; the core lets a GET without one in.
        $url = htmlspecialchars($target, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $js = json_encode($target, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return new Response('<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="referrer" content="no-referrer">'
            . '<meta http-equiv="refresh" content="0;url=' . $url . '"><title>Zoho</title></head><body>'
            . '<script>location.replace(' . $js . ');</script>'
            . '<p><a href="' . $url . '" rel="noreferrer">Continue</a></p></body></html>', 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'no-referrer',
            ]);
    }

    /** Zoho sent the browser here: Sec-Fetch-Site says so, or else a Referer from another host. */
    private static function crossSite(Request $request): bool
    {
        $fetchSite = strtolower((string) $request->headers->get('Sec-Fetch-Site', ''));

        if ($fetchSite !== '') {
            return $fetchSite === 'cross-site';
        }

        $referer = (string) $request->headers->get('Referer', '');

        return $referer !== '' && strcasecmp((string) parse_url($referer, PHP_URL_HOST), $request->getHost()) !== 0;
    }
}
