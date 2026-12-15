<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Exceptions\AZohoException;

/**
 * The tax step of a document export (§13): builds the contexts of an order, asks the bound
 * TaxResolverInterface for the document, every line and the shipping, and checks each line
 * decision (TaxDecisionValidator). It sends nothing; the invoice builder (§14) takes the result.
 * Everything is decided before any Zoho write, so a missing mapping parks the order early.
 */
final class OrderTaxes
{
    public function __construct(
        private readonly TaxResolverInterface $resolver,
        private readonly TaxContextFactory $contexts,
        private readonly TaxDecisionValidator $validator,
    ) {
    }

    public function resolver(): TaxResolverInterface
    {
        return $this->resolver;
    }

    /** @throws AZohoException TaxMappingException, MappingException, ValidationException, ConfigurationException */
    public function resolve(OrderSnapshot $order, Connection $connection, DocumentType $type = DocumentType::INVOICE, ?\DateTimeImmutable $taxPoint = null): OrderTaxResult
    {
        $document = null;
        // The document decides is_inclusive_tax first; line amounts are then net or gross to match it.
        $contexts = $this->contexts->forOrder($order, $connection, $type, $taxPoint, function (TaxContext $context) use (&$document): bool {
            $document = $this->resolver->resolveDocument($context);

            return $document->pricesIncludeTax;
        });
        $lines = [];

        foreach ($contexts['lines'] as $key => $context) {
            $lines[$key] = $this->validator->check($this->resolver->resolveLine($context), $connection, ['line' => (string) $key]);
        }

        $shipping = $contexts['shipping'] === null ? null
            : $this->validator->check($this->resolver->resolveLine($contexts['shipping']), $connection, ['line' => 'shipping']);

        return new OrderTaxResult($document, $contexts['document'], $lines, $contexts['lines'], $shipping, $contexts['shipping']);
    }

    /**
     * The tax of an adjustment line (§14.3), asked with the order's document facts.
     *
     * @param string $amount the line's amount, net or gross as the document
     * @throws AZohoException TaxMappingException, ConfigurationException
     */
    public function adjustment(OrderTaxResult $taxes, string $amount, Connection $connection): TaxDecision
    {
        $context = new TaxContext(...array_replace(get_object_vars($taxes->documentContext), ['lineKind' => LineKind::ADJUSTMENT, 'amount' => $amount, 'lineTaxData' => null]));

        return $this->validator->check($this->resolver->resolveLine($context), $connection, ['line' => 'adjustment']);
    }
}
