<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Manager;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aZoho\Delivery\WaitingDeliveries;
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
    private const SOURCE = 'scommerce';

    /** The writes whose key names an order. */
    private const OF_ORDER = ['invoice.create', 'invoice.update_draft', 'invoice.mark_sent', 'invoice.email', 'invoice.void'];

    /** In the order an export makes them, which tells the writes of one second apart: aFina stores whole seconds. */
    private const OPERATIONS = ['contact.create', 'contact.update', 'item.create', 'invoice.create', 'invoice.update_draft', 'invoice.mark_sent', 'invoice.email',
        'payment.create', 'creditnote.create', 'creditnote.apply', 'creditnote.refund', 'invoice.void'];

    public function __construct(private readonly WaitingDeliveries $waiting = new WaitingDeliveries())
    {
    }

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

        $shown = self::sorted(array_slice($rows, 0, self::PAGE));
        $deliveries = $this->deliveries($connection, $shown);

        return $html . self::table(['list_time', 'log_operation', 'log_subject', 'list_status', 'log_zoho_id', 'list_attempts', 'log_duration'],
            array_map(static fn (object $row) => self::row($connection, $row, $choices, $deliveries, $ui), $shown))
            . self::pager($page, count($rows) > self::PAGE, $ui);
    }

    /**
     * Newest first also within a second. Sorted here, as in the query it would keep an index from carrying the order.
     *
     * @param list<object> $rows
     * @return list<object>
     */
    private static function sorted(array $rows): array
    {
        $key = static fn (object $row) => [(string) $row->created_at, (string) ($row->finished_at ?? '9'), (int) array_search($row->target, self::OPERATIONS, true)];
        usort($rows, static fn (object $a, object $b) => $key($b) <=> $key($a));

        return $rows;
    }

    /**
     * The deliveries that wait or failed of the orders whose writes are not done; a write does not know its own delivery.
     *
     * @param list<object> $rows
     * @return array<string, list<DeliveryRecord>> by {@see WaitingDeliveries::key()}
     */
    private function deliveries(Connection $connection, array $rows): array
    {
        $pending = array_filter($rows, static fn (object $row) => $row->state === OperationState::PENDING->value);
        $orders = array_values(array_unique(array_filter(array_map(static fn (object $row) => self::order(self::subject($connection, $row)), $pending))));

        return $orders === [] ? [] : $this->waiting->of($connection, array_map(static fn (string $order) => [self::SOURCE, $order], $orders))['orders'];
    }

    /** Ranges of the unique key instead of LIKE, whose wildcards an order id may hold. */
    private static function ofOrder(Builder $query, string $connection, string $order): void
    {
        $query->where(static function (Builder $any) use ($connection, $order): void {
            foreach (self::OF_ORDER as $operation) {
                $key = ZohoOperations::key($connection, $operation, self::SOURCE . '.order-' . $order);
                // '0' follows '/' in ASCII: everything below the key.
                $any->orWhere('idempotency_key', $key)->orWhere(static fn (Builder $q) => $q->where('idempotency_key', '>=', $key . '/')->where('idempotency_key', '<', $key . '0'));
            }
        });
    }

    /** What the key of a write names: an order, a contact, an item. */
    private static function subject(Connection $connection, object $row): string
    {
        $prefix = 'azoho/' . $connection->id() . '/' . $row->target . '/';

        return str_starts_with((string) $row->idempotency_key, $prefix) ? explode('/', substr((string) $row->idempotency_key, strlen($prefix)))[0] : '';
    }

    private static function order(string $subject): ?string
    {
        return preg_match('/^' . self::SOURCE . '\.order-([0-9]+)$/D', $subject, $m) === 1 ? $m[1] : null;
    }

    /**
     * @param array<string, string> $states
     * @param array<string, list<DeliveryRecord>> $deliveries by {@see WaitingDeliveries::key()}
     * @return array{0: list<string>}
     */
    private static function row(Connection $connection, object $row, array $states, array $deliveries, Ui $ui): array
    {
        $subject = self::subject($connection, $row);
        $order = self::order($subject);
        $result = json_decode((string) $row->result, true);
        $ids = array_filter(array_map(static fn (string $field) => self::id($result[$field] ?? null), ['zoho_id', 'number']));
        $class = match ($row->state) {
            OperationState::SUCCEEDED->value => 'is-ok',
            OperationState::FAILED->value => 'is-bad',
            OperationState::UNKNOWN->value => 'is-warn',
            default => '',
        };
        $code = $row->last_error === null || $row->state === OperationState::SUCCEEDED->value ? null : ErrorCode::of((string) $row->last_error);
        // An unknown outcome is always looked up in Zoho first; whether a write that is not done runs again is not stored with it.
        $problem = $code === null ? '' : '<div>' . self::problem($code, $row->state !== OperationState::UNKNOWN->value) . '</div>';
        $of = $row->state === OperationState::PENDING->value && $order !== null ? $deliveries[WaitingDeliveries::key(self::SOURCE, $order)] ?? [] : [];

        if ($of !== []) {
            $dead = array_values(array_filter($of, static fn (DeliveryRecord $delivery) => $delivery->status === DeliveryStatus::DEAD));
            $problem .= '<div>' . self::t($dead === [] ? 'log_delivery_parked' : 'log_delivery_dead') . ' '
                . self::link($ui->url(['tab' => 'deliveries', 'order' => $order, 'delivery' => ($dead[0] ?? $of[0])->id]), 'orders_delivery') . '</div>';
        }

        $seconds = $row->finished_at === null ? null : (int) round(abs(Carbon::parse($row->created_at)->diffInMilliseconds(Carbon::parse($row->finished_at))) / 1000);

        return [['<span class="af-small">' . self::e($ui->time((string) $row->created_at)) . '</span>',
            (in_array($row->target, self::OPERATIONS, true) ? self::t('log_op_' . str_replace('.', '_', $row->target)) : '<code>' . self::e((string) $row->target) . '</code>'),
            ($order === null ? '<code>' . self::e($subject) . '</code>'
                : '<a href="' . self::e($ui->url(['view' => ZohoTab::ORDERS, 'connection' => $connection->id(), 'q' => $order, 'status' => null, 'page' => null])) . '">' . self::t('poll_order', ['order' => $order]) . '</a>'),
            self::badge(self::e($states[$row->state] ?? (string) $row->state), $class) . $problem,
            self::e(implode(' · ', $ids)), (string) (int) $row->attempts,
            match ($seconds) {
                null => '',
                0 => self::t('log_under_second'),
                default => self::t('log_seconds', ['n' => $seconds]),
            }]];
    }

    /** An id or document number; anything that does not look like one is left out. */
    private static function id(mixed $value): string
    {
        return is_scalar($value) && preg_match('~^[\p{L}0-9._/#-]{1,64}$~uD', (string) $value) === 1 ? (string) $value : '';
    }
}
