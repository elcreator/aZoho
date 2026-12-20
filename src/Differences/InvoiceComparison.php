<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Differences;

use Elcreator\aFina\Reconciliation\ObserveResult;
use Elcreator\aZoho\Exceptions\AZohoException;

/** How an invoice just read stands to its order and to what both agreed on. */
final readonly class InvoiceComparison
{
    /**
     * @param bool $accepted whether a person accepted the difference there is: such an invoice is left as it is
     * @param AZohoException|null $refused why no invoice can be made of the order now, so that its lines are unknown
     */
    public function __construct(public ObserveResult $result, public bool $accepted, public ?AZohoException $refused = null)
    {
    }

    /** Whether aZoho may rewrite, send or void the invoice. Not while a difference is accepted: that is no order to write. */
    public function writable(): bool
    {
        return !$this->accepted && $this->result->record->reviewCode === null && $this->result->writable();
    }

    /** Another run is writing the invoice. */
    public function busy(): bool
    {
        return $this->result->outcome === ObserveResult::BUSY;
    }

    /** Another run compared the invoice since it was read. */
    public function stale(): bool
    {
        return $this->result->outcome === ObserveResult::STALE;
    }
}
