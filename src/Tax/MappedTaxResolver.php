<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\TaxMappingException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Support\Settings;
use Psr\Log\LoggerInterface;

/**
 * The default resolver (§13.4): it only looks decisions up in the mappings, never derives one.
 *
 * Line key `{tax country}|{tax class}|{customer kind}|{line kind}`, first hit wins:
 * exact → `{c}|{class}|{kind}|*` → `{c}|*|{kind}|{line}` → `{c}|*|{kind}|*` → `*|{class}|{kind}|*`
 * → `*|*|{kind}|*` → `*|*|*|*`; all in the connection scope, then all in the default scope. A line
 * without a class uses `*`. The tax country follows `tax.country_strategy`.
 *
 * Shop line tax data under `tax.line_data_mode`: `prefer` tries `azoho.tax_code[{code}]`, then
 * `azoho.tax_rate[{country}|{rate, 2 decimals}]`, then `azoho.tax`; `verify` resolves through
 * `azoho.tax` and refuses a Zoho tax whose rate differs from the line's; `ignore` skips the data.
 *
 * Document key `{c}|*|{kind}|document` → `*|*|{kind}|document` → `*|*|*|document`; without such a
 * row, the `document` part of `{c}|*|{kind}|*` → `*|*|{kind}|*` → `*|*|*|*` (the §13.5 regime rows).
 */
final class MappedTaxResolver implements TaxResolverInterface
{
    public const LINE_DATA_MODES = ['prefer', 'verify', 'ignore'];
    public const STRATEGIES = ['org_country', 'ship_to_then_billing', 'billing', 'per_tax_class'];

    /** Largest difference between the shop rate and the Zoho tax rate that `verify` accepts. */
    public const RATE_TOLERANCE = 0.001;

    private const PLACEHOLDERS = ['{tax_country}', '{customer_tax_id}', '{customer_country}'];

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly Mappings $mappings,
        private readonly array $package,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function resolveLine(TaxContext $context): TaxDecision
    {
        $connection = $this->connection($context);
        $country = $this->taxCountry($context, $connection);
        $mode = $this->setting($connection, 'tax.line_data_mode', 'prefer');

        if (!in_array($mode, self::LINE_DATA_MODES, true)) {
            throw new TaxMappingException(TaxMappingException::UNMAPPED, 'tax.line_data_mode is not one of ' . implode(', ', self::LINE_DATA_MODES) . '.', [
                'setting' => 'tax.line_data_mode',
            ]);
        }

        $data = $mode === 'ignore' ? null : $context->lineTaxData;
        $hit = $mode === 'prefer' && $data !== null ? $this->sourceHit($data, $country, $connection) : null;
        $keys = self::lineKeys($country, $context->taxClass, $context->customerKind, $context->lineKind->value);
        $hit ??= $this->hit(MappingDomains::TAX, $keys, $connection) ?? throw new TaxMappingException(TaxMappingException::UNMAPPED,
            "No azoho.tax mapping fits the line; the most specific key is {$keys[0]}.", ['mapping_key' => MappingDomains::TAX . '[' . $keys[0] . ']', 'tried' => $keys]);

        $target = $hit['target'];
        $decision = new TaxDecision(
            self::text($target['tax_id'] ?? null),
            self::text($target['tax_exemption_id'] ?? null),
            self::text($target['exemption_reason'] ?? null),
            self::text($target['tax_treatment_code'] ?? null),
            $hit['mapping_key'],
            self::class,
        );

        if ($mode === 'verify' && isset($data['tax_rate']) && is_numeric($data['tax_rate'])) {
            $this->verify($decision, (float) $data['tax_rate'], $connection);
        }

        return $decision;
    }

    public function resolveDocument(TaxContext $context): DocumentTaxDecision
    {
        $connection = $this->connection($context);
        $country = $this->taxCountry($context, $connection);
        $kind = $context->customerKind->value;
        $keys = array_values(array_unique(["{$country}|*|{$kind}|document", "*|*|{$kind}|document", '*|*|*|document',
            "{$country}|*|{$kind}|*", "*|*|{$kind}|*", '*|*|*|*']));
        $hit = $this->hit(MappingDomains::TAX, $keys, $connection) ?? throw new TaxMappingException(TaxMappingException::UNMAPPED,
            "No azoho.tax mapping gives the document tax; the most specific key is {$keys[0]}.", ['mapping_key' => MappingDomains::TAX . '[' . $keys[0] . ']', 'tried' => $keys]);

        $target = $hit['target'];
        $document = is_array($target['document'] ?? null) ? $target['document'] : [];
        $inclusive = is_bool($target['prices_include_tax'] ?? null) ? $target['prices_include_tax'] : (bool) $this->setting($connection, 'prices_include_tax', true);
        $source = $context->lineTaxData['prices_include_tax'] ?? null;

        if (is_bool($source) && $source !== $inclusive) {
            if ((bool) $this->setting($connection, 'tax.trust_source_inclusive', false)) {
                $inclusive = $source;
            } else {
                $this->logger?->warning('aZoho tax drift: the shop and the tax mapping disagree on prices including tax.', [
                    'mapping_key' => $hit['mapping_key'],
                    'local_id' => $context->localId,
                    'shop' => $source,
                    'mapping' => $inclusive,
                ]);
            }
        }

        $values = [$country, $context->customerTaxId ?? '', $context->customerCountry];
        $fields = [];

        foreach (is_array($document['contact_fields'] ?? null) ? $document['contact_fields'] : [] as $field => $value) {
            $value = is_scalar($value) ? self::text(str_replace(self::PLACEHOLDERS, $values, (string) $value)) : null;

            if (is_string($field) && $value !== null) {
                $fields[$field] = $value;
            }
        }

        $notes = self::text($document['notes_append'] ?? null);

        return new DocumentTaxDecision(
            $inclusive,
            self::text($document['vat_treatment'] ?? null),
            self::text($document['tax_treatment'] ?? null),
            self::text($document['place_of_supply'] ?? null),
            self::text($document['tax_exemption_id'] ?? null),
            $notes === null ? null : self::text(str_replace(self::PLACEHOLDERS, $values, $notes)),
            $fields,
            $hit['mapping_key'],
            self::class,
        );
    }

    /**
     * Every (tax country × class in use × customer kind enabled × line kind) the readiness check
     * needs, with the row that answers it: `status` ok, unmapped or incomplete. Reads mappings only.
     *
     * @return list<array{country: string, tax_class: ?string, customer_kind: string, line_kind: string, mapping_key: ?string, status: string}>
     */
    public function describeRequirements(ConnectionInterface $connection): array
    {
        $connection = $connection instanceof Connection ? $connection : $this->connections->get($connection->id());
        $rows = [...$this->mappings->list($connection->id(), $connection->environment(), [MappingDomains::TAX, MappingDomains::TAX_CLASS]),
            ...$this->mappings->list('', $connection->environment(), [MappingDomains::TAX, MappingDomains::TAX_CLASS])];
        $classes = [];
        $configured = $this->setting($connection, 'readiness.countries', 'auto');
        // `auto`: the organization's country and every country named in an azoho.tax key.
        $auto = !is_array($configured);
        $countries = $auto ? [$this->orgCountry($connection)] : array_values(array_filter($configured, 'is_string'));

        foreach ($rows as $row) {
            if ($row->domain === MappingDomains::TAX_CLASS && is_string($row->value) && $row->value !== '') {
                $classes[] = $row->value;
            } elseif ($auto && $row->domain === MappingDomains::TAX && preg_match('~^([A-Z]{2})\|~', $row->sourceKey, $m) === 1) {
                $countries[] = $m[1];
            }
        }

        $countries = array_values(array_filter(array_unique($countries), static fn (string $c) => $c !== ''));
        $classes = array_values(array_unique($classes)) ?: [null];
        $kinds = $this->setting($connection, 'tax.b2b_detection', 'never') === 'never' ? [CustomerKind::B2C] : CustomerKind::cases();
        $lines = [LineKind::PRODUCT->value, LineKind::SERVICE->value, LineKind::SHIPPING->value];
        $requirements = [];

        foreach ($countries as $country) {
            foreach ($kinds as $kind) {
                foreach ($lines as $line) {
                    foreach ($line === LineKind::SHIPPING->value ? [null] : $classes as $class) {
                        $requirements[] = $this->requirement($connection, $country, $class, $kind, $line, self::lineKeys($country, $class, $kind, $line));
                    }
                }

                $requirements[] = $this->requirement($connection, $country, null, $kind, 'document', array_values(array_unique([
                    "{$country}|*|{$kind->value}|document", "*|*|{$kind->value}|document", '*|*|*|document', "{$country}|*|{$kind->value}|*", "*|*|{$kind->value}|*", '*|*|*|*',
                ])));
            }
        }

        return $requirements;
    }

    /**
     * The 7 lookup levels of a line (§13.4), duplicates removed.
     *
     * @return list<string>
     */
    public static function lineKeys(string $country, ?string $class, CustomerKind $kind, string $line): array
    {
        $class ??= '*';
        $k = $kind->value;

        return array_values(array_unique([
            "{$country}|{$class}|{$k}|{$line}",
            "{$country}|{$class}|{$k}|*",
            "{$country}|*|{$k}|{$line}",
            "{$country}|*|{$k}|*",
            "*|{$class}|{$k}|*",
            "*|*|{$k}|*",
            '*|*|*|*',
        ]));
    }

    /**
     * The tax country per `tax.country_strategy` (§13.4). `per_tax_class` maps the class through
     * `tax.country_strategy_by_class`, falling back to its `default` entry. A context without a class
     * (the document, shipping) takes the `azoho.tax_class` `default` class.
     *
     * @throws TaxMappingException UNMAPPED for a strategy that is not configured
     * @throws MappingException COUNTRY when the strategy needs a customer country the order lacks
     */
    public function taxCountry(TaxContext $context, Connection $connection): string
    {
        $strategy = $this->setting($connection, 'tax.country_strategy', 'org_country');

        if ($strategy === 'per_tax_class') {
            $byClass = $this->setting($connection, 'tax.country_strategy_by_class', []);
            $byClass = is_array($byClass) ? $byClass : [];
            $class = $context->taxClass ?? $this->mappings->exact(MappingDomains::TAX_CLASS, 'default', $connection->id(), $connection->environment());
            $class = is_string($class) && trim($class) !== '' ? trim($class) : 'default';
            $strategy = $byClass[$class] ?? $byClass['default'] ?? null;

            if ($strategy === 'per_tax_class' || !in_array($strategy, self::STRATEGIES, true)) {
                throw new TaxMappingException(TaxMappingException::UNMAPPED, 'tax.country_strategy_by_class gives no strategy for the tax class.', [
                    'setting' => 'tax.country_strategy_by_class',
                    'tax_class' => $class,
                ]);
            }
        }

        $country = match ($strategy) {
            'org_country' => $context->orgCountry,
            'billing' => $context->customerCountry,
            'ship_to_then_billing' => $context->shipToCountry ?? $context->customerCountry,
            default => throw new TaxMappingException(TaxMappingException::UNMAPPED, 'tax.country_strategy is not one of ' . implode(', ', self::STRATEGIES) . '.', [
                'setting' => 'tax.country_strategy',
            ]),
        };

        if ($country === '') {
            throw new MappingException(MappingException::COUNTRY, "tax.country_strategy {$strategy} needs the customer country, and the order has none.", [
                'setting' => 'tax.country_strategy',
                'strategy' => $strategy,
            ]);
        }

        return $country;
    }

    /**
     * `prefer`: the shop's tax code, then its rate, select a configured target.
     *
     * @param array<string, mixed> $data
     * @return array{mapping_key: string, target: array<string, mixed>}|null
     */
    private function sourceHit(array $data, string $country, Connection $connection): ?array
    {
        $code = self::text($data['tax_code'] ?? null);

        if ($code !== null && ($hit = $this->hit(MappingDomains::TAX_CODE, [$code], $connection)) !== null) {
            return $hit;
        }

        $rate = $data['tax_rate'] ?? null;

        return is_numeric($rate) ? $this->hit(MappingDomains::TAX_RATE, [self::rateKey($country, (float) $rate)], $connection) : null;
    }

    /** The `azoho.tax_rate` key of a rate: `{country}|{rate with 2 decimals}`. */
    public static function rateKey(string $country, float $rate): string
    {
        return $country . '|' . number_format($rate, 2, '.', '');
    }

    /**
     * @param list<string> $keys
     * @return array{mapping_key: string, target: array<string, mixed>}|null
     * @throws TaxMappingException INCOMPLETE when the row holds no JSON object
     */
    private function hit(string $domain, array $keys, Connection $connection): ?array
    {
        $found = $this->mappings->first($domain, $keys, $connection);

        if ($found === null) {
            return null;
        }

        $mappingKey = "{$domain}[{$found['key']}]";

        if (!is_array($found['value']) || array_is_list($found['value'])) {
            throw new TaxMappingException(TaxMappingException::INCOMPLETE, "The mapping {$mappingKey} is not a tax target object.", ['mapping_key' => $mappingKey]);
        }

        return ['mapping_key' => $mappingKey, 'target' => $found['value']];
    }

    /**
     * `verify`: the Zoho tax's rate from the organization snapshot must equal the shop rate. A tax
     * the snapshot does not list cannot be verified and is refused too; an exemption counts as 0 %.
     *
     * @throws ValidationException TAX_RATE_MISMATCH
     */
    private function verify(TaxDecision $decision, float $rate, Connection $connection): void
    {
        $zoho = $decision->taxId === null ? 0.0 : self::taxPercentage($connection, $decision->taxId);

        if ($zoho !== null && abs($zoho - $rate) <= self::RATE_TOLERANCE) {
            return;
        }

        throw new ValidationException(ValidationException::TAX_RATE_MISMATCH, $zoho === null
            ? "The organization snapshot does not list the Zoho tax of {$decision->mappingKey}, so its rate cannot be verified."
            : "The line rate {$rate} % differs from the {$zoho} % Zoho tax of {$decision->mappingKey}.", [
                'mapping_key' => $decision->mappingKey,
                'tax_id' => $decision->taxId,
                'line_rate' => $rate,
                'zoho_rate' => $zoho,
            ]);
    }

    /** The `tax_percentage` of a Zoho tax in the connection's `org_snapshot`, whatever its age; null when not listed. */
    public static function taxPercentage(Connection $connection, string $taxId): ?float
    {
        $taxes = $connection->config()['org_snapshot']['taxes'] ?? null;

        foreach (is_array($taxes) ? $taxes : [] as $tax) {
            if (is_array($tax) && (string) ($tax['tax_id'] ?? '') === $taxId && is_numeric($tax['tax_percentage'] ?? null)) {
                return (float) $tax['tax_percentage'];
            }
        }

        return null;
    }

    /** @param list<string> $keys */
    private function requirement(Connection $connection, string $country, ?string $class, CustomerKind $kind, string $line, array $keys): array
    {
        try {
            $hit = $this->hit(MappingDomains::TAX, $keys, $connection);
            $complete = $hit === null || $line === 'document' || self::text($hit['target']['tax_id'] ?? null) !== null
                || self::text($hit['target']['tax_exemption_id'] ?? null) !== null || self::text($hit['target']['exemption_reason'] ?? null) !== null;
        } catch (TaxMappingException) {
            $hit = ['mapping_key' => MappingDomains::TAX . '[' . $keys[0] . ']'];
            $complete = false;
        }

        return [
            'country' => $country,
            'tax_class' => $class,
            'customer_kind' => $kind->value,
            'line_kind' => $line,
            'mapping_key' => $hit['mapping_key'] ?? null,
            'status' => $hit === null ? 'unmapped' : ($complete ? 'ok' : 'incomplete'),
        ];
    }

    private function orgCountry(Connection $connection): string
    {
        $country = $connection->config()['organization']['country_code'] ?? null;

        return is_string($country) ? strtoupper($country) : '';
    }

    /** @throws ConnectionStateException NOT_FOUND */
    private function connection(TaxContext $context): Connection
    {
        $id = $context->extra['connection_id'] ?? null;

        if (is_string($id) && $id !== '') {
            return $this->connections->get($id);
        }

        $environment = $context->extra['environment'] ?? null;

        return $this->connections->findByKey($context->connectionKey, is_string($environment) ? $environment : null)
            ?? throw new ConnectionStateException(ConnectionStateException::NOT_FOUND, 'No Zoho connection has the key of the tax context.', ['key' => $context->connectionKey]);
    }

    private function setting(Connection $connection, string $key, mixed $default = null): mixed
    {
        return Settings::get($connection, $this->package, $key, $default);
    }

    private static function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
