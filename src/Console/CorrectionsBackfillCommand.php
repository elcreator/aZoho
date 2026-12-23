<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Refunds\CorrectionBackfill;
use Illuminate\Console\Command;

/** Lists, and with --apply records, the credit notes of exported invoices that have no correction in aFina's correction ledger. */
class CorrectionsBackfillCommand extends Command
{
    public const NAME = 'azoho:corrections:backfill';

    protected $signature = self::NAME . ' {connection : Connection id or key} {--apply : Record them; without it nothing is written}';

    protected $description = "List the credit notes of exported invoices that aFina's correction ledger does not hold; record them with --apply. Only reads Zoho.";

    private const MADE_BY = [CorrectionBackfill::MADE_BY_AZOHO => 'made by aZoho', CorrectionBackfill::MADE_FOR_TASK => "the accountant's, for a task",
        CorrectionBackfill::MADE_BY_HAND => 'made in Zoho for no task'];

    public function handle(ZohoConnections $connections, CorrectionBackfill $backfill): int
    {
        $wanted = (string) $this->argument('connection');
        $apply = (bool) $this->option('apply');

        foreach ($connections->all() as $connection) {
            if (!in_array($wanted, [$connection->id(), $connection->accountKey()], true)) {
                continue;
            }

            $label = '[' . self::NAME . "] {$connection->accountKey()}: ";

            try {
                $result = $backfill->run($connection, $apply);
            } catch (AZohoException $e) {
                $this->error($label . $e->getMessage() . ($apply ? ' Run it again to go on.' : ''));

                return self::FAILURE;
            }

            if (!$result['ledger']) {
                $this->line($label . "this aFina has no correction ledger, or its migrations have not run: nothing to record.");

                return self::SUCCESS;
            }

            foreach ($result['notes'] as $note) {
                $this->line('  ' . self::describe($note));
            }

            $this->line($label . self::summary($result, $apply));

            return self::SUCCESS;
        }

        $this->error('[' . self::NAME . '] no matching connection.');

        return self::FAILURE;
    }

    /** @param array<string, string> $note */
    private static function describe(array $note): string
    {
        $what = "Zoho credit note {$note['number']} (id {$note['creditnote_id']}) of invoice {$note['invoice']}, {$note['total']} {$note['currency']}, "
            . (self::MADE_BY[$note['made_by']] ?? $note['made_by']);

        return $what . match ($note['outcome']) {
            'recorded' => ": recorded under {$note['key']}.",
            'refused' => ": the ledger refused it ({$note['reason']}).",
            'unsettled' => ": recorded under {$note['key']}, but the ledger refused its settlement ({$note['reason']}); a later run tries it again.",
            default => ": to record under {$note['key']}.",
        };
    }

    /** @param array<string, mixed> $result */
    private static function summary(array $result, bool $apply): string
    {
        $count = static fn (string $outcome): int => count(array_filter($result['notes'], static fn (array $n) => $n['outcome'] === $outcome));
        $text = match (true) {
            $result['notes'] === [] => 'nothing to record.',
            $apply => $count('recorded') . ' recorded, ' . $count('refused') . ' refused by the ledger'
                . ($count('unsettled') > 0 ? ', ' . $count('unsettled') . ' recorded with their settlement refused.' : '.'),
            default => $count('listed') . ' to record; nothing was written. Add --apply to record them.',
        };
        $skipped = array_filter($result['skipped']);

        if ($skipped !== []) {
            $text .= ' Skipped: ' . implode(', ', array_map(static fn (string $why, int $n) => "{$n} {$why}", array_keys($skipped), $skipped)) . '.';
        }

        if ($result['stopped'] !== null) {
            $text .= " Stopped early ({$result['stopped']}), to keep within the connection's Zoho budget: run it again"
                . ($apply ? ' with --apply to go on.' : '.');
        }

        return $text;
    }
}
