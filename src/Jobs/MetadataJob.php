<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Jobs;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobId;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\PrincipalReference;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Organization\OrganizationService;
use Illuminate\Support\Facades\DB;

/** The `azoho.metadata` job: refreshes the organization and its snapshot of one connection (§24.1). */
final class MetadataJob implements JobHandlerInterface
{
    public const TYPE = 'azoho.metadata';

    public function __construct(private readonly OrganizationService $organizations, private readonly ZohoClientFactory $clients)
    {
    }

    /** One unfinished refresh per connection, whoever asks. */
    public static function request(Connection $connection): JobRequest
    {
        return new JobRequest(self::TYPE, 1, ['connection_id' => $connection->id()], new ExecutionContext('azoho', $connection->id(), $connection->environment()),
            $connection->id(), principal: PrincipalReference::system('azoho'));
    }

    /** The last refresh asked for, null when there is none. */
    public static function last(TaskQueue $jobs, string $connectionId): ?JobStatus
    {
        return self::lastOf($jobs, self::TYPE, $connectionId);
    }

    /** The last job of a type for a connection. The queue finds a job by its id only, so the id is read from its table. */
    public static function lastOf(TaskQueue $jobs, string $type, string $connectionId): ?JobStatus
    {
        $row = self::lastRow($type, $connectionId);

        return $row === null ? null : $jobs->status(new JobId((string) $row->id));
    }

    /**
     * The id, status and updated_at of the last job of a type for a connection. The query sorts by creation alone, so that an
     * index can carry the order; jobs of one second, few as only one at a time is unfinished, are told apart here.
     */
    public static function lastRow(string $type, string $connectionId): ?object
    {
        $rows = DB::table(JobTable::TABLE)->where('job_type', $type)->where('deduplication_key', $connectionId)
            ->orderByDesc('created_at')->limit(10)->get(['id', 'status', 'created_at', 'updated_at'])->all();
        usort($rows, static fn (object $a, object $b) => [$b->created_at, $b->updated_at] <=> [$a->created_at, $a->updated_at]);

        return $rows[0] ?? null;
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        try {
            $snapshot = $this->organizations->refreshMetadata((string) ($request->payload['connection_id'] ?? ''))->config()['org_snapshot'] ?? [];

            return JobOutcome::succeeded(['fetched_at' => $snapshot['fetched_at'] ?? null, 'unavailable' => array_keys($snapshot['unavailable'] ?? [])]);
        } catch (RateLimitException|TransientException|InDoubtException $e) {
            return JobOutcome::retry($e->deliveryReason(), $e->retryAt === null ? null : max(1, $e->retryAt->getTimestamp() - $this->clients->clock()->now()->getTimestamp()));
        } catch (ConnectionException) {
            return JobOutcome::retry('The connection changed meanwhile.');
        } catch (AZohoException $e) {
            return JobOutcome::permanent($e->deliveryReason(), $e->messageKey());
        }
    }
}
