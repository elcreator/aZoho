<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceConflictException;
use Elcreator\aFina\References\ReferenceContentionException;
use Elcreator\aFina\References\ReferenceErasedException;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\TransientException;

/** Links shop records to Zoho records in aFina, and tells the ways aFina can refuse that apart. */
final class References
{
    /**
     * @param array<string, mixed> $context of a conflict; the other refusals name the entity only
     * @throws AZohoException
     */
    public static function attach(ExternalReferenceRepository $references, ReferenceBinding $binding, array $context = []): ExternalReference
    {
        try {
            return $references->attach($binding);
        } catch (ReferenceException $e) {
            throw self::refusal($e, $binding->local->entityType, $context);
        }
    }

    /**
     * An aFina before 0.1.86 throws the base class for everything, which stays a conflict.
     *
     * @param array<string, mixed> $context
     */
    public static function refusal(ReferenceException $e, string $entity, array $context = []): AZohoException
    {
        $context = ['entity' => $entity] + $context;

        return match (true) {
            // aFina's own message names the local id, which for a guest is the hash of the email.
            $e instanceof ReferenceContentionException => new TransientException(TransientException::REFERENCE_BUSY,
                "Another worker is changing the link of this {$entity}.", context: ['entity' => $entity]),
            $e instanceof ReferenceErasedException => self::erased($entity),
            !$e instanceof ReferenceConflictException && class_exists(ReferenceConflictException::class) => new ConflictException(ConflictException::REFERENCE_INVALID, $e->getMessage(), $context),
            default => new ConflictException(ConflictException::REFERENCE, $e->getMessage(), $context),
        };
    }

    /**
     * Before personal data is sent to Zoho: attach() would refuse the link only after Zoho has the record.
     *
     * @throws ConflictException ERASED
     */
    public static function assertNotErased(string $localId, string $entity): void
    {
        if ((new Erasures())->isErased($localId)) {
            throw self::erased($entity);
        }
    }

    private static function erased(string $entity): ConflictException
    {
        return new ConflictException(ConflictException::ERASED, "The data subject of this {$entity} was erased, so nothing is linked.", ['entity' => $entity]);
    }
}
