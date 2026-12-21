<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

/**
 * EVO manager permissions of aZoho. Checks read the stored role, never a browser session:
 * task handlers and console commands have none.
 */
final class Permissions
{
    public const GROUP = 'aZoho';
    public const GROUP_LANG_KEY = 'aZoho::global.permissions_group';

    /** Read screens, order status, log and failures. */
    public const VIEW = 'azoho_view';

    /** Everything else: connect, disconnect, mappings, exports, retries. */
    public const MANAGE = 'azoho_manage';

    /** The accountant's: approve the reconciliation of a refund with its credit note, and queue refunds as tasks. No connection settings. */
    public const CREDIT_NOTES = 'azoho_credit_notes';

    /** @var array<string, array{name: string, lang_key: string}> */
    public const ALL = [
        self::VIEW => ['name' => 'View aZoho', 'lang_key' => 'aZoho::global.permission_view'],
        self::MANAGE => ['name' => 'Manage aZoho', 'lang_key' => 'aZoho::global.permission_manage'],
        self::CREDIT_NOTES => ['name' => 'Reconcile credit notes in aZoho', 'lang_key' => 'aZoho::global.permission_credit_notes'],
    ];

    /** Granted to the Administrator role (id 1) only. */
    public const ADMINISTRATOR_DEFAULTS = [self::VIEW, self::MANAGE, self::CREDIT_NOTES];
}
