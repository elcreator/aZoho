<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Invoices\InvoiceTrigger;
use Elcreator\aZoho\Issuer\OrderClaims;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\ZohoLinks;
use Illuminate\Console\Command;

/**
 * The `manual` trigger (§14.1): exports one order now, through the same steps and keys as a
 * delivery, so running it again never makes a second invoice. A manual invoice stays a draft.
 */
class InvoiceExportCommand extends Command
{
    protected $signature = 'azoho:invoice:export {order : Local id of the order}';

    protected $description = 'Export one order to Zoho Books as an invoice now; a new invoice stays a draft.';

    public function handle(OrderSource $orders, ConnectionRouter $router, InvoiceExporter $exporter, OrderClaims $claims): int
    {
        $id = (string) $this->argument('order');

        try {
            $order = $orders->get($id);
            $connection = $claims->route($order, $router);
            $receipt = $exporter->export($order, $connection, InvoiceTrigger::MANUAL, actor: 'console');
        } catch (NotFoundException) {
            $this->error("[azoho:invoice:export] the shop has no order {$id}.");

            return self::FAILURE;
        } catch (AZohoException $e) {
            $this->error("[azoho:invoice:export] {$e->errorCode}: {$e->getMessage()}");
            $this->line($e->userMessage());

            return self::FAILURE;
        }

        if (isset($receipt['skipped'])) {
            $this->line("[azoho:invoice:export] order {$id} skipped: {$receipt['skipped']}");

            return self::SUCCESS;
        }

        $this->line("[azoho:invoice:export] order {$id}: invoice {$receipt['number']} ({$receipt['status']}), {$receipt['total']} {$receipt['currency']}, connection {$connection->accountKey()}");

        if ($receipt['order_changed']) {
            $this->warn('The order changed after its invoice could not follow it any more; check the invoice in Zoho.');
        } elseif ($receipt['drift'] !== null) {
            $this->warn("The Zoho total differs from the order by {$receipt['drift']} {$receipt['currency']}; check the invoice in Zoho.");
        }

        $url = ZohoLinks::invoice($connection, $receipt['invoice_id']);
        $url === null || $this->line($url);

        return self::SUCCESS;
    }
}
