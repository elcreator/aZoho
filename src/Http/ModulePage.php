<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aZoho\Support\Lang;

/**
 * The page a person gets from aZoho's module when it is not sent on to aFina's module:
 * aFina's manager module is turned off, the legacy OAuth return carries an error, or the person
 * may not view aZoho. aZoho's screens live in aFina's module, so it lists the connections read-only
 * and says where they are managed. Every value is escaped; nothing comes from the request but the
 * whitelisted OAuth outcome.
 */
final class ModulePage
{
    /**
     * @param list<array<string, mixed>> $connections `ConnectionsController::view()` rows
     * @param ?string $afinaUrl aFina's connections tab, null when aFina's manager module is off
     */
    public static function render(array $connections, ?string $notice, ?string $afinaUrl, bool $forbidden = false): string
    {
        $body = '<h1>' . self::e(Lang::get('module_title')) . '</h1>';

        if ($forbidden) {
            return self::document($body . '<p class="azoho-error">' . self::e(Lang::get('module_forbidden')) . '</p>');
        }

        if ($notice !== null) {
            $body .= '<p class="azoho-error" role="status">' . self::e($notice) . '</p>';
        }

        $body .= $afinaUrl !== null
            ? '<p>' . self::e(Lang::get('module_managed_in_afina')) . '</p><p><a class="azoho-btn" href="' . self::e($afinaUrl) . '">'
                . self::e(Lang::get('module_open_afina')) . '</a></p>'
            : '<p>' . self::e(Lang::get('module_afina_off')) . '</p>';

        if ($connections === []) {
            return self::document($body . '<p>' . self::e(Lang::get('module_no_connections')) . '</p>');
        }

        $body .= '<table><thead><tr>';

        foreach (['module_col_label', 'module_col_data_centre', 'module_col_organization', 'module_col_status', 'module_col_export'] as $key) {
            $body .= '<th>' . self::e(Lang::get($key)) . '</th>';
        }

        $body .= '</tr></thead><tbody>';

        foreach ($connections as $c) {
            $organization = is_array($c['organization'] ?? null) ? (string) ($c['organization']['name'] ?? '') : '';
            $body .= '<tr><td>' . self::e((string) ($c['label'] ?? $c['key'] ?? '')) . '</td>'
                . '<td>' . self::e((string) ($c['data_centre'] ?? '-')) . '</td>'
                . '<td>' . self::e($organization !== '' ? $organization : (string) ($c['organization_id'] ?? '-')) . '</td>'
                . '<td>' . self::e((string) ($c['status'] ?? '-')) . '</td>'
                . '<td>' . self::e(Lang::get(!empty($c['export_enabled']) ? 'module_export_on' : 'module_export_off')) . '</td></tr>';
        }

        return self::document($body . '</tbody></table>');
    }

    /** A refused form of the Zoho tab: why, and the way back. */
    public static function refused(string $message, string $backUrl): string
    {
        return self::document('<h1>' . self::e(Lang::get('module_title')) . '</h1><p class="azoho-error" role="alert">' . self::e($message) . '</p>'
            . '<p><a class="azoho-btn" href="' . self::e($backUrl) . '">' . self::e(Lang::get('module_back')) . '</a></p>');
    }

    private static function document(string $body): string
    {
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e(Lang::get('module_title')) . '</title><style>'
            . 'body{font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;margin:0;padding:16px 20px;color:#1f2328;background:#fff}'
            . 'h1{font-size:18px;margin:0 0 12px}table{border-collapse:collapse;margin-top:12px}th,td{text-align:left;padding:6px 12px 6px 0;border-bottom:1px solid #d8dee4}'
            . '.azoho-error{color:#a40e26;background:#ffebe9;padding:8px 12px;border-radius:6px}'
            . '.azoho-btn{display:inline-block;padding:6px 12px;border:1px solid #1f6feb;border-radius:6px;color:#fff;background:#1f6feb;text-decoration:none}'
            . '@media (prefers-color-scheme: dark){body{color:#e6edf3;background:#0d1117}th,td{border-color:#30363d}.azoho-error{color:#ffa198;background:#3c1618}}'
            . '</style></head><body>' . $body . '</body></html>';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
