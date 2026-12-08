<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aZoho\Exceptions\TaxMappingException;

/**
 * The only customization point for tax (§13.1): aZoho never decides tax treatment, it asks the
 * bound resolver. The default is MappedTaxResolver; a project may bind its own (for example a
 * tax-engine adapter) in a ServiceProvider. aZoho checks every decision for consistency only.
 */
interface TaxResolverInterface
{
    /** @throws TaxMappingException when no decision is configured (never guess) */
    public function resolveDocument(TaxContext $context): DocumentTaxDecision;

    /** @throws TaxMappingException */
    public function resolveLine(TaxContext $context): TaxDecision;

    /** Lets the readiness check enumerate what must be configured; MUST NOT perform I/O beyond mappings. */
    public function describeRequirements(ConnectionInterface $connection): array;
}
