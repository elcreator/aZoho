<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Manager;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Support\Lang;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Sync log part of the Zoho tab: what aZoho wrote to Zoho over one connection, from aFina's operations. A request,
 * an error text and most of a result may hold personal data or an answer of Zoho, so only codes, ids and numbers are shown.
 */
final class LogPanel
{
    use RendersHtml;

    private const TABLE = 'afina_operations';
    private const PAGE = 50;

    /** The writes whose key names an order. */
    private const OF_ORDER = ['invoice.create', 'invoice.update_draft', 'invoice.mark_sent', 'invoice.email', 'invoice.void'];
    private const OPERATIONS = [...self::OF_ORDER, 'contact.create', 'contact.update', 'item.create', 'payment.create', 'creditnote.create', 'creditnote.apply', 'creditnote.refund'];

    /**
     * @param non-empty-list<Connection> $all
     * @param array<string, string> $filters
     */
    public function render(array $all, array $filters, Ui $ui): string
    {
        $wanted = (string) ($filters['connection'] ?? '');
        $connection = array_values(array_filter($all, static fn (Connection $c) => $c->id() === $wanted))[0] ?? self::first($all);
        $q = (string) ($filters['q'] ?? '');
        $state = OperationState::tryFrom((string) ($filters['status'] ?? ''));
        $page = self::page($filters);
        $choices = [];

        foreach (OperationState::cases() as $case) {
            $choices[$case->value] = Lang::get('log_state_' . $case->value);
        }

        $rows = DB::table(self::TABLE)->where('connection_id', $connection->id())->where('scope', ZohoOperations::SCOPE)
            ->when($state !== null, static fn (Builder $query) => $query->where('state', $state->value))
            ->when($q !== '', static fn (Builder $query) => self::ofOrder($query, $connection->id(), $q))
            ->orderByDesc('created_at')->orderByDesc('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get(['idempotency_key', 'target', 'state', 'result', 'attempts', 'last_error', 'created_at', 'finished_at'])->all();
        $html = '<p class="af-muted">' . self::t('log_help') . '</p>' . self::picker($all, $connection->id(), false, $ui)
            . self::filters(ZohoTab::LOG, $wanted, $q, $state?->value ?? '', $choices, $ui);

        if ($rows === []) {
            return $html . '<p class="af-muted">' . self::t('list_empty') . '</p>';
        }

        return $html . self::table(['list_time', 'log_operation', 'log_subject', 'list_status', 'log_zoho_id', 'list_attempts', 'log_duration'],
            implode('', array_map(static fn (object $row) => self::row($connection, $row, $choices, $ui), array_slice($rows, 0, self::PAGE))))
            . self::pager($page, count($rows) > self::PAGE, $ui);
    }

    /** Ranges of the unique key instead of LIKE, whose wildcards an order id may hold. */
    private static function ofOrder(Builder $query, string $connection, string $order): void
    {
        $query->where(static function (Builder $any) use ($connection, $order): void {
            foreach (self::OF_ORDER as $operation) {
                $key = ZohoOperations::key($connection, $operation, 'scommerce.order-' . $order);
                // '0' follows '/' in ASCII: everything below the key.
                $any->orWhere('idempotency_key', $key)->orWhere(static fn (Builder $q) => $q->where('idempotency_key', '>=', $key . '/')->where('idempotency_key', '<', $key . '0'));
            }
        });
    }

    /** @param array<string, string> $states */
    private static function row(Connection $connection, object $row, array $states, Ui $ui): string
    {
        $prefix = 'azoho/' . $connection->id() . '/' . $row->target . '/';
        $subject = str_starts_with((string) $row->idempotency_key, $prefix) ? explode('/', substr((string) $row->idempotency_key, strlen($prefix)))[0] : '';
        $order = preg_match('/^scommerce\.order-([0-9]+)$/D', $subject, $m) === 1 ? $m[1] : null;
        $result = json_decode((string) $row->result, true);
        $ids = array_filter(array_map(static fn (string $field) => self::id($result[$field] ?? null), ['zoho_id', 'number']));
        $class = match ($row->state) {
            OperationState::SUCCEEDED->value => 'is-ok',
            OperationState::FAILED->value => 'is-bad',
            OperationState::UNKNOWN->value => 'is-warn',
            default => '',
        };
        $code = $row->last_error === null || $row->state === OperationState::SUCCEEDED->value ? null : ErrorCode::of((string) $row->last_error);
        $problem = $code === null ? '' : '<div>' . self::problem($code) . '</div>';

        return '<tr><td class="af-small">' . self::e($ui->time((string) $row->created_at)) . '</td>'
            . '<td>' . (in_array($row->target, self::OPERATIONS, true) ? self::t('log_op_' . str_replace('.', '_', $row->target)) : '<code>' . self::e((string) $row->target) . '</code>') . '</td>'
            . '<td>' . ($order === null ? '<code>' . self::e($subject) . '</code>'
                : '<a href="' . self::e($ui->url(['view' => ZohoTab::ORDERS, 'connection' => $connection->id(), 'q' => $order, 'status' => null, 'page' => null])) . '">' . self::t('poll_order', ['order' => $order]) . '</a>') . '</td>'
            . '<td>' . self::badge(self::e($states[$row->state] ?? (string) $row->state), $class) . $problem . '</td>'
            . '<td>' . self::e(implode(' · ', $ids)) . '</td><td>' . (int) $row->attempts . '</td>'
            . '<td>' . ($row->finished_at === null ? '' : self::t('log_seconds', ['n' => number_format(abs(Carbon::parse($row->created_at)->diffInMilliseconds(Carbon::parse($row->finished_at))) / 1000, 1, '.', '')])) . '</td></tr>';
    }

    /** An id or document number; anything that does not look like one is left out. */
    private static function id(mixed $value): string
    {
        return is_scalar($value) && preg_match('~^[\p{L}0-9._/#-]{1,64}$~uD', (string) $value) === 1 ? (string) $value : '';
    }
}
