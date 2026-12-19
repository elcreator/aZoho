<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Manager;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Support\Lang;

/** What the parts of the Zoho tab share. aFina prints their HTML as it is, so every value goes through `e()`. */
trait RendersHtml
{
    private static function name(Connection $connection): string
    {
        $label = self::text($connection->config()['label'] ?? null);

        return $label === '' || $label === $connection->accountKey() ? $connection->accountKey() : $label . ' (' . $connection->accountKey() . ')';
    }

    /**
     * The connection a list starts with: one that exports, when there is one.
     *
     * @param non-empty-list<Connection> $all
     */
    private static function first(array $all): Connection
    {
        foreach ($all as $connection) {
            if ($connection->status() !== 'disabled' && ($connection->config()['export_enabled'] ?? false) === true) {
                return $connection;
            }
        }

        return $all[0];
    }

    /**
     * Links that narrow the shown part to one connection; nothing with a single one.
     *
     * @param list<Connection> $all
     */
    private static function picker(array $all, string $wanted, bool $withAll, Ui $ui): string
    {
        if (count($all) < 2) {
            return '';
        }

        $link = static fn (?string $id, string $html) => $wanted === (string) $id ? '<strong class="azoho-chosen" aria-current="true">' . $html . '</strong>'
            : '<a href="' . self::e($ui->url(['connection' => $id, 'page' => null])) . '">' . $html . '</a>';

        return '<p class="azoho-picker">' . implode(' ', [
            ...($withAll ? [$link(null, self::t('tab_all_connections'))] : []),
            ...array_map(static fn (Connection $c) => $link($c->id(), self::e(self::name($c))), $all),
        ]) . '</p>';
    }

    /**
     * The filter form of a list: an order id and a choice.
     *
     * @param array<string, string> $choices value => plain label
     */
    private static function filters(string $view, string $connection, string $q, string $status, array $choices, Ui $ui): string
    {
        $html = '<form class="af-filters" method="get" action="' . self::e($ui->moduleUrl) . '">';

        foreach (['tab' => $ui->tab, 'view' => $view, 'connection' => $connection] as $name => $value) {
            $html .= $value === '' ? '' : '<input type="hidden" name="' . $name . '" value="' . self::e($value) . '">';
        }

        $html .= '<label>' . self::t('list_order') . '<input type="text" name="q" maxlength="64" value="' . self::e($q) . '"></label>'
            . '<label>' . self::t('list_status') . '<select name="status"><option value="">' . self::t('list_all') . '</option>';

        foreach ($choices as $value => $label) {
            $html .= '<option value="' . self::e((string) $value) . '"' . ($status === (string) $value ? ' selected' : '') . '>' . self::e($label) . '</option>';
        }

        return $html . '</select></label><button type="submit" class="af-btn is-plain">' . self::t('list_filter') . '</button> '
            . self::link($ui->url(['view' => $view, 'q' => null, 'status' => null, 'page' => null]), 'list_reset') . '</form>';
    }

    /**
     * A list whose rows become blocks on a narrow page. The roles keep it a table for screen readers there.
     *
     * @param list<string> $columns lang keys; '' for the actions
     * @param list<array{0: list<string>, 1?: bool}> $rows escaped cells, and whether the row needs somebody
     */
    private static function table(array $columns, array $rows): string
    {
        $labels = array_map(static fn (string $key) => $key === '' ? '' : self::t($key), $columns);
        $html = '';

        foreach ($rows as $row) {
            $html .= '<tr role="row"' . ($row[1] ?? false ? ' class="azoho-needs"' : '') . '>';

            foreach ($row[0] as $at => $cell) {
                $html .= '<td role="cell"' . ($labels[$at] === '' ? '' : ' data-label="' . $labels[$at] . '"') . '>' . $cell . '</td>';
            }

            $html .= '</tr>';
        }

        return '<div class="af-wrap"><table class="af-table azoho-list" role="table"><thead role="rowgroup"><tr role="row">'
            . implode('', array_map(static fn (string $label) => '<th scope="col" role="columnheader">' . $label . '</th>', $labels))
            . '</tr></thead><tbody role="rowgroup">' . $html . '</tbody></table></div>';
    }

    /**
     * A table of named values, without column names.
     *
     * @param list<list<string>> $rows escaped; the name first
     */
    private static function facts(array $rows): string
    {
        $html = '';

        foreach ($rows as $row) {
            $html .= '<tr role="row"><th scope="row" role="rowheader">' . $row[0] . '</th>'
                . implode('', array_map(static fn (string $cell) => '<td role="cell">' . $cell . '</td>', array_slice($row, 1))) . '</tr>';
        }

        return '<div class="af-wrap"><table class="af-table azoho-facts" role="table"><tbody role="rowgroup">' . $html . '</tbody></table></div>';
    }

    /** @param string $limit lang key of what is said when the list goes on behind the last page */
    private static function pager(int $page, bool $more, Ui $ui, string $limit = 'list_limit'): string
    {
        $end = $more && $page >= self::lastPage();

        return $page === 1 && !$more ? '' : '<nav class="af-pager">'
            . ($page > 1 ? self::link($ui->url(['page' => $page > 2 ? $page - 1 : null]), 'list_previous') : '')
            . '<span class="af-muted">' . self::t('list_page', ['n' => $page]) . '</span>'
            . ($more && !$end ? self::link($ui->url(['page' => $page + 1]), 'list_next') : '')
            . ($end ? '<span class="af-muted">' . self::t($limit) . '</span>' : '') . '</nav>';
    }

    /** A far page costs the database all rows before it, and a filter finds an old order. */
    private static function lastPage(): int
    {
        return 500;
    }

    /** @param array<string, string> $filters */
    private static function page(array $filters): int
    {
        $page = (string) ($filters['page'] ?? '');

        return preg_match('/^[0-9]{1,6}$/D', $page) === 1 ? max(1, min(self::lastPage(), (int) $page)) : 1;
    }

    /** @param string $fields escaped */
    private static function post(string $path, string $fields, string $button, Ui $ui, bool $quiet = false): string
    {
        // aZoho's module is mounted next to aFina's, whose address the page was opened with.
        $action = substr($ui->moduleUrl, 0, (int) strrpos($ui->moduleUrl, '/') + 1) . md5(aZohoServiceProvider::NAME) . '/' . $path;

        return '<form class="af-form" method="post" action="' . self::e($action) . '"><input type="hidden" name="_token" value="' . self::e($ui->csrf) . '">'
            . $fields . '<button type="submit" class="af-btn' . ($quiet ? ' is-plain' : '') . '">' . self::t($button) . '</button></form>';
    }

    /**
     * The form of an action on one order; '' for an order the routes do not take.
     *
     * @param string $fields escaped
     */
    private static function orderAction(string $localType, string $localId, string $action, string $fields, string $button, Ui $ui, bool $quiet = false): string
    {
        return preg_match('/^[a-z0-9_]{1,57}\.order$/D', $localType) === 1 && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $localId) === 1
            ? self::post("orders/{$localType}/{$localId}/{$action}", $fields, $button, $ui, $quiet) : '';
    }

    private static function push(string $localType, string $localId, string $button, Ui $ui, bool $quiet = false): string
    {
        return self::orderAction($localType, $localId, 'push', '', $button, $ui, $quiet);
    }

    /**
     * A code with its text from lang. Of any other failure only that it happened: its text may hold an answer of Zoho.
     *
     * @param bool $stopped nothing tries again, or that is not known: the text then promises nothing
     */
    private static function problem(?string $code, bool $stopped = false): string
    {
        if ($code === null || preg_match('/^[A-Za-z][A-Za-z0-9_]{2,63}$/D', $code) !== 1) {
            return self::t('list_no_code');
        }

        $key = 'error_' . strtolower($code);
        $text = $stopped ? self::stopped($key) : Lang::get($key);

        return '<code>' . self::e(strtoupper($code)) . '</code>' . ($text === Lang::PREFIX . $key ? '' : ' ' . self::e($text));
    }

    /** The plain text of `error_{code}` for a failure that nothing tries again. */
    private static function stopped(string $key): string
    {
        $final = str_replace('error_', 'stopped_', $key);
        $text = Lang::get($final);

        return str_ends_with($text, $final) ? Lang::get($key) : $text;
    }

    /** @param string $html escaped */
    private static function badge(string $html, string $class = ''): string
    {
        return '<span class="af-badge' . ($class === '' ? '' : ' ' . $class) . '">' . $html . '</span>';
    }

    private static function link(string $href, string $label, bool $outside = false): string
    {
        return '<a href="' . self::e($href) . '"' . ($outside ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . self::t($label) . '</a>';
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param array<string, scalar> $replace */
    private static function t(string $key, array $replace = []): string
    {
        return self::e(Lang::get($key, $replace));
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
