<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

/**
 * The Zoho Books scopes aZoho asks for (§7.4): the minimal set for the Gate A features.
 * DELETE scopes are never requested. Items under `settings` and the chart of accounts under
 * `accountants` are to verify (docs/zoho-api-notes.md).
 */
final class Scopes
{
    public const BOOKS = [
        'ZohoBooks.settings.READ',
        'ZohoBooks.settings.CREATE',
        'ZohoBooks.accountants.READ',
        'ZohoBooks.contacts.CREATE',
        'ZohoBooks.contacts.READ',
        'ZohoBooks.contacts.UPDATE',
        'ZohoBooks.invoices.CREATE',
        'ZohoBooks.invoices.READ',
        'ZohoBooks.invoices.UPDATE',
        'ZohoBooks.customerpayments.CREATE',
        'ZohoBooks.customerpayments.READ',
        'ZohoBooks.creditnotes.CREATE',
        'ZohoBooks.creditnotes.READ',
        'ZohoBooks.creditnotes.UPDATE',
    ];

    /** @return list<string> */
    public static function required(): array
    {
        return self::BOOKS;
    }

    /** The comma-separated form for the authorize URL and the API console's self-client dialog. */
    public static function scopeString(): string
    {
        return implode(',', self::required());
    }

    /**
     * Required scopes not covered by `$granted`. `ZohoBooks.fullaccess.all` and
     * `ZohoBooks.<module>.ALL` cover their operations; comparison ignores case.
     *
     * @param list<string> $granted
     * @return list<string>
     */
    public static function missing(array $granted): array
    {
        $have = array_map('strtolower', $granted);

        if (in_array('zohobooks.fullaccess.all', $have, true)) {
            return [];
        }

        return array_values(array_filter(self::required(), static function (string $scope) use ($have): bool {
            $module = explode('.', strtolower($scope))[1] ?? '';

            return !in_array(strtolower($scope), $have, true) && !in_array("zohobooks.{$module}.all", $have, true);
        }));
    }

    /** @return list<string> Zoho lists scopes comma-separated; spaces are tolerated */
    public static function parse(string $scope): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', $scope) ?: [])));
    }
}
