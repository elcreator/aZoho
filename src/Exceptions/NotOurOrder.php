<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aZoho\Support\Lang;

/**
 * aFina gave the order to another invoicing service, or to none yet: no document is made for it here. A delivery ends with
 * aFina's own outcome: skipped, or parked until somebody decides.
 */
final class NotOurOrder extends AZohoException
{
    public const OTHER = 'azoho.order.other_issuer';
    public const NOBODY = 'azoho.order.no_issuer';
    public const UNDECIDED = 'azoho.order.issuer_undecided';

    /** @param string $service the name of the service that issues for the order */
    public function __construct(public readonly IssuerDecision $decision, private readonly string $service = '')
    {
        parent::__construct(match (true) {
            $decision->status !== IssuerDecision::OTHER => self::UNDECIDED,
            $decision->owner === IssuerDecision::NOBODY => self::NOBODY,
            default => self::OTHER,
        }, $decision->message, $decision->status !== IssuerDecision::OTHER);
    }

    public function undecided(): bool
    {
        return $this->decision->status === IssuerDecision::UNRESOLVED;
    }

    public function userMessage(): string
    {
        return Lang::get($this->messageKey(), ['service' => $this->service, 'reason' => $this->getMessage()]);
    }
}
