<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Refunds\RefundBacklog;
use Illuminate\Console\Command;

/** Makes tasks for the accountant of the refunds skipped while `refund.export` was off; never by itself. */
class RefundQueueCommand extends Command
{
    public const NAME = 'azoho:refund:queue';

    protected $signature = self::NAME . ' {connection : Connection id or key}';

    protected $description = 'Leave the refunds skipped while refund.export was off to the accountant; sends nothing to Zoho.';

    public function handle(ZohoConnections $connections, RefundBacklog $backlog): int
    {
        $wanted = (string) $this->argument('connection');

        foreach ($connections->all() as $connection) {
            if (!in_array($wanted, [$connection->id(), $connection->accountKey()], true)) {
                continue;
            }

            try {
                $result = $backlog->queue($connection);
            } catch (AZohoException $e) {
                $this->error('[azoho:refund:queue] ' . $e->getMessage());

                return self::FAILURE;
            }

            $this->line("[azoho:refund:queue] {$connection->accountKey()}: {$result['queued']} tasks made of {$result['refunds']} skipped refunds; {$result['failed']} could not be made now."
                . ($result['complete'] ? '' : ' The deliveries kept changing while they were read, so a skipped refund may not have been looked at: run it again.'));

            return self::SUCCESS;
        }

        $this->error('[azoho:refund:queue] no matching connection.');

        return self::FAILURE;
    }
}
