<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aZoho\Issuer\AnswerWatch;
use Illuminate\Console\Command;

/** Has aFina decide undecided orders again after a change of the routes or connections. The scheduler runs it every minute; it asks Zoho nothing. */
class IssuerCommand extends Command
{
    public const NAME = 'azoho:issuer:refresh';

    protected $signature = self::NAME;

    protected $description = 'Tell aFina when a change of the Zoho routes or connections changes which orders Zoho Books can invoice.';

    public function handle(AnswerWatch $answers): int
    {
        foreach (ConnectionRepository::installed() ? $answers->refresh() : [] as $environment) {
            $this->line("[azoho:issuer:refresh] {$environment}: changed, undecided orders are looked at again.");
        }

        return self::SUCCESS;
    }
}
