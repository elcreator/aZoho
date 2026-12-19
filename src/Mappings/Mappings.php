<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Mappings;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aZoho\Exceptions\ValidationException;

/**
 * aZoho's reads of the kernel mappings (§12.1). A connection's mappings live in its own scope
 * (connection id, connection environment); rows without a connection apply to every connection
 * of the same environment. Nothing here ever reads another environment.
 *
 * The kernel lists one scope without a domain filter or a cursor (KR-4): aZoho filters the
 * domain itself and refuses to work on a list the kernel may have cut short.
 */
final class Mappings
{
    /** Rows of one scope read at most; more is refused rather than half exported. */
    public const LIST_LIMIT = 5000;

    public function __construct(private readonly MappingRepository $repository)
    {
    }

    public function repository(): MappingRepository
    {
        return $this->repository;
    }

    /** Kernel order: the exact key, then `*`, in the connection scope, then the same in the default scope. */
    public function resolve(string $domain, string $key, Connection $connection): mixed
    {
        return $this->repository->resolve(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), '', true))?->value;
    }

    /**
     * The exact key only (no wildcard), in the connection scope, then in the default scope; for
     * ordered rules such as §10 routing, where a wildcard would skip the later steps.
     */
    public function exact(string $domain, string $key, string $connectionId, string $environment): mixed
    {
        foreach (array_unique([$connectionId, '']) as $scope) {
            $found = $this->repository->getExact(new MappingQuery($domain, $key, $scope, $environment));

            if ($found !== null && !$found->tombstone) {
                return $found->value;
            }
        }

        return null;
    }

    /**
     * The first of `$keys` (exact keys, in order) held in the connection scope, else the first held
     * in the default scope: the connection's own rows win over shared ones, as in the kernel.
     *
     * @param list<string> $keys
     * @return array{key: string, value: mixed}|null
     */
    public function first(string $domain, array $keys, Connection $connection): ?array
    {
        foreach (array_unique([$connection->id(), '']) as $scope) {
            foreach ($keys as $key) {
                $found = $this->repository->getExact(new MappingQuery($domain, $key, $scope, $connection->environment()));

                if ($found !== null && !$found->tombstone) {
                    return ['key' => $key, 'value' => $found->value];
                }
            }
        }

        return null;
    }

    /**
     * Live rows of one scope (`''` = the default scope), optionally of some domains only.
     *
     * @param list<string>|null $domains
     * @return list<MappingValue>
     * @throws ValidationException when the scope holds more rows than one kernel list returns
     */
    public function list(string $connectionId, string $environment, ?array $domains = null): array
    {
        $rows = $this->repository->list($connectionId, $environment, self::LIST_LIMIT + 1);

        if (count($rows) > self::LIST_LIMIT) {
            throw new ValidationException(ValidationException::TOO_MANY_MAPPINGS, 'The scope holds more than ' . self::LIST_LIMIT
                . ' mappings; the kernel lists them without paging.', ['connection_id' => $connectionId, 'environment' => $environment]);
        }

        $rows = array_values(array_filter($rows, static fn (MappingValue $row) => $row->source === ''));

        return $domains === null ? $rows : array_values(array_filter($rows, static fn (MappingValue $row) => in_array($row->domain, $domains, true)));
    }

    /**
     * All live rows of some domains in one scope, however many.
     *
     * @param list<string> $domains
     * @return list<MappingValue>
     */
    public function every(string $connectionId, string $environment, array $domains): array
    {
        $rows = [];
        $cursor = null;

        do {
            $page = $this->repository->page($connectionId, $environment, MappingRepository::MAX_PAGE, $domains, $cursor);
            array_push($rows, ...array_filter($page->items, static fn (MappingValue $row) => $row->source === ''));
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $rows;
    }

    public function anyIn(string $domain, string $connectionId, string $environment): bool
    {
        return $this->list($connectionId, $environment, [$domain]) !== [];
    }
}
