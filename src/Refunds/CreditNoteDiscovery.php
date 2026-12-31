<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Contacts\ContactResolver;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Sync\StatusPoller;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * Part of the status check: finds the credit notes made in Zoho, not by aZoho, for the customers of the shop, and compares each with the
 * refund it was made for. Only reads Zoho. Kept apart from the accountant's tasks so that other documents made in Zoho can be found the
 * same way.
 *
 * Requests: 1 for each 200 credit notes changed, at most {@see self::PAGES} a run; 3 for each credit note read, at most {@see self::READS}.
 */
final class CreditNoteDiscovery
{
    public const TABLE = 'azoho_credit_notes';

    public const DUE = 'due';
    /** Being read: stays to read until the whole comparison is stored. */
    public const READING = 'reading';
    public const READ = 'read';
    /** Found by {@see self::scan()}: read only when nothing newer waits. */
    public const OLDER = 'older';

    public const PAGES = 2;
    public const READS = 5;
    public const PER_PAGE = 200;

    public const CURSOR = 'azoho.books.creditnotes';
    public const SCAN_CURSOR = 'azoho.books.creditnotes.scan';

    /** Read again after a list that may have missed a change made at the same second. */
    private const OVERLAP_SECONDS = 300;

    /** The first list of a connection without invoices goes back this far. */
    private const FIRST_DAYS = 7;

    public function __construct(
        private readonly RefundExporter $refunds,
        private readonly AccountantRefunds $accountant,
        private readonly InvoiceExporter $invoices,
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly CheckpointRepository $checkpoints,
        private readonly Reviews $reviews,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** Whether the check looks for credit notes at all: only while refunds are left to the accountant or exported. */
    public function wanted(Connection $connection): bool
    {
        return $this->refunds->mode($connection) !== RefundExporter::OFF;
    }

    /**
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result of the status check
     * @return array<string, mixed> with `credit_notes`: how many were compared with a refund
     * @throws AZohoException when Zoho refuses or does not answer; what was stored before stays
     */
    public function run(Connection $connection, \Closure $stop, array $result): array
    {
        $result['credit_notes'] ??= 0;
        // Also when refunds are off now: only aFina is asked.
        $this->accountant->releaseAllDismissed($connection);

        if (!$this->wanted($connection)) {
            return $result;
        }

        $client = $this->clients->forConnection($connection);
        $why = $this->list($connection, $client, $stop);

        return $why === null || $why === 'max_pages' ? $this->read($connection, $client, $stop, $result) : ['stopped' => $result['stopped'] ?? $why] + $result;
    }

    /** @return string|null why the list ended before its last page */
    private function list(Connection $connection, ZohoHttpClient $client, \Closure $stop): ?string
    {
        $scope = new CheckpointScope(StatusPoller::CONSUMER, self::CURSOR, $connection->id(), InvoiceDocuments::SOURCE, $connection->environment());
        $saved = $this->checkpoints->get($scope);
        $revision = $saved?->revision ?? 0;
        $cursor = $saved?->cursor ?? [];
        $since = StatusPoller::time($cursor['since'] ?? null) ?? $this->firstSince($connection);
        $page = max(1, (int) ($cursor['page'] ?? 1));
        $started = $page > 1 ? StatusPoller::time($cursor['started'] ?? null) : null;
        $latest = $page > 1 ? StatusPoller::time($cursor['latest'] ?? null) : null;

        for ($read = 0; ; $read++) {
            if ($read >= self::PAGES) {
                return 'max_pages';
            }

            if (($why = $stop()) !== null) {
                return $why;
            }

            $started ??= $this->clients->clock()->now();
            $response = $client->get('/creditnotes', ['last_modified_time' => $since->modify('-' . self::OVERLAP_SECONDS . ' seconds')->format('Y-m-d\TH:i:sO'),
                'page' => $page, 'per_page' => self::PER_PAGE]);
            $rows = $response->json('creditnotes');

            if (!is_array($rows)) {
                throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered the list of credit notes without a list.');
            }

            $rows = array_values(array_filter($rows, is_array(...)));

            foreach ($rows as $row) {
                $latest = max($latest, StatusPoller::time($row['last_modified_time'] ?? null));
            }

            $this->listed($connection, $rows);
            $more = $rows !== [] && (bool) $response->json('page_context.has_more_page', false);
            $page++;
            $next = $more ? ['since' => self::text($since), 'page' => $page, 'started' => self::text($started), 'latest' => self::text($latest)]
                // Never past the start: a page read early may miss what changed later.
                : ['since' => self::text(max($since, min($latest ?? $since, $started)))];
            $stored = $this->checkpoints->locked($scope, static fn (Checkpoint $now) => $now->revision === $revision ? $next : null);

            if ($stored->revision !== ++$revision) {
                return 'other_run';
            }

            if (!$more) {
                return null;
            }
        }
    }

    /**
     * Looks through all credit notes of the organization, the oldest first, for those the status check never stored, because they did not
     * change since its first list. Those that may concern the shop are left to the status check, behind all it finds itself. A run stops
     * after `$pages` pages, near the day's budget or at Zoho's rate limit; the next goes on from there. One that ended starts again.
     *
     * @param bool $apply false stores neither credit notes nor the place, and looks at the pages the next run would
     * @return array{done: bool, stopped: string|null, page: int, seen: int, stored: int, created: string|null, pages: int} `page`: the next one; `seen`
     *     and `stored` since the scan began; `created`: when the last one looked at was made
     * @throws AZohoException when Zoho refuses or does not answer; the next run goes on with that page
     */
    public function scan(Connection $connection, bool $apply, int $pages): array
    {
        $client = $this->clients->forConnection($connection);
        $scope = new CheckpointScope(StatusPoller::CONSUMER, self::SCAN_CURSOR, $connection->id(), InvoiceDocuments::SOURCE, $connection->environment());
        $saved = $this->checkpoints->get($scope);
        $revision = $saved?->revision ?? 0;
        $at = ['page' => max(1, (int) ($saved?->cursor['page'] ?? 1)), 'seen' => (int) ($saved?->cursor['seen'] ?? 0), 'stored' => (int) ($saved?->cursor['stored'] ?? 0),
            'created' => $saved?->cursor['created'] ?? null];
        $end = static fn (?string $why, int $read, array $at): array => ['done' => $why === null, 'stopped' => $why, 'pages' => $read] + $at;

        for ($read = 0; ; $read++) {
            if ($read >= $pages) {
                return $end('pages', $read, $at);
            }

            if ($client->dayBudgetUsed() >= StatusPoller::BUDGET_SHARE) {
                return $end('budget', $read, $at);
            }

            try {
                // One made meanwhile comes last, so the pages before it stay as they are.
                $response = $client->get('/creditnotes', ['sort_column' => 'created_time', 'sort_order' => 'A', 'page' => $at['page'], 'per_page' => self::PER_PAGE]);
            } catch (RateLimitException) {
                return $end('rate_limit', $read, $at);
            }

            $rows = $response->json('creditnotes');

            if (!is_array($rows)) {
                throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered the list of credit notes without a list.');
            }

            $rows = array_values(array_filter($rows, is_array(...)));
            $stored = $this->listed($connection, $rows, self::OLDER, $apply);
            $more = $rows !== [] && (bool) $response->json('page_context.has_more_page', false);
            $last = StatusPoller::time($rows === [] ? null : ($rows[count($rows) - 1]['created_time'] ?? null));
            $at = ['page' => $at['page'] + 1, 'seen' => $at['seen'] + count($rows), 'stored' => $at['stored'] + $stored, 'created' => self::text($last) ?? $at['created']];

            if ($apply) {
                $mine = false;
                $now = $this->checkpoints->locked($scope, static function (Checkpoint $now) use ($revision, $more, $at, &$mine): ?array {
                    $mine = $now->revision === $revision;

                    return $mine ? ($more ? $at : ['page' => 1]) : null;
                });

                if (!$mine) {
                    return $end('other_run', $read + 1, ['page' => max(1, (int) ($now->cursor['page'] ?? 1))] + $at);
                }

                $revision = $now->revision;
            }

            if (!$more) {
                return $end(null, $read + 1, $at);
            }
        }
    }

    /** How many credit notes the scan found wait to be read. */
    public function olderWaiting(Connection $connection): int
    {
        return $this->accountant->notes($connection)->where('state', self::OLDER)->count();
    }

    /**
     * Keeps the credit notes that may concern the shop: made for one of its customers or with the reference of one of its refunds. Those of
     * aZoho are its own business ({@see RefundExporter}); of one voided it is told, as a credit note made by hand may have replaced it.
     *
     * @param list<array<string, mixed>> $rows
     * @param string $state of those not known before
     * @param bool $write false only counts them
     * @return int how many were not known before
     */
    private function listed(Connection $connection, array $rows, string $state = self::DUE, bool $write = true): int
    {
        $ids = array_values(array_filter(array_map(static fn (array $row) => self::id($row['creditnote_id'] ?? null), $rows)));

        if ($ids === []) {
            return 0;
        }

        $own = DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => CreditNoteDocuments::TYPE])->whereIn('zoho_id', $ids)->pluck('zoho_id')->all();
        $known = $this->accountant->notes($connection)->whereIn('creditnote_id', $ids)->get()->keyBy('creditnote_id')->all();
        $customers = array_values(array_unique(array_filter(array_map(static fn (array $row) => self::id($row['customer_id'] ?? null), $rows))));
        $contacts = $customers === [] ? [] : array_map(static fn ($contact) => $contact->externalId, $this->references->reverseMany(ZohoConnections::PROVIDER, ContactResolver::ENTITY, $customers, $connection->id(), $connection->environment()));
        $now = $this->now();
        $new = 0;

        foreach ($rows as $row) {
            $id = self::id($row['creditnote_id'] ?? null);
            $reference = self::id($row['reference_number'] ?? null);
            $before = $known[$id] ?? null;

            if ($write && $id !== null && in_array($id, $own, true) && ($row['status'] ?? null) === InvoiceDocuments::VOID) {
                $this->refunds->voidedInZoho($connection, $id);
            }

            if ($id === null || in_array($id, $own, true)
                || ($before === null && !in_array(self::id($row['customer_id'] ?? null), $contacts, true) && !str_starts_with((string) $reference, 'REFUND-'))) {
                continue;
            }

            if (!$write) {
                $new += $before === null ? 1 : 0;

                continue;
            }

            $modified = StatusPoller::time($row['last_modified_time'] ?? null);
            $values = self::state($row) + ['zoho_modified_at' => $modified === null ? null : Carbon::instance($modified)->setTimezone('UTC')->format('Y-m-d H:i:s'), 'updated_at' => $now];
            $changed = $before === null || $modified === null || $before->zoho_modified_at !== $values['zoho_modified_at'] || $before->status !== $values['status'];

            if ($before === null) {
                $new += DB::table(self::TABLE)->insertOrIgnore($values + ['connection_id' => $connection->id(), 'environment' => $connection->environment(), 'creditnote_id' => $id,
                    'state' => $state, 'created_at' => $now]);
            } elseif ($changed) {
                $this->accountant->notes($connection)->where('id', $before->id)->update($values + ['state' => self::DUE]);
            }
        }

        return $new;
    }

    /**
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function read(Connection $connection, ZohoHttpClient $client, \Closure $stop, array $result): array
    {
        $waiting = fn (array $states, int $limit) => $this->accountant->notes($connection)->whereIn('state', $states)->orderBy('updated_at')->orderBy('id')->limit($limit)->get();
        $notes = $waiting([self::DUE, self::READING], self::READS);

        // The older ones never hold up what changed now.
        foreach ($notes->concat($notes->count() < self::READS ? $waiting([self::OLDER], self::READS - $notes->count()) : []) as $note) {
            if (($why = $stop()) !== null) {
                return ['stopped' => $result['stopped'] ?? $why] + $result;
            }

            // One that fails is read again, at the end of the queue.
            $this->accountant->notes($connection)->where('id', $note->id)->update(['state' => self::READING, 'updated_at' => $this->now()]);

            try {
                $result['credit_notes'] += $this->one($connection, $client, $note);
                // Not over a new refund that asked meanwhile to read it again.
                $this->accountant->notes($connection)->where(['id' => $note->id, 'state' => self::READING])->update(['state' => self::READ, 'read_at' => $this->now()]);
            } catch (TransientException $e) {
                if ($e->errorCode !== TransientException::INVALID_RESPONSE) {
                    throw $e;
                }

                // Read again at the end of the queue; the others go on.
                $this->logger?->warning('aZoho: a credit note cannot be read', ['connection_id' => $connection->id(), 'creditnote_id' => (string) $note->creditnote_id]);
                $this->accountant->notes($connection)->where('id', $note->id)->update(['read_at' => $this->now(), 'updated_at' => $this->now()]);
            }
        }

        return $result;
    }

    /** @return int 1 when it was compared with a refund */
    private function one(Connection $connection, ZohoHttpClient $client, object $note): int
    {
        $id = (string) $note->creditnote_id;
        $detail = $this->detail($client, $id);
        $linked = $note->task_id === null ? null : $this->accountant->find((int) $note->task_id);

        if ($detail === null) {
            $this->accountant->notes($connection)->where('id', $note->id)->update(['status' => InvoiceDocuments::DELETED, 'task_id' => null, 'updated_at' => $this->now()]);
            $linked === null ? $this->accountant->voidedUnlinked($connection, $note, 'deleted') : $this->accountant->lost($connection, $linked, AccountantRefunds::LOST_GONE);
            $this->reviews->settled($connection, self::subject($id), 'The credit note was deleted in Zoho.');

            return 0;
        }

        $refunds = $this->refundsOf($client, $id);
        $applied = CreditNoteReconciler::applied($detail);
        $this->accountant->notes($connection)->where('id', $note->id)->update(self::state($detail) + [
            'invoice_id' => self::id($detail['invoice_id'] ?? null),
            'applied' => $applied === [] ? null : json_encode($applied, JSON_THROW_ON_ERROR),
            'taxes' => self::taxes($detail),
            'refunded' => array_reduce($refunds, static fn (string $sum, array $r) => Decimal::add($sum, is_numeric($r['amount'] ?? null) ? Decimal::of($r['amount']) : '0'), '0'),
            'updated_at' => $this->now()]);
        $note = $this->accountant->notes($connection)->where('id', $note->id)->first();

        if (in_array($note->status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)) {
            $this->accountant->notes($connection)->where('id', $note->id)->update(['task_id' => null]);
            $linked === null ? $this->accountant->voidedUnlinked($connection, $note, 'void') : $this->accountant->lost($connection, $linked, AccountantRefunds::LOST_VOID);
            $this->reviews->settled($connection, self::subject($id), 'The credit note was voided in Zoho.');

            return 0;
        }

        [$task, $why, $dismissed] = $this->task($connection, $note);

        if ($why === 'none' && ($linked === null || $this->refunds->named($connection, $note) !== [])) {
            $task = $this->refunds->replaced($connection, $note);
        }

        if ($task === null) {
            $linked === null || $this->accountant->lost($connection, $linked, 'creditnote_changed');
            $this->unmatched($connection, $note, $why, $dismissed);

            return 0;
        }

        if ($linked !== null && (int) $linked->id !== (int) $task->id) {
            $this->accountant->lost($connection, $linked, 'creditnote_changed');
        }

        $this->reviews->settled($connection, self::subject($id), 'The credit note belongs to a refund of the shop.');
        $invoice = $this->invoices->raw($connection, (string) $task->invoice_id);

        if ($invoice === []) {
            throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered the invoice of a credit note without the invoice.');
        }

        if ($this->accountant->compared($connection, $task, $note, CreditNoteReconciler::compare($task, $detail, $refunds, $invoice)) === null) {
            // Dismissed while the credit note was read.
            $this->unmatched($connection, $note, 'dismissed', $task);

            return 0;
        }

        return 1;
    }

    /** @param object|null $dismissed the dismissed task the credit note fits */
    private function unmatched(Connection $connection, object $note, string $why, ?object $dismissed): void
    {
        $id = (string) $note->creditnote_id;
        $this->accountant->notes($connection)->where('id', $note->id)->update(['task_id' => null]);
        $this->reviews->raise($connection, Reviews::CREDIT_NOTE_UNMATCHED, self::subject($id), [
            'creditnote_id' => $id, 'creditnote_number' => (string) ($note->number ?? ''), 'total' => Decimal::of($note->total ?? '0'), 'currency' => (string) ($note->currency ?? ''),
            'issued_on' => (string) ($note->issued_on ?? ''), 'invoices' => implode(', ', array_keys((array) json_decode((string) ($note->applied ?? ''), true))), 'why' => [$why],
        ] + ($dismissed === null ? [] : ['dismissed_task' => (int) $dismissed->id, 'order' => (string) $dismissed->local_id]));
    }

    /**
     * The one refund task the credit note is for: the one it was linked to, its reference, its invoice, or its customer and amount.
     *
     * One that names a dismissed refund by its reference, or one aZoho made a credit note for itself (RefundExporter::replaced()), is no
     * other's, also when it was linked to another before; one that fits only dismissed tasks names the first of them.
     *
     * @return array{0: ?object, 1: string, 2: ?object} the task, or why none: `none` | `ambiguous` | `dismissed`, and then the dismissed task
     */
    private function task(Connection $connection, object $note): array
    {
        $candidates = $this->accountant->candidates($connection, $note);
        $dismissed = $this->accountant->dismissed($connection, $note);
        $invoices = AccountantRefunds::invoicesOf($note);
        $amount = static fn (object $task): bool => (string) $task->currency === (string) $note->currency && $note->total !== null
            && Decimal::cmp(Decimal::of($task->amount), Decimal::of($note->total)) === 0;

        $rules = [
            static fn (object $task): bool => (string) $task->creditnote_id === (string) $note->creditnote_id,
            'reference' => static fn (object $task): bool => (string) $note->reference !== '' && $task->reference === (string) $note->reference,
            static fn (object $task): bool => in_array((string) $task->invoice_id, $invoices, true) && $amount($task),
            static fn (object $task): bool => in_array((string) $task->invoice_id, $invoices, true),
            static fn (object $task): bool => (string) $task->customer_id === (string) $note->customer_id && $amount($task),
        ];

        $named = array_values(array_filter($dismissed, $rules['reference']));

        if (array_filter($candidates, $rules['reference']) === []) {
            if ($named !== []) {
                return [null, 'dismissed', $named[0]];
            }

            if ($this->refunds->named($connection, $note) !== []) {
                return [null, 'none', null];
            }
        }

        foreach ($rules as $fits) {
            $found = array_values(array_filter($candidates, $fits));

            if (count($found) === 1) {
                return [$found[0], '', null];
            }

            if (count($found) > 1) {
                return [null, 'ambiguous', null];
            }
        }

        foreach ($rules as $fits) {
            if (($found = array_values(array_filter($dismissed, $fits))) !== []) {
                return [null, 'dismissed', $found[0]];
            }
        }

        return [null, 'none', null];
    }

    /** @return array<string, mixed>|null null when Zoho has it no more */
    private function detail(ZohoHttpClient $client, string $id): ?array
    {
        try {
            $creditNote = $client->get('/creditnotes/' . rawurlencode($id))->json('creditnote');
        } catch (AZohoException $e) {
            return ($e->context['http_status'] ?? null) === 404 ? null : throw $e;
        }

        return is_array($creditNote) && (string) ($creditNote['creditnote_id'] ?? '') === $id ? $creditNote
            : throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered without the credit note.');
    }

    /** @return list<array<string, mixed>> */
    private function refundsOf(ZohoHttpClient $client, string $id): array
    {
        $rows = $client->get('/creditnotes/' . rawurlencode($id) . '/refunds')->json('creditnote_refunds');

        return is_array($rows) ? array_values(array_filter($rows, is_array(...)))
            : throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered the refunds of a credit note without a list.');
    }

    /** The first list goes back to the first invoice aZoho exported over the connection. */
    private function firstSince(Connection $connection): \DateTimeImmutable
    {
        $first = DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE])->min('created_at');

        return $first !== null ? new \DateTimeImmutable((string) $first, new \DateTimeZone('UTC'))
            : $this->clients->clock()->now()->modify('-' . self::FIRST_DAYS . ' days');
    }

    /**
     * @param array<string, mixed> $creditNote a row of the list, or the credit note
     * @return array<string, mixed>
     */
    private static function state(array $creditNote): array
    {
        $status = is_string($creditNote['status'] ?? null) && preg_match('/^[a-z_]{1,32}$/D', $creditNote['status']) === 1 ? $creditNote['status'] : 'unknown';
        $date = is_string($creditNote['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $creditNote['date']) === 1 ? $creditNote['date'] : null;
        $currency = strtoupper((string) ($creditNote['currency_code'] ?? ''));

        return [
            'number' => self::id($creditNote['creditnote_number'] ?? null),
            'customer_id' => self::id($creditNote['customer_id'] ?? null),
            'reference' => self::id($creditNote['reference_number'] ?? null),
            'status' => $status,
            'currency' => preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : null,
            'total' => is_numeric($creditNote['total'] ?? null) ? Decimal::of($creditNote['total']) : null,
            'balance' => is_numeric($creditNote['balance'] ?? null) ? Decimal::of($creditNote['balance']) : null,
            'issued_on' => $date,
        ];
    }

    /**
     * Whether the credit note Zoho answered now differs from what the status check stored and compared, so it must be compared again.
     *
     * @param array<string, mixed> $detail
     */
    public static function changed(object $note, array $detail): bool
    {
        $applied = CreditNoteReconciler::applied($detail);
        $now = self::state($detail) + ['invoice_id' => self::id($detail['invoice_id'] ?? null),
            'applied' => $applied === [] ? null : json_encode($applied, JSON_THROW_ON_ERROR), 'taxes' => self::taxes($detail)];

        foreach ($now as $column => $value) {
            $stored = $note->{$column} ?? null;
            $same = in_array($column, ['total', 'balance'], true) && $value !== null && is_numeric($stored)
                ? Decimal::cmp($value, Decimal::of($stored)) === 0
                : (string) $stored === (string) $value;

            if (!$same) {
                return true;
            }
        }

        return false;
    }

    /**
     * The tax by rate of the credit note, which its comparison checks, as stored: never null, so a row read before it was stored differs.
     *
     * @param array<string, mixed> $detail
     */
    public static function taxes(array $detail): string
    {
        $rates = CreditNoteReconciler::rates($detail);
        ksort($rates, SORT_STRING);

        return json_encode($rates, JSON_THROW_ON_ERROR);
    }

    public static function subject(string $creditNoteId): string
    {
        return 'creditnote:' . $creditNoteId;
    }

    private static function id(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' || strlen($text) > 64 ? null : $text;
    }

    private static function text(?\DateTimeImmutable $time): ?string
    {
        return $time?->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    private function now(): string
    {
        return Carbon::instance($this->clients->clock()->now())->setTimezone('UTC')->format('Y-m-d H:i:s');
    }
}
