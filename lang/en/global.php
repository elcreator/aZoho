<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * English source messages. The only locale edited by hand; other locales are
 * produced from it by a translator.
 */
return [
    'module_name' => 'aZoho',
    'module_description' => 'Zoho Books accounting for your shop',

    'permissions_group' => 'aZoho',
    'permission_view' => 'View aZoho',
    'permission_manage' => 'Manage aZoho',

    // Error messages, keyed error_{code with dots as underscores}.
    'error_azoho_auth_token_rejected' => 'Zoho refused the access token of this connection. Reconnect the Zoho account; waiting exports resume after that.',
    'error_azoho_config_data_centre' => 'The connection names a Zoho data centre aZoho does not know. Check the data centre in the connection settings.',
    'error_azoho_config_api_domain' => 'The Zoho API domain of this connection is not a Zoho host. Reconnect the Zoho account.',
    'error_azoho_org_not_selected' => 'No Zoho organization is selected for this connection. Choose one in the connection settings.',
    'error_azoho_zoho_validation' => 'Zoho refused the data. Fix the cause shown in the details, then retry.',
    'error_azoho_zoho_policy' => 'Zoho refused the change on policy grounds. Decide in Zoho or in the shop, then retry.',
    'error_azoho_rate_minute' => 'The Zoho per-minute request limit is reached. aZoho sends again in the next minute.',
    'error_azoho_rate_daily' => 'The daily Zoho request budget is used up. Exports wait until it resets; raise the daily budget if your Zoho plan allows more.',
    'error_azoho_rate_concurrency' => 'Too many requests to Zoho at once. aZoho sends again in a few seconds.',
    'error_azoho_http_timeout' => 'Zoho did not answer in time. aZoho tries again later.',
    'error_azoho_http_5xx' => 'Zoho had a server error. aZoho tries again later.',
    'error_azoho_http_network' => 'Zoho could not be reached. aZoho tries again later.',
    'error_azoho_http_invalid_response' => 'Zoho sent an answer aZoho cannot read. aZoho tries again later.',
    'error_azoho_http_in_doubt' => 'Zoho may have saved the document, but its answer was lost. aZoho checks Zoho before sending it again.',
    'error_azoho_zoho_unknown' => 'Zoho answered with an error aZoho does not know yet. aZoho tries again later; if it keeps failing, check the details.',
];
