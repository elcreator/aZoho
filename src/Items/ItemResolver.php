<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Items;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Support\Settings;

/**
 * Maps an order line to a Zoho item (§12.2), by `items.mode`:
 *
 * - `match_or_create`: reference → `azoho.item` override (`sku:`, then `product:`) → Zoho search
 *   by SKU → `POST /items` through the kernel OperationRunner;
 * - `match_only`: the same without creating; not found parks the line (`azoho.item.unmapped`);
 * - `adhoc`: no item master; the line goes with the generic item (`azoho.account` `adhoc`) or,
 *   without one, with no item at all.
 *
 * The key is the effective SKU (the variant SKU when the kernel line has one, else the line SKU,
 * else the product SKU). A line without SKU takes a `product:{id}` override or `items.missing_sku`.
 * aZoho never changes an item after creating it.
 */
final class ItemResolver
{
    public const ENTITY = 'zoho.books.item';
    public const LOCAL_TYPE = 'commerce.sku';
    public const MODES = ['match_or_create', 'match_only', 'adhoc'];

    /** Longest item name Zoho accepts (verified). */
    public const MAX_NAME = 100;

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly Mappings $mappings,
        private readonly ZohoOperations $operations,
        private readonly array $package,
    ) {
    }

    /**
     * The item of a line as far as aZoho knows it; it neither asks Zoho nor writes.
     *
     * @return ItemResolution|null null when the item has to be looked up or created in Zoho first
     * @throws MappingException ITEM
     */
    public function known(OrderLine $line, Connection $connection): ?ItemResolution
    {
        $sku = self::sku($line);
        $service = !$line->requiresShipping;

        if ($this->mode($connection) === 'adhoc') {
            return $this->adhoc($connection, $sku, $service);
        }

        $product = $line->productId > 0 ? 'product:' . $line->productId : null;

        if ($sku === null) {
            if ($product !== null && ($id = $this->override($product, $connection)) !== null) {
                return new ItemResolution($id, ItemResolution::OVERRIDE, null, $service);
            }

            if ($this->setting($connection, 'items.missing_sku', 'adhoc') === 'park') {
                throw new MappingException(MappingException::ITEM, 'The order line has no SKU to find its Zoho item by.', ['line' => $line->lineKey]);
            }

            return $this->adhoc($connection, null, $service);
        }

        $reference = $this->references->find(self::query($sku, $connection));

        if ($reference !== null) {
            return new ItemResolution($reference->externalId, ItemResolution::REFERENCE, $sku, $service);
        }

        foreach (array_filter(['sku:' . $sku, $product]) as $key) {
            if (($id = $this->override($key, $connection)) !== null) {
                return new ItemResolution($id, ItemResolution::OVERRIDE, $sku, $service);
            }
        }

        return null;
    }

    private function mode(Connection $connection): string
    {
        $mode = (string) $this->setting($connection, 'items.mode', 'match_or_create');

        return in_array($mode, self::MODES, true) ? $mode : 'match_or_create';
    }

    private static function query(string $sku, Connection $connection): ReferenceQuery
    {
        return new ReferenceQuery(ZohoConnections::PROVIDER, self::ENTITY, self::LOCAL_TYPE, $sku, $connection->id(), $connection->environment());
    }

    /**
     * @param string|null $taxClass the line's tax class (§13), for `items.product_type_by_tax_class`
     * @throws AZohoException MappingException ITEM or ITEM_AMBIGUOUS, ConflictException, transport failures
     */
    public function resolve(OrderLine $line, Connection $connection, ?string $taxClass = null): ItemResolution
    {
        $known = $this->known($line, $connection);

        if ($known !== null) {
            return $known;
        }

        $mode = $this->mode($connection);
        $sku = (string) self::sku($line);
        $service = !$line->requiresShipping;
        $query = self::query($sku, $connection);
        $client = $this->clients->forConnection($connection);
        $found = $this->search($client, $sku);

        if (count($found) > 1) {
            throw new MappingException(MappingException::ITEM_AMBIGUOUS, 'Zoho holds several active items with this SKU.', ['sku' => $sku, 'candidates' => $found]);
        }

        if ($found !== []) {
            return new ItemResolution($this->attach($query, $found[0], ['adopted' => true]), ItemResolution::SEARCH, $sku, $service);
        }

        if ($mode === 'match_only') {
            throw new MappingException(MappingException::ITEM, 'No Zoho item has this SKU and items.mode is match_only.', ['sku' => $sku]);
        }

        $payload = $this->payload($line, $sku, $service, $taxClass, $connection);
        $key = ZohoOperations::key($connection->id(), 'item.create', 'sku-' . $sku);
        // One create per SKU: a price or name change before a retry is not another request.
        $result = $this->operations->write($connection, 'item.create', $key, ['sku' => $sku],
            static function () use ($client, $payload) {
                $item = $client->post('/items', $payload)->json('item', []);

                return ['zoho_id' => (string) ($item['item_id'] ?? ''), 'sku' => (string) ($item['sku'] ?? '')];
            },
            function () use ($client, $sku) {
                $found = $this->search($client, $sku);

                return match (count($found)) {
                    0 => Recovery::absent(),
                    1 => Recovery::found(['zoho_id' => $found[0], 'sku' => $sku]),
                    default => Recovery::inconclusive('Zoho holds several items with this SKU.'),
                };
            });

        if (($result['zoho_id'] ?? '') === '') {
            throw new ConflictException(ConflictException::REFERENCE, 'Zoho created the item without returning its id.', ['key' => $key]);
        }

        return new ItemResolution($this->attach($query, (string) $result['zoho_id'], ['created' => true]), ItemResolution::CREATED, $sku, $service);
    }

    /** The effective SKU of a line, or null when it has none. */
    public static function sku(OrderLine $line): ?string
    {
        foreach ([$line->variantSku, $line->sku, $line->productSku] as $candidate) {
            $candidate = trim((string) $candidate);

            if ($candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function payload(OrderLine $line, string $sku, bool $service, ?string $taxClass, Connection $connection): array
    {
        $byClass = $this->setting($connection, 'items.product_type_by_tax_class', []);
        $type = $service ? 'service' : (is_array($byClass) && $taxClass !== null && is_string($byClass[$taxClass] ?? null)
            ? $byClass[$taxClass]
            : (string) $this->setting($connection, 'items.product_type_default', 'goods'));
        $name = trim($line->name) !== '' ? trim($line->name) : $sku;
        $account = $this->setting($connection, 'items.income_account_id');

        return array_filter([
            'name' => mb_substr($name, 0, self::MAX_NAME),
            'sku' => $sku,
            // Informational: invoice lines always carry their own rate.
            'rate' => (float) ($line->unitPriceNet ?? $line->unitPrice)->toDecimalString(),
            'product_type' => $type,
            'item_type' => 'sales',
            'is_taxable' => true,
            'account_id' => is_scalar($account) && (string) $account !== '' ? (string) $account : null,
        ], static fn ($v) => $v !== null);
    }

    /** @return list<string> ids of the active Zoho items with exactly this SKU */
    private function search(ZohoHttpClient $client, string $sku): array
    {
        // The `sku` filter is to verify; Zoho documents `search_text` as the fallback.
        $rows = $client->get('/items', ['sku' => $sku])->json('items', []);

        return array_values(array_map(static fn (array $row) => (string) $row['item_id'], array_filter(is_array($rows) ? $rows : [], static fn ($row) => is_array($row)
            && isset($row['item_id']) && (string) ($row['sku'] ?? '') === $sku && ($row['status'] ?? 'active') === 'active')));
    }

    private function adhoc(Connection $connection, ?string $sku, bool $service): ItemResolution
    {
        $generic = $this->mappings->exact(MappingDomains::ACCOUNT, 'adhoc', $connection->id(), $connection->environment());

        return new ItemResolution(is_scalar($generic) && (string) $generic !== '' ? (string) $generic : null, ItemResolution::ADHOC, $sku, $service);
    }

    private function override(string $key, Connection $connection): ?string
    {
        $id = $this->mappings->exact(MappingDomains::ITEM, $key, $connection->id(), $connection->environment());

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    /** @param array<string, mixed> $metadata */
    private function attach(ReferenceQuery $query, string $itemId, array $metadata): string
    {
        try {
            return $this->references->attach(new ReferenceBinding($query, $itemId, $metadata))->externalId;
        } catch (ReferenceException $e) {
            throw new ConflictException(ConflictException::REFERENCE, $e->getMessage(), ['entity' => self::ENTITY]);
        }
    }

    private function setting(Connection $connection, string $key, mixed $default = null): mixed
    {
        return Settings::get($connection, $this->package, $key, $default);
    }
}
