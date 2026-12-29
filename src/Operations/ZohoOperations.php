<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Operations;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationConflictException;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\OperationTimes;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\TransientException;
use Illuminate\Support\Facades\DB;

/**
 * Zoho writes through the kernel OperationRunner (§21, KR-1), keyed
 * `azoho/{connection_id}/{operation}/{subject}[/{qualifier}]`.
 *
 * - An aZoho failure that proves Zoho applied nothing (a 4xx, a rate limit, a failure before
 *   sending) leaves the operation pending, so the same request runs again later; the original
 *   exception is rethrown.
 * - Anything else, an InDoubtException included, leaves it unknown. The next run asks the
 *   recovery callback (a search in Zoho) before anything is sent again.
 */
final class ZohoOperations
{
    public const SCOPE = 'azoho';

    private const MAX_KEY = 191;

    /** How long Zoho may still apply a write whose answer was lost. */
    private const LANDING_SECONDS = 600;

    public function __construct(private readonly OperationRunner $runner)
    {
    }

    /**
     * A key per §21.1: lower-case ASCII segments; a subject that makes it too long is hashed.
     * A subject the segment rule changes gets a hash of its original, so `A/B`, `A-B` and `a-b` stay apart.
     * The qualifier may hold several segments (`eur/{hash}`).
     */
    public static function key(string $connectionId, string $operation, string $subject, ?string $qualifier = null): string
    {
        $segment = static fn (string $value) => trim((string) preg_replace('~[^a-z0-9._-]+~', '-', strtolower($value)), '-');
        $qualifier = $qualifier === null ? null : implode('/', array_filter(array_map($segment, explode('/', $qualifier)), static fn ($s) => $s !== ''));
        $build = static fn (string $subject) => implode('/', array_filter(['azoho', $segment($connectionId), $segment($operation), $subject,
            $qualifier], static fn ($s) => $s !== null && $s !== ''));
        $readable = $segment($subject);
        $key = $build($readable === $subject ? $readable : $readable . '-' . substr(hash('sha256', $subject), 0, 8));

        return strlen($key) <= self::MAX_KEY ? $key : $build('h-' . substr(hash('sha256', $subject), 0, 32));
    }

    /** Whether Zoho may still apply a write that was handed to its effect at `$sentAt` and got no answer. */
    public static function mayStillLand(?\DateTimeInterface $sentAt): bool
    {
        return $sentAt !== null && $sentAt >= Carbon::now()->subSeconds(self::LANDING_SECONDS);
    }

    /**
     * Whether one of these writes is running, or got no answer and may still be applied. Read from the table, as asking
     * the runner would record a write nobody wants.
     *
     * @param list<string> $keys
     */
    public function open(array $keys): bool
    {
        $open = DB::table('afina_operations')->whereIn('idempotency_key', $keys)
            ->whereIn('state', [OperationState::RUNNING->value, OperationState::UNKNOWN->value]);

        // Before aFina 0.1.89 only the local time of the website is kept, which a change of its time zone shifts.
        return class_exists(OperationTimes::class)
            ? $open->get()->contains(static fn (object $row) => self::mayStillLand(OperationTimes::lastDispatchedAt($row)))
            : $open->where('last_dispatched_at', '>=', Carbon::now()->subSeconds(self::LANDING_SECONDS))->exists();
    }

    /** Whether this write is running or never got an answer, however long ago. */
    public function unanswered(string $key): bool
    {
        return DB::table('afina_operations')->where('idempotency_key', $key)->whereIn('state', [OperationState::RUNNING->value, OperationState::UNKNOWN->value])->exists();
    }

    /**
     * Whether one of these writes may have been applied, however long ago. One that got its answer counts, too: the caller asks
     * because it has not stored that yet.
     *
     * @param list<string> $keys
     */
    public function unsettled(array $keys): bool
    {
        return DB::table('afina_operations')->whereIn('idempotency_key', $keys)
            ->whereIn('state', [OperationState::RUNNING->value, OperationState::UNKNOWN->value, OperationState::SUCCEEDED->value])->exists();
    }

    /**
     * Runs one write and returns what the effect (or the recovery) returned.
     *
     * @param array<string, mixed> $body what makes the request this one; its hash guards the key
     * @param callable(): array<string, mixed> $effect sends the write; returns the minimal result
     * @param callable(OperationContext): Recovery $recover looks the record up in Zoho after an unknown outcome
     * @param OperationClass $class FINANCIAL_WRITE for a write that finalizes a document or moves money (§21.1)
     * @return array<string, mixed>
     * @throws AZohoException the effect's own failure, InDoubtException while the outcome is open,
     *     ConflictException when the key holds another request
     */
    public function write(Connection $connection, string $operation, string $key, array $body, callable $effect, callable $recover,
        OperationClass $class = OperationClass::NORMAL_WRITE): array
    {
        $thrown = null;
        $request = new OperationRequest($key, $class, $body, self::SCOPE, $connection->id(), $connection->environment(),
            $connection->accountKey(), $operation, recovery: RecoveryStrategy::QUERY);

        try {
            $result = $this->runner->run($request, static function () use ($effect, &$thrown) {
                try {
                    return $effect();
                } catch (InDoubtException $e) {
                    $thrown = $e;

                    throw $e;
                } catch (AZohoException $e) {
                    $thrown = $e;

                    throw new OperationNotSentException($e->deliveryReason());
                }
            }, static fn (OperationContext $context) => $recover($context));
        } catch (OperationConflictException) {
            throw new ConflictException(ConflictException::REQUEST_CHANGED, "The operation {$key} was recorded with another request.", ['key' => $key]);
        }

        if ($result->succeeded()) {
            return is_array($result->result) ? $result->result : [];
        }

        if ($thrown !== null) {
            throw $thrown;
        }

        return match ($result->state) {
            OperationState::PENDING, OperationState::RUNNING => throw new TransientException(TransientException::UNKNOWN,
                "The operation {$key} is running elsewhere; try again later.", context: ['key' => $key]),
            default => throw new InDoubtException("The outcome of operation {$key} is not known yet: " . ($result->error ?? 'no answer recorded') . '.',
                context: ['key' => $key, 'state' => $result->state->value]),
        };
    }
}
