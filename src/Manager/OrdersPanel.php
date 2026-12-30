<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Manager;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aZoho\Delivery\OrdersSubscriber;
use Elcreator\aZoho\Delivery\WaitingDeliveries;
use Elcreator\aZoho\Differences\AcceptedDifferences;
use Elcreator\aZoho\Differences\InvoiceLedger;
use Elcreator\aZoho\Exceptions\NotOurOrder;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Issuer\OrderClaims;
use Elcreator\aZoho\Jobs\PushJob;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\ZohoLinks;
use Illuminate\Support\Facades\DB;

/**
 * The Orders part of the Zoho tab: the invoices aZoho exported, as last stored, and what keeps an order from being
 * settled. A list belongs to one connection, so that the indexes of `azoho_documents` carry it; an order is looked up in all.
 */
final class OrdersPanel
{
    use RendersHtml;

    private const PAGE = 20;

    /** The filter values for open invoices that differ from their order, and for those whose difference was accepted. */
    private const DIFFERS = 'differs';
    private const ACCEPTED = 'differs_accepted';

    private const STATUSES = [InvoiceDocuments::DRAFT, 'sent', 'viewed', 'unpaid', 'overdue', 'partially_paid', 'paid', InvoiceDocuments::VOID, InvoiceDocuments::DELETED];

    private const DEFAULT_TYPE = 'scommerce.order';

    public function __construct(private readonly WaitingDeliveries $waiting, private readonly OrderSource $orders, private readonly OrderClaims $claims, private readonly InvoiceLedger $ledger,
        private readonly ?AccountantRefunds $refunds = null)
    {
    }

    /**
     * @param non-empty-list<Connection> $all
     * @param array<string, string> $filters
     */
    public function render(array $all, array $filters, bool $manage, Ui $ui): string
    {
        $q = (string) ($filters['q'] ?? '');
        $status = preg_match('/^[a-z_]{1,32}$/D', (string) ($filters['status'] ?? '')) === 1 ? $filters['status'] : '';
        $wanted = (string) ($filters['connection'] ?? '');
        $shown = match (true) {
            $wanted !== '' => array_values(array_filter($all, static fn (Connection $c) => $c->id() === $wanted)),
            $q !== '' => $all,
            default => [self::first($all)],
        };
        $page = self::page($filters);
        $choices = [self::DIFFERS => Lang::get('orders_differs'), self::ACCEPTED => Lang::get('orders_differs_accepted')];

        foreach (self::STATUSES as $value) {
            $choices[$value] = self::status($value);
        }

        $html = '<p class="af-muted">' . self::t('orders_help') . '</p>'
            . self::picker($all, $wanted !== '' || $q !== '' ? $wanted : self::first($all)->id(), $q !== '', $ui)
            . self::filters(ZohoTab::ORDERS, $wanted, $q, $status, $choices, $ui);

        if ($q === '' && $page === 1) {
            $html .= $this->waiting($shown[0], $ui);
        }

        $type = self::DEFAULT_TYPE;
        $rows = $this->rows($shown, $type, $q, $status, $page);
        $known = null;

        // Only now is the shop asked: for an order of another source, or one without an invoice.
        if ($q !== '' && $rows === [] && $page === 1 && ($known = $this->type($q)) !== null && $known !== $type) {
            $rows = $this->rows($shown, $type = $known, $q, $status, $page);
        }

        if ($rows === []) {
            return $html . ($q === '' || $page > 1 || $status !== '' ? '<p class="af-muted">' . self::t('list_empty') . '</p>' : $this->none($shown, $known, $type, $q, $manage, $ui));
        }

        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $complete = true;
        $cells = [];
        // aFina tells one order at a time, so a list asks only in a shop with several services.
        $others = $q !== '' || $this->claims->besideOthers();
        $accepted = AcceptedDifferences::of(array_map(static fn (object $row) => (int) $row->id, $rows));

        foreach ($shown as $connection) {
            $mine = array_filter($rows, static fn (object $row) => $row->connection_id === $connection->id());

            if ($mine === []) {
                continue;
            }

            $orders = array_values(array_unique(array_map(self::order(...), $mine), SORT_REGULAR));
            $waiting = $this->waiting->of($connection, $orders);
            $queued = array_map(static fn (array $order) => WaitingDeliveries::key(...$order), PushJob::unfinished($connection, $orders));
            $complete = $complete && $waiting['complete'];
            $asked = $this->ledger->asked($connection, array_map(static fn (object $row) => (string) $row->zoho_id, $mine));
            $tasks = $this->refunds?->ofOrders($connection, array_column($orders, 1)) ?? [];

            foreach ($mine as $at => $row) {
                $key = WaitingDeliveries::key(...self::order($row));
                $cells[$at] = $this->row($connection, $row, $accepted[(int) $row->id] ?? [], $asked[(string) $row->zoho_id] ?? [], $waiting['orders'][$key] ?? [], in_array($key, $queued, true), count($shown) > 1,
                    $others ? $this->claims->otherService($connection->environment(), ...self::order($row)) : null, $manage, $ui,
                    array_values(array_filter($tasks[(string) $row->local_id] ?? [], static fn (object $task) => $task->invoice_id === (string) $row->zoho_id)));
            }
        }

        ksort($cells);

        return $html . self::table(['list_order', 'orders_invoice', 'orders_total', 'orders_attention', ''], array_values($cells))
            . ($complete ? '' : '<p class="af-muted">' . self::t('orders_more_waiting', ['n' => WaitingDeliveries::PAYMENTS_READ]) . '</p>')
            . self::pager($page, $more, $ui);
    }

    /**
     * @param list<Connection> $connections
     * @return list<object> one more than a page when there are more
     */
    private function rows(array $connections, string $type, string $q, string $status, int $page): array
    {
        $query = DB::table(InvoiceDocuments::TABLE)->whereIn('connection_id', array_map(static fn (Connection $c) => $c->id(), $connections))->where('doc_type', InvoiceDocuments::TYPE);
        $q === '' || $query->where('local_type', $type)->where('local_id', $q);

        if ($status !== '') {
            match ($status) {
                self::DIFFERS => AcceptedDifferences::whereOpen($query->where('drift_flag', true)->whereNotIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED]), false),
                self::ACCEPTED => AcceptedDifferences::whereOpen($query),
                default => $query->where('status', $status),
            };
        }

        return $query->orderByDesc('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get(['id', 'connection_id', 'zoho_id', 'zoho_number', 'local_type', 'local_id', 'status', 'currency', 'total', 'balance', 'local_total', 'drift_flag', 'drift_note', 'last_seen_at'])->all();
    }

    /** What waits or failed over the connection: an order without an invoice has no row in the list. */
    private function waiting(Connection $connection, Ui $ui): string
    {
        $links = [];

        foreach ($this->waiting->counts($connection) as ['consumer' => $consumer, 'status' => $status, 'count' => $count]) {
            $label = ($consumer === OrdersSubscriber::consumer($connection->id()) ? 'orders_count_orders_' : 'orders_count_payments_') . $status;
            $links[] = '<a href="' . self::e($ui->url(['tab' => 'deliveries', 'consumer' => $consumer, 'status' => $status])) . '">' . self::t($label, ['n' => $count > WaitingDeliveries::COUNTED ? WaitingDeliveries::COUNTED . '+' : $count]) . '</a>';
        }

        return $links === [] ? '' : '<p class="af-alert af-warn">' . self::t('orders_count') . ' ' . implode(' · ', $links) . '</p>';
    }

    /**
     * @param list<object> $accepted every acceptance of the difference of this invoice, the latest first
     * @param list<string> $asked the fields aFina asks a person about
     * @param list<DeliveryRecord> $waiting
     * @param string|null $other the other service that has the order now
     * @param list<object> $tasks the refunds of the invoice left to the accountant
     * @return array{0: list<string>, 1: bool} the cells, and whether the order needs somebody
     */
    private function row(Connection $connection, object $row, array $accepted, array $asked, array $waiting, bool $queued, bool $named, ?string $other, bool $manage, Ui $ui, array $tasks = []): array
    {
        $url = ZohoLinks::invoice($connection, (string) $row->zoho_id);
        $money = static fn (mixed $amount): string => Decimal::round(Decimal::of((string) $amount), InvoiceBuilder::precision($connection, (string) $row->currency)) . ' ' . $row->currency;
        $open = !in_array($row->status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true);
        $number = (string) $row->zoho_number !== '' ? (string) $row->zoho_number : (string) $row->zoho_id;
        $class = match ($row->status) {
            'paid' => 'is-ok',
            InvoiceDocuments::DELETED => 'is-bad',
            'overdue' => 'is-warn',
            default => '',
        };
        $attention = [];

        if ($other !== null) {
            $attention[] = self::t($open ? 'orders_other_issuer_open' : 'orders_other_issuer', ['service' => $other]);
        }

        if ($row->status === InvoiceDocuments::DELETED) {
            $attention[] = self::t('orders_deleted');
        }

        // Nothing is left to correct on a void or deleted invoice.
        $differs = $open && (bool) $row->drift_flag;
        $agreed = $open && $accepted !== [] && $accepted[0]->ended_at === null ? $accepted[0] : null;

        if ($asked !== [] && $open) {
            $attention[] = self::t('orders_content', ['fields' => implode(', ', $asked)]) . ' ' . self::link($ui->url(['tab' => 'reviews']), 'orders_reviews');
        }

        if ($differs && $agreed === null) {
            $attention[] = self::t(match ($row->drift_note) {
                InvoiceDocuments::ORDER_CHANGED => 'orders_drift_changed',
                InvoiceDocuments::EDITED => 'orders_drift_edited',
                default => 'orders_drift',
            }, ['invoice' => $money($row->total), 'order' => $row->local_total === null ? '?' : $money($row->local_total)])
                . ($url === null ? '' : ' ' . self::link($url, 'orders_open', true));
        }

        $due = array_filter($waiting, WaitingDeliveries::isDue(...));
        $needs = count($attention) > ($other === null || $open ? 0 : 1) || count($waiting) > count($due);
        $agreed === null || $attention[] = self::badge(self::t('orders_accepted'), 'is-ok') . ' ' . self::acceptance($agreed, $money, $ui)
            . ($row->status === InvoiceDocuments::DRAFT ? ' ' . self::t('orders_accepted_draft') : '') . ($url === null ? '' : ' ' . self::link($url, 'orders_open', true));
        $attention = array_merge($attention, array_map(static fn (DeliveryRecord $delivery) => self::waits($delivery, (string) $row->local_id, $ui), $waiting));
        $needs = $needs || array_filter($tasks, static fn (object $task) => in_array($task->status, AccountantRefunds::OPEN, true)) !== [];
        $attention = array_merge($attention, array_map(static fn (object $task) => self::badge(self::t('refunds_status_' . $task->status), in_array($task->status, AccountantRefunds::OPEN, true) ? 'is-warn' : ($task->status === AccountantRefunds::DISMISSED ? '' : 'is-ok'))
            . ' ' . self::t('orders_refund_task', ['amount' => PaymentExporter::plain(Decimal::of((string) $task->amount), (string) $task->currency) . ' ' . $task->currency, 'date' => (string) $task->refunded_on])
            . ' ' . self::link($ui->url(['view' => ZohoTab::REFUNDS, 'task' => (string) $task->id, 'q' => null, 'status' => null, 'page' => null]), 'refunds_report'), $tasks));
        $actions = '';
        // The router refuses an action over any other connection.
        $manage = $manage && ConnectionRouter::exports($connection);

        if ($queued) {
            $attention[] = self::badge(self::t('orders_queued'));
        } elseif ($manage && $open && $other === null) {
            $actions .= self::push((string) $row->local_type, (string) $row->local_id, 'orders_push_again', $ui, true);
        }

        if ($manage && $open && $due === [] && array_filter($waiting, WaitingDeliveries::isCancellation(...)) !== []) {
            $actions .= self::void((string) $row->local_type, (string) $row->local_id, $ui);
        }

        if ($manage && $differs && $agreed === null && $row->local_total !== null) {
            $actions .= self::accept($row, $ui);
        }

        $past = array_filter($accepted, static fn (object $one) => $one->ended_at !== null);

        if ($past !== []) {
            $attention[] = '<details class="af-act"><summary>' . self::t('orders_accepted_past', ['n' => count($past)]) . '</summary>' . implode('', array_map(static fn (object $one) => '<p class="af-small">'
                . self::acceptance($one, $money, $ui) . ' ' . self::t('orders_accepted_ended', ['time' => $ui->time($one->ended_at . ' UTC')]) . ' '
                . self::t('orders_accepted_end_' . $one->end_reason) . '</p>', $past)) . '</details>';
        }

        return [[self::e((string) $row->local_id) . ($named ? '<div class="af-small af-muted">' . self::e(self::name($connection)) . '</div>' : '')
            . '<div class="af-small">' . self::link($ui->url(['tab' => 'deliveries', 'order' => $row->local_id]), 'orders_deliveries') . ' · '
            . self::link($ui->url(['tab' => 'documents', 'order' => $row->local_id]), 'orders_documents') . ' · '
            . self::link($ui->url(['view' => ZohoTab::LOG, 'connection' => $connection->id(), 'q' => $row->local_id, 'status' => null, 'page' => null]), 'view_log') . '</div>',
            ($url === null ? self::e($number) : '<a href="' . self::e($url) . '" target="_blank" rel="noopener noreferrer">' . self::e($number) . '</a>')
            . ' ' . self::badge(self::e(self::status((string) $row->status)), $class)
            . ($row->last_seen_at === null ? '' : '<div class="af-small af-muted">' . self::t('orders_seen', ['time' => $ui->time($row->last_seen_at . ' UTC')]) . '</div>'),
            '<span class="azoho-nowrap">' . self::e($money($row->total)) . '</span>' . ($row->balance === null ? '' : '<div class="af-small af-muted">' . self::t('orders_balance', ['amount' => $money($row->balance)]) . '</div>'),
            implode('', array_map(static fn (string $html) => '<div>' . $html . '</div>', $attention)), $actions], $needs];
    }

    /**
     * An order asked for that has no invoice aZoho knows of.
     *
     * @param list<Connection> $connections
     */
    private function none(array $connections, ?string $known, string $type, string $q, bool $manage, Ui $ui): string
    {
        $source = substr($type, 0, -strlen('.order'));
        $other = $known === null ? null : $this->other($q);
        $waits = [];
        $queued = false;

        foreach ($connections as $connection) {
            array_push($waits, ...($this->waiting->of($connection, [[$source, $q]])['orders'][WaitingDeliveries::key($source, $q)] ?? []));
            $queued = $queued || PushJob::unfinished($connection, [[$source, $q]]) !== [];
        }

        return '<p>' . self::t($known === null ? 'orders_unknown' : 'orders_none', ['order' => $q]) . ' '
            . self::link($ui->url(['tab' => 'deliveries', 'order' => $q]), 'orders_deliveries') . '</p>'
            . ($other === null ? '' : '<p class="af-muted">' . self::e($other->userMessage()) . '</p>')
            . implode('', array_map(static fn (DeliveryRecord $delivery) => '<p class="af-alert af-warn">' . self::waits($delivery, $q, $ui) . '</p>', $waits))
            . ($queued ? '<p>' . self::badge(self::t('orders_queued')) . '</p>' : ($manage && $known !== null && ($other === null || $other->undecided()) && array_filter($connections, ConnectionRouter::exports(...)) !== [] ? self::push($known, $q, 'orders_push', $ui) : ''));
    }

    /** Why an export by hand would be refused: another service has the order, or nobody is chosen yet. */
    private function other(string $order): ?NotOurOrder
    {
        try {
            $order = $this->orders->get($order);

            return InvoiceExporter::exportable($order) || $this->claims->foreign($order) ? $this->claims->expected($order) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** `{source}.order` of an order of the shop; null when it has none or cannot say. */
    private function type(string $order): ?string
    {
        try {
            return $this->orders->get($order)->source . '.order';
        } catch (\Throwable) {
            return null;
        }
    }

    private static function waits(DeliveryRecord $delivery, string $order, Ui $ui): string
    {
        $dead = $delivery->status === DeliveryStatus::DEAD;

        $text = match (true) {
            WaitingDeliveries::isDue($delivery) => self::badge(self::t('orders_void_due')) . ' ' . self::t('orders_void_due_help'),
            $dead => self::badge(self::t('orders_failed'), 'is-bad') . ' ' . self::problem(WaitingDeliveries::code($delivery), true) . ' ' . self::t('orders_stopped'),
            default => self::badge(self::t('orders_waits'), 'is-warn') . ' ' . self::problem(WaitingDeliveries::code($delivery))
                . (WaitingDeliveries::isCancellation($delivery) && $delivery->updatedAt !== null ? ' ' . self::t('orders_void_checked', ['time' => $ui->time($delivery->updatedAt->format(DATE_ATOM))]) : ''),
        };

        return $text . ' ' . self::link($ui->url(['tab' => 'deliveries', 'order' => $order, 'delivery' => $delivery->id]), 'orders_delivery');
    }

    private static function void(string $type, string $order, Ui $ui): string
    {
        $form = self::orderAction($type, $order, 'void', '<label>' . self::t('orders_reason') . '<input type="text" name="reason" required maxlength="500"></label>', 'orders_void', $ui);

        return $form === '' ? '' : '<details class="af-act"><summary>' . self::t('orders_void') . '</summary><p class="af-small">' . self::t('orders_void_help') . '</p>' . $form . '</details>';
    }

    /** @param \Closure(mixed): string $money */
    private static function acceptance(object $accepted, \Closure $money, Ui $ui): string
    {
        return self::t('orders_accepted_text', [
            'invoice' => $money($accepted->invoice_total),
            'order' => $money($accepted->order_total),
            'user' => ($accepted->accepted_by_name ?? '') !== '' ? $accepted->accepted_by_name : Lang::get('orders_accepted_manager', ['id' => $accepted->accepted_by]),
            'time' => $ui->time($accepted->accepted_at . ' UTC'),
        ]) . ' ' . self::t('orders_accepted_reason') . ' ' . self::e((string) $accepted->reason);
    }

    /** The form names the totals the person sees, so that no other pair is accepted. */
    private static function accept(object $row, Ui $ui): string
    {
        $fields = '<input type="hidden" name="invoice_total" value="' . self::e(Decimal::of((string) $row->total)) . '"><input type="hidden" name="order_total" value="' . self::e(Decimal::of((string) $row->local_total)) . '">'
            . '<label>' . self::t('orders_reason') . '<input type="text" name="reason" required maxlength="500"></label>';
        $form = self::orderAction((string) $row->local_type, (string) $row->local_id, 'accept-difference', $fields, 'orders_accept', $ui);

        return $form === '' ? '' : '<details class="af-act"><summary>' . self::t('orders_accept') . '</summary><p class="af-small">' . self::t('orders_accept_help') . '</p>' . $form . '</details>';
    }

    /** @return array{0: string, 1: string} source and local id */
    private static function order(object $row): array
    {
        return [(string) preg_replace('/\.order$/D', '', (string) $row->local_type), (string) $row->local_id];
    }

    /** A status aZoho does not know is shown as Zoho names it. */
    private static function status(string $status): string
    {
        return in_array($status, self::STATUSES, true) ? Lang::get('invoice_status_' . $status) : $status;
    }
}
