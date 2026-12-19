<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Jobs\StatusJob;
use Elcreator\aZoho\Sync\StatusPoller;
use Illuminate\Console\Command;

/** Queues a status check of the exported invoices. The scheduler runs it every `poll.interval_minutes`; the job worker asks Zoho. */
class PollCommand extends Command
{
    public const NAME = 'azoho:poll';

    protected $signature = self::NAME . ' {connection? : Connection id or key; all connections that export when omitted}';

    protected $description = 'Queue a check in Zoho Books of what became of the exported invoices; only reads Zoho.';

    public function handle(ZohoConnections $connections, StatusPoller $poller, TaskQueue $jobs): int
    {
        $wanted = (string) ($this->argument('connection') ?? '');
        $found = false;

        foreach ($connections->all() as $connection) {
            if ($wanted !== '' && !in_array($wanted, [$connection->id(), $connection->accountKey()], true)) {
                continue;
            }

            $found = true;
            $label = "[azoho:poll] {$connection->accountKey()}: ";

            if (!$poller->wanted($connection)) {
                $wanted === '' || $this->line($label . 'nothing to check: no exported invoice, or the connection, its export or poll.enabled is off.');
            } elseif (StatusJob::last($jobs, $connection->id())?->isFinished() === false) {
                // Asking again would only add another run behind one that waits for its limit.
                $this->line($label . 'a check is waiting or running already.');
            } elseif ($wanted === '' && StatusJob::resting($connection->id())) {
                $this->line($label . 'the last check failed; the schedule tries again after some hours, or name the connection to do it now.');
            } else {
                $this->line($label . 'queued ' . $jobs->enqueue(StatusJob::request($connection)));
            }
        }

        if ($wanted !== '' && !$found) {
            $this->error('[azoho:poll] no matching connection.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
