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
    'error_azoho_auth_reauth_required' => 'Zoho no longer accepts the authorization of this connection. Reconnect the Zoho account; waiting exports resume after that.',
    'error_azoho_auth_not_connected' => 'This connection is not connected to Zoho right now. Connect or reconnect it first.',
    'error_azoho_oauth_unavailable' => 'Zoho Accounts did not issue a token just now. aZoho tries again later.',
    'error_azoho_oauth_state_invalid' => 'This Zoho sign-in link is not valid. Start connecting again from the connection page.',
    'error_azoho_oauth_state_consumed' => 'This Zoho sign-in was already completed. Check the connection; start again if it is not connected.',
    'error_azoho_oauth_state_expired' => 'The Zoho sign-in took too long. Start connecting again.',
    'error_azoho_oauth_user_mismatch' => 'The Zoho sign-in was started by another manager. Start connecting again with your own account.',
    'error_azoho_oauth_accounts_host' => 'Zoho returned from an address that is not a Zoho accounts server. Start connecting again.',
    'error_azoho_oauth_access_denied' => 'The Zoho sign-in was declined. Start connecting again and allow access.',
    'error_azoho_oauth_code_rejected' => 'Zoho refused the grant code. Generate a new code (it is valid for 2 minutes) and check the data centre and the client.',
    'error_azoho_oauth_client_missing' => 'No Zoho OAuth client is set. Enter the client id and secret on the connection or set AZOHO_CLIENT_ID and AZOHO_CLIENT_SECRET.',
    'error_azoho_oauth_scope_missing' => 'Zoho granted fewer permissions than aZoho needs. Connect again and allow every requested scope.',
    'error_azoho_connection_not_found' => 'The Zoho connection does not exist.',
    'error_azoho_connection_invalid' => 'Some connection details are not valid. Check the highlighted field.',
    'error_azoho_connection_duplicate_key' => 'A Zoho connection with this key exists already. Choose another key.',
    'error_azoho_connection_duplicate_org' => 'Another Zoho connection uses this organization already.',
    'error_azoho_connection_org_change_forbidden' => 'This connection already has documents in its Zoho organization. Create a new connection for another organization.',
    'error_azoho_connection_org_unreachable' => 'The Zoho login you connected cannot use the organization this connection already has documents in. Connect again with a login of that organization.',
    'error_azoho_connection_conflict' => 'The connection was changed meanwhile. Reload it and try again.',
    'error_azoho_org_unknown' => 'The organization is not available to the connected Zoho account. Reload the list and choose again.',
    'error_azoho_access_forbidden' => 'You do not have the permission to manage aZoho.',
    'error_azoho_config_order_source' => 'No order source is installed. Install sCommerce with the aFina adapter, or another shop that provides aFina orders.',
    'error_azoho_currency_unmapped' => 'The order currency has no Zoho currency. Add an azoho.currency mapping for it; the export runs again after that.',
    'error_azoho_country_unmapped' => 'The customer country cannot be turned into a country code. Add an azoho.country mapping for it; the export runs again after that.',
    'error_azoho_item_unmapped' => 'No Zoho item fits this order line. Create the item in Zoho or add an azoho.item mapping; the export runs again after that.',
    'error_azoho_item_ambiguous' => 'Zoho holds several items with this SKU. Make the SKU unique in Zoho or add an azoho.item mapping.',
    'error_azoho_contact_ambiguous' => 'Zoho holds several customers with this email. Merge them in Zoho, or choose how aZoho decides (contacts.on_ambiguous).',
    'error_azoho_contact_identity_missing' => 'The guest order has no email, so aZoho cannot tell which Zoho customer it belongs to. Add the email to the order.',
    'error_azoho_routing_no_connection' => 'No active Zoho connection takes this order. Check the azoho.route mappings and that the connection is active with export enabled; the export waits until then.',
    'error_azoho_operation_request_changed' => 'The same Zoho write was recorded earlier with other data. Check the operation in the aFina log and resolve it by hand.',
    'error_azoho_reference_conflict' => 'The shop record is linked to another Zoho record already, or its data subject was erased. Resolve the link by hand.',
    'error_azoho_mappings_too_many' => 'This connection has more mappings than aZoho can read at once. Remove unused mappings.',
    'error_azoho_mappings_invalid' => 'The mappings file cannot be used. Check its format, version and connection.',

    // Fields of the Zoho connection kind in the aFina connection screen.
    'connection_zoho' => 'Zoho Books',
    'field_label' => 'Label',
    'field_label_help' => 'A name for this Zoho organization in the manager.',
    'field_data_centre' => 'Data centre',
    'field_data_centre_help' => 'The Zoho data centre of the account (us, eu, in, au, jp, ca, sa, uk, ae, cn). Connect the account in aZoho after saving.',
    'field_client_id' => 'OAuth client id',
    'field_client_secret' => 'OAuth client secret',
    'field_client_help' => 'From the Zoho API Console. Leave empty to use AZOHO_CLIENT_ID and AZOHO_CLIENT_SECRET from the environment.',
];
