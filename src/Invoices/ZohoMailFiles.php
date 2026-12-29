<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\MailClaim;
use Elcreator\aFina\BuyerMail\MailOutcome;
use Elcreator\aFina\BuyerMail\ProvidesDocumentFile;
use Elcreator\aFina\BuyerMail\SendsBuyerMail;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aZoho\Connections\ZohoConnections;

/**
 * The sender {@see ZohoMailSender} for an aFina that asks for a missing PDF. A class of its own, as an older aFina has no
 * such interface and could not load the sender then.
 */
final class ZohoMailFiles implements SendsBuyerMail, ProvidesDocumentFile
{
    public function __construct(
        private readonly SendsBuyerMail $sender,
        private readonly ZohoConnections $connections,
        private readonly DocumentQueries $documents,
        private readonly InvoiceMails $mails,
    ) {
    }

    public function provider(): string
    {
        return $this->sender->provider();
    }

    public function problem(string $environment, string $connectionId, string $purpose): ?string
    {
        return $this->sender->problem($environment, $connectionId, $purpose);
    }

    public function send(MailClaim $claim, OrderSnapshot $order): MailOutcome
    {
        return $this->sender->send($claim, $order);
    }

    public function provideFile(BuyerMail $mail): void
    {
        $document = $mail->purpose === BuyerMail::INVOICE ? $this->documents->find($mail->occasion) : null;
        $document === null || $this->mails->providePdf($this->connections->get($mail->connectionId), $mail, $document);
    }
}
