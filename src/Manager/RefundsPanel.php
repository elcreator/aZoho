<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Manager;

use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\CreditNoteReconciler;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\ZohoLinks;

/**
 * The Refunds part of the Zoho tab: the refunds left to the accountant, and the reconciliation of one with the credit note found in Zoho,
 * which the accountant approves here. Only reads, besides the two actions of `azoho_credit_notes`.
 */
final class RefundsPanel
{
    use RendersHtml;

    private const PAGE = 20;

    public function __construct(private readonly AccountantRefunds $tasks, private readonly RefundExporter $refunds)
    {
    }

    /**
     * @param list<Connection> $all
     * @param array<string, string> $filters
     * @param bool $decide whether the manager may approve and queue (`azoho_credit_notes`)
     */
    public function render(array $all, array $filters, bool $decide, Ui $ui): string
    {
        $byId = [];

        foreach ($all as $connection) {
            $byId[$connection->id()] = $connection;
        }

        $task = preg_match('/^[1-9][0-9]{0,17}$/D', (string) ($filters['task'] ?? '')) === 1 ? $this->tasks->find((int) $filters['task']) : null;

        if ($task !== null && isset($byId[(string) $task->connection_id])) {
            return $this->report($byId[(string) $task->connection_id], $task, $decide, $ui);
        }

        $wanted = isset($byId[(string) ($filters['connection'] ?? '')]) ? (string) $filters['connection'] : '';
        $q = (string) ($filters['q'] ?? '');
        $status = (string) ($filters['status'] ?? '');
        $statuses = match ($status) {
            'open' => AccountantRefunds::OPEN,
            AccountantRefunds::WAITING, AccountantRefunds::DIFFERS, AccountantRefunds::MATCHED, AccountantRefunds::APPROVED, AccountantRefunds::DISMISSED => [$status],
            default => [],
        };
        $page = self::page($filters);
        $rows = $this->tasks->list($wanted === '' ? null : $wanted, $statuses, ($page - 1) * self::PAGE, self::PAGE + 1, $q === '' ? null : $q);
        $choices = ['open' => Lang::get('refunds_open')];

        foreach ([AccountantRefunds::WAITING, AccountantRefunds::DIFFERS, AccountantRefunds::MATCHED, AccountantRefunds::APPROVED, AccountantRefunds::DISMISSED] as $value) {
            $choices[$value] = Lang::get('refunds_status_' . $value);
        }

        $html = '<p class="af-muted">' . self::t('refunds_help') . '</p>' . self::picker($all, $wanted, true, $ui)
            . self::filters(ZohoTab::REFUNDS, $wanted, $q, $status, $choices, $ui);

        foreach ($decide ? $all : [] as $connection) {
            if ($this->refunds->mode($connection) === RefundExporter::ACCOUNTANT && ($wanted === '' || $wanted === $connection->id())) {
                $html .= '<details class="af-act"><summary>' . self::t('refunds_backlog', ['connection' => self::name($connection)]) . '</summary><p class="af-small">'
                    . self::t('refunds_backlog_help') . '</p>' . self::post('connections/' . $connection->id() . '/refund-tasks/queue', '', 'refunds_backlog_button', $ui) . '</details>';
            }
        }

        if ($rows === []) {
            return $html . '<p class="af-muted">' . self::t('refunds_none') . '</p>';
        }

        $cells = array_map(fn (object $row) => self::row($byId[(string) $row->connection_id] ?? null, $row, count($all) > 1, $ui), array_slice($rows, 0, self::PAGE));

        return $html . self::table(['list_time', 'list_order', 'orders_invoice', 'refunds_amount', 'refunds_returned', 'list_status', ''], $cells)
            . self::pager($page, count($rows) > self::PAGE, $ui);
    }

    /** What the task holds in aFina's correction ledger, with the ledger's reason when it refused. */
    private static function ledger(object $task): string
    {
        return match ($task->ledger_state ?? null) {
            AccountantRefunds::LEDGER_RESERVED => self::t('refunds_ledger_reserved'),
            AccountantRefunds::LEDGER_NOT_RESERVED => self::t('refunds_ledger_not_reserved'),
            AccountantRefunds::LEDGER_REFUSED => self::t('refunds_ledger_refused', ['reason' => (string) $task->ledger_refusal]),
            AccountantRefunds::LEDGER_RELEASING => self::t('refunds_ledger_releasing'),
            AccountantRefunds::LEDGER_RELEASED => self::t('refunds_ledger_released'),
            default => self::t('refunds_ledger_none'),
        };
    }

    /** @return array{0: list<string>, 1: bool} */
    private static function row(?Connection $connection, object $task, bool $named, Ui $ui): array
    {
        return [[
            '<span class="af-small">' . self::e($ui->time($task->created_at . ' UTC')) . '</span>',
            '<a href="' . self::e($ui->url(['view' => ZohoTab::ORDERS, 'connection' => null, 'q' => $task->local_id, 'status' => null, 'page' => null])) . '">' . self::e((string) $task->local_id) . '</a>'
                . ($named && $connection !== null ? '<div class="af-small af-muted">' . self::e(self::name($connection)) . '</div>' : ''),
            self::invoice($connection, $task),
            '<span class="azoho-nowrap">' . self::e(self::money($task->amount, $task)) . '</span>',
            '<span class="azoho-nowrap">' . self::e(self::money($task->returned, $task)) . '</span><div class="af-small af-muted">'
                . self::e(trim($task->refunded_on . ' ' . ($task->method_code ?? ''))) . '</div>',
            self::state($task),
            self::link($ui->url(['view' => ZohoTab::REFUNDS, 'task' => (string) $task->id, 'page' => null]), 'refunds_report'),
        ], in_array($task->status, AccountantRefunds::OPEN, true)];
    }

    private function report(Connection $connection, object $task, bool $decide, Ui $ui): string
    {
        $creditNote = $task->creditnote_id === null ? ($task->creditnote_number === null ? self::t('refunds_no_credit_note') : self::e((string) $task->creditnote_number))
            : self::outside(ZohoLinks::creditNote($connection, (string) $task->creditnote_id), (string) ($task->creditnote_number ?: $task->creditnote_id));
        $html = '<p>' . self::link($ui->url(['view' => ZohoTab::REFUNDS, 'task' => null]), 'refunds_back') . '</p>'
            . '<h3>' . self::t('refunds_report_title', ['order' => (string) $task->local_id]) . '</h3>'
            . '<p class="af-muted">' . self::t('refunds_task_text', ['invoice' => (string) ($task->invoice_number ?: $task->invoice_id), 'amount' => self::money($task->amount, $task),
                'returned' => self::money($task->returned, $task), 'date' => (string) $task->refunded_on, 'reference' => (string) $task->reference]) . '</p>'
            . self::facts([
                [self::t('list_status'), self::state($task)],
                [self::t('orders_invoice'), self::invoice($connection, $task)],
                [self::t('refunds_credit_note'), $creditNote],
                [self::t('refunds_method'), self::e(implode(' / ', array_filter([(string) $task->method_code, (string) $task->payment_mode, (string) $task->account_id])))],
                [self::t('refunds_reference'), self::e((string) $task->reference) . ($task->provider_ref === null ? '' : ' · ' . self::e((string) $task->provider_ref))],
                [self::t('refunds_checked'), $task->checked_at === null ? self::t('refunds_not_checked') : self::e($ui->time($task->checked_at . ' UTC'))],
                [self::t('refunds_ledger'), self::ledger($task)],
            ]);
        $report = json_decode((string) ($task->report ?? ''), true);

        if (is_array($report) && is_array($report['checks'] ?? null)) {
            $html .= self::table(['refunds_field', 'refunds_shop', 'refunds_zoho', 'refunds_result'], array_map(static fn (array $check) => [[
                self::t('refunds_field_' . $check['field']), self::e((string) $check['expected']), self::e((string) $check['actual']),
                self::badge(self::t('refunds_result_' . $check['result']), match ($check['result']) {
                    CreditNoteReconciler::OK => 'is-ok',
                    CreditNoteReconciler::DIFFERS => 'is-bad',
                    default => '',
                }),
            ], $check['result'] === CreditNoteReconciler::DIFFERS], array_filter($report['checks'], is_array(...))));
        }

        if ($task->status === AccountantRefunds::APPROVED) {
            return $html . '<p>' . self::badge(self::t('refunds_status_approved'), 'is-ok') . ' ' . self::t('refunds_approved_text', [
                'user' => (string) ($task->approved_by_name ?: $task->approved_by), 'time' => $ui->time($task->approved_at . ' UTC')]) . ' ' . self::e((string) $task->approval_reason) . '</p>';
        }

        if ($task->status === AccountantRefunds::DISMISSED) {
            return $html . '<p>' . self::badge(self::t('refunds_status_dismissed'), '') . ' ' . self::t('refunds_approved_text', [
                'user' => (string) ($task->dismissed_by_name ?: $task->dismissed_by), 'time' => $ui->time('@' . $task->dismissed_ts)]) . ' ' . self::e((string) $task->dismissal_reason) . '</p>';
        }

        if ($decide && $task->creditnote_id !== null) {
            $html .= '<details class="af-act" open><summary>' . self::t('refunds_approve') . '</summary><p class="af-small">' . self::t('refunds_approve_help') . '</p>'
                . self::post('refund-tasks/' . (int) $task->id . '/approve', '<label>' . self::t('orders_reason') . '<input type="text" name="reason" required maxlength="500"></label>', 'refunds_approve', $ui)
                . '</details>';
        }

        if ($decide && in_array($task->status, AccountantRefunds::OPEN, true)) {
            $html .= '<details class="af-act"><summary>' . self::t('refunds_dismiss') . '</summary><p class="af-small">' . self::t('refunds_dismiss_help') . '</p>'
                . self::post('refund-tasks/' . (int) $task->id . '/dismiss', '<label>' . self::t('orders_reason') . '<input type="text" name="reason" required maxlength="500"></label>', 'refunds_dismiss', $ui)
                . '</details>';
        }

        return $html;
    }

    private static function invoice(?Connection $connection, object $task): string
    {
        $number = (string) ($task->invoice_number ?: $task->invoice_id);

        return $connection === null ? self::e($number) : self::outside(ZohoLinks::invoice($connection, (string) $task->invoice_id), $number);
    }

    private static function outside(?string $url, string $label): string
    {
        return $url === null ? self::e($label) : '<a href="' . self::e($url) . '" target="_blank" rel="noopener noreferrer">' . self::e($label) . '</a>';
    }

    private static function state(object $task): string
    {
        return self::badge(self::t('refunds_status_' . $task->status), match ($task->status) {
            AccountantRefunds::MATCHED, AccountantRefunds::APPROVED => 'is-ok',
            AccountantRefunds::DIFFERS => 'is-bad',
            AccountantRefunds::DISMISSED => '',
            default => 'is-warn',
        });
    }

    private static function money(mixed $amount, object $task): string
    {
        return PaymentExporter::plain(Decimal::of((string) $amount), (string) $task->currency) . ' ' . $task->currency;
    }
}
