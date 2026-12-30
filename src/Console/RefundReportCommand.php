<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Illuminate\Console\Command;

/**
 * The reconciliation of one refund left to the accountant with the credit note found in Zoho, as the Refunds part of the Zoho tab shows
 * it; `--approve` records who agreed to it and why.
 */
class RefundReportCommand extends Command
{
    public const NAME = 'azoho:refund:report';

    protected $signature = self::NAME . ' {task : Id of the refund task}
        {--approve : Record that the reconciliation is approved}
        {--user=0 : Manager id of the person who approves}
        {--name= : Name of the person who approves}
        {--reason= : Why it is approved, also with a difference}';

    protected $description = 'Show how the credit note made in Zoho compares with a refund of the shop, and approve it; only reads Zoho.';

    public function handle(AccountantRefunds $tasks): int
    {
        $task = $tasks->find((int) $this->argument('task'));

        if ($task === null) {
            $this->error('[azoho:refund:report] no such refund task.');

            return self::FAILURE;
        }

        $this->line(sprintf('Refund task %d of order %s: credit note to invoice %s for %s %s, returned %s on %s, reference %s. Status: %s.', $task->id, $task->local_id,
            $task->invoice_number ?: $task->invoice_id, AccountantRefunds::details($task)['amount'], $task->currency, AccountantRefunds::details($task)['returned'],
            $task->refunded_on, $task->reference, $task->status));

        if (($task->ledger_state ?? null) !== null) {
            $this->line("aFina's correction ledger: {$task->ledger_state}" . ($task->ledger_refusal === null ? '' : " ({$task->ledger_refusal})") . '.');
        }

        $report = json_decode((string) ($task->report ?? ''), true);

        if (!is_array($report)) {
            $this->line('No credit note was found in Zoho for it yet.');
        } else {
            $this->line('Credit note ' . ($task->creditnote_number ?: $task->creditnote_id) . ', checked ' . $task->checked_at . ' UTC.');
            $this->table(['Field', 'Shop', 'Zoho', 'Result'], array_map(static fn (array $c) => [$c['field'], $c['expected'], $c['actual'], $c['result']], (array) $report['checks']));
        }

        if ($task->approved_at !== null) {
            $this->line(($task->status === AccountantRefunds::APPROVED ? 'Approved' : 'Approved for an earlier reconciliation') . " by {$task->approved_by_name} ({$task->approved_by}) at {$task->approved_at} UTC: {$task->approval_reason}");
        }

        if ($task->status === AccountantRefunds::DISMISSED) {
            $this->line("Dismissed by {$task->dismissed_by_name} ({$task->dismissed_by}) at " . gmdate('Y-m-d H:i:s', (int) $task->dismissed_ts) . " UTC: {$task->dismissal_reason}");
        }

        if (!$this->option('approve')) {
            return self::SUCCESS;
        }

        try {
            $name = trim((string) $this->option('name'));
            $task = $tasks->approve((int) $task->id, max(0, (int) $this->option('user')), $name === '' ? 'console' : $name, (string) $this->option('reason'));
        } catch (AZohoException $e) {
            $this->error('[azoho:refund:report] ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info("Approved by {$task->approved_by_name} at {$task->approved_at} UTC.");

        return self::SUCCESS;
    }
}
