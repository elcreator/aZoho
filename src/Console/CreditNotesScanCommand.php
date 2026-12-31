<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Refunds\CreditNoteDiscovery;
use Illuminate\Console\Command;

/** Looks through all credit notes in Zoho for older ones the status check never stored; part by part, a dry run by default. */
class CreditNotesScanCommand extends Command
{
    public const NAME = 'azoho:creditnotes:scan';

    protected $signature = self::NAME . ' {connection : Account key or id of the connection}
        {--pages=10 : Lists of 200 credit notes to read in this run, one request each}
        {--apply : Store those that may concern the shop for the status check, and keep the place}';

    protected $description = 'Find older credit notes in Zoho that the status check never stored, and leave them to it with --apply. Only reads Zoho.';

    public function handle(ZohoConnections $connections, CreditNoteDiscovery $discovery): int
    {
        $wanted = (string) $this->argument('connection');
        $apply = (bool) $this->option('apply');

        foreach ($connections->all() as $connection) {
            if (!in_array($wanted, [$connection->id(), $connection->accountKey()], true)) {
                continue;
            }

            $label = '[' . self::NAME . "] {$connection->accountKey()}: ";

            if (!$discovery->wanted($connection)) {
                $this->error($label . 'refund.export is off, so the status check compares no credit notes.');

                return self::FAILURE;
            }

            try {
                $result = $discovery->scan($connection, $apply, max(1, (int) $this->option('pages')));
            } catch (AZohoException $e) {
                $this->error($label . $e->getMessage() . ($apply ? ' Run it again to go on.' : ''));

                return self::FAILURE;
            }

            $this->line($label . self::summary($result, $apply));
            $apply && $this->line($label . $discovery->olderWaiting($connection) . ' older credit notes wait for the status check, which reads up to ' . CreditNoteDiscovery::READS . ' at a time.');

            return self::SUCCESS;
        }

        $this->error('[' . self::NAME . '] no matching connection.');

        return self::FAILURE;
    }

    /** @param array<string, mixed> $result of {@see CreditNoteDiscovery::scan()} */
    private static function summary(array $result, bool $apply): string
    {
        $text = "{$result['seen']} credit notes looked at since the scan began" . ($result['created'] === null ? '' : ", made up to {$result['created']}")
            . ", {$result['stored']} " . ($apply ? 'stored.' : 'to store; nothing was written. Add --apply to store them.');

        return $text . ' ' . match ($result['stopped']) {
            null => 'The scan reached the end; the next one starts from the oldest again.',
            'other_run' => 'Another run went on meanwhile, so this one stopped.',
            'budget' => "Stopped before page {$result['page']}, to keep within the connection's Zoho budget.",
            'rate_limit' => "Stopped before page {$result['page']}: Zoho's rate limit.",
            default => "Stopped before page {$result['page']}, after the {$result['pages']} pages of this run.",
        } . ($apply && !in_array($result['stopped'], [null, 'other_run'], true) ? ' Run it again to go on.' : '');
    }
}
