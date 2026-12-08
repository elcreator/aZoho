<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Exceptions\TaxMappingException;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Settings;

/**
 * Consistency checks aZoho runs on the line decision of any resolver (§13.2); never a judgment
 * of content:
 *
 * - a tax or an exemption (id or reason) is present, else `azoho.tax.incomplete_decision`;
 * - the tax is listed in the organization snapshot when that is under 24 h old, else
 *   `azoho.tax.unknown_tax_id`;
 * - a listed 0 % tax carries an exemption reason while `tax.require_reason_for_zero` is on (the
 *   default), else `azoho.tax.incomplete_decision`.
 */
final class TaxDecisionValidator
{
    public const SNAPSHOT_MAX_AGE_SECONDS = 86400;

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(private readonly array $package, private readonly Clock $clock = new Clock())
    {
    }

    /**
     * @param array<string, mixed> $context extra error context, e.g. the order line
     * @throws TaxMappingException INCOMPLETE, UNKNOWN_TAX_ID
     */
    public function check(TaxDecision $decision, Connection $connection, array $context = []): TaxDecision
    {
        $context = ['mapping_key' => $decision->mappingKey, 'decided_by' => $decision->decidedBy] + $context;

        if ($decision->taxId === null && $decision->taxExemptionId === null && $decision->exemptionReason === null) {
            throw new TaxMappingException(TaxMappingException::INCOMPLETE, "The tax decision of {$decision->mappingKey} has neither a tax nor an exemption.", $context);
        }

        if ($decision->taxId === null) {
            return $decision;
        }

        $context['tax_id'] = $decision->taxId;
        $percentage = MappedTaxResolver::taxPercentage($connection, $decision->taxId);

        if ($percentage === null && $this->freshSnapshot($connection)) {
            throw new TaxMappingException(TaxMappingException::UNKNOWN_TAX_ID, "The organization snapshot lists no Zoho tax {$decision->taxId} ({$decision->mappingKey}).", $context);
        }

        if ($percentage !== null && abs($percentage) < MappedTaxResolver::RATE_TOLERANCE && $decision->exemptionReason === null
            && (bool) Settings::get($connection, $this->package, 'tax.require_reason_for_zero', true)) {
            throw new TaxMappingException(TaxMappingException::INCOMPLETE, "The 0 % Zoho tax of {$decision->mappingKey} needs an exemption reason.", $context);
        }

        return $decision;
    }

    /** The snapshot holds the taxes and was fetched less than 24 h ago. */
    private function freshSnapshot(Connection $connection): bool
    {
        $snapshot = $connection->config()['org_snapshot'] ?? null;

        if (!is_array($snapshot) || !is_array($snapshot['taxes'] ?? null) || isset($snapshot['unavailable']['taxes']) || !is_string($snapshot['fetched_at'] ?? null)) {
            return false;
        }

        try {
            $age = $this->clock->now()->getTimestamp() - (new \DateTimeImmutable($snapshot['fetched_at']))->getTimestamp();
        } catch (\Exception) {
            return false;
        }

        return $age >= 0 && $age < self::SNAPSHOT_MAX_AGE_SECONDS;
    }
}
