<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

/**
 * Hands ZohoHttpClient the access token of one connection. The OAuth TokenManager implements it;
 * tests use Testing\FakeAccessTokens.
 */
interface AccessTokenProvider
{
    /**
     * @param bool $forceRefresh Zoho just answered 401 to the current token: mint a new one
     * @throws \Elcreator\aZoho\Exceptions\ZohoAuthException when no valid token can be had
     */
    public function accessToken(bool $forceRefresh = false): string;
}
