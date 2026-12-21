<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aZoho\Console\PollCommand;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Jobs\MetadataJob;
use Elcreator\aZoho\Jobs\StatusJob;
use Elcreator\aZoho\Sync\StatusPoller;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

const AZOHO_INVOICES = '/books/v3/invoices';

beforeEach(function () {
    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->export = function (string $order = '813', string $trigger = 'on_order'): string {
        $this->shop->orders[$order] ??= azohoSimpleOrder(['localId' => $order, 'reference' => 'SK-' . $order]);

        return azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders[$order], $this->connection, $trigger)['invoice_id'];
    };
    $this->poll = fn (array $package = []): array => azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    $this->row = fn (string $id, string $type = 'invoice'): ?object => DB::table('azoho_documents')->where(['doc_type' => $type, 'zoho_id' => $id])->first();
    // A change somebody makes in Zoho now.
    $this->edit = function (string $id, array $values): void {
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $invoices[$id] = $values + ['last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')] + $invoices[$id];
    };
    $this->remove = function (string $id): void {
        unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$id]);
    };
    $this->lists = fn (): array => array_values(array_filter($this->fake->calls('GET'), fn ($call) => $call->path === AZOHO_INVOICES));
    $this->reads = fn (): array => array_values(array_filter($this->fake->calls('GET'), fn ($call) => str_starts_with($call->path, AZOHO_INVOICES . '/')));
    $this->document = fn (string $id) => (new DocumentQueries())->findByExternal('zoho', $this->connection->id(), 'live', $id);
    $this->events = fn (): array => DB::table('afina_events')->pluck('event_type')->countBy()->all();
    $this->cursor = fn (): array => azohoPoller($this->services, $this->shop)->checkpoint($this->connection)?->cursor ?? [];
    $this->warnings = fn (string $text): int => count(array_filter($this->services['logger']->records, fn (array $record) => str_contains($record['message'], $text)));
    // Runs once, right after Zoho answered the next such request.
    $this->after = function (string $path, Closure $step): void {
        $state = 'waiting';
        $this->http->globalRequestMiddleware(function ($request) use (&$state, $path) {
            $state !== 'waiting' || $request->getMethod() !== 'GET' || !fnmatch($path, $request->getUri()->getPath()) || $state = 'asked';

            return $request;
        });
        $this->http->globalResponseMiddleware(function ($response) use (&$state, $step) {
            if ($state === 'asked') {
                $state = 'done';
                $step();
            }

            return $response;
        });
    };
});

it('learns that an invoice was paid in Zoho and makes nothing of it but the status', function () {
    $id = ($this->export)();
    ($this->export)('900');
    $this->fake->advance(600);
    ($this->edit)($id, ['status' => 'paid', 'balance' => 0.0, 'invoice_number' => 'INV-9']);
    $tables = ['azoho_documents', 'afina_documents', 'afina_operations', 'afina_external_refs', 'afina_events'];
    $count = fn () => array_map(fn (string $table) => DB::table($table)->count(), $tables);
    $before = $count();
    $this->fake->clearJournal();
    $result = ($this->poll)();

    expect($result)->toBe(['pages' => 1, 'changed' => 1, 'reread' => 2, 'deleted' => 0, 'payments' => 0, 'credit_notes' => 0, 'stopped' => null])
        ->and(($this->row)($id))->toMatchObject(['status' => 'paid', 'zoho_number' => 'INV-9', 'finalized' => 1, 'drift_flag' => 0, 'drift_note' => null])
        ->and((float) ($this->row)($id)->balance)->toBe(0.0)
        ->and($count())->toBe($before)
        ->and($this->fake->writes())->toBe([]);

    $this->fake->advance(60);
    expect(($this->poll)()['changed'])->toBe(0);
});

it('ignores an invoice aZoho did not export', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    $invoices['777'] = ['invoice_id' => '777', 'last_modified_time' => '2026-12-10T10:09:00+0000'] + $invoices[$id];
    ($this->poll)();

    expect(($this->row)('777'))->toBeNull()->and(DB::table('azoho_documents')->count())->toBe(1);
});

it('reports a void and an issued invoice to aFina once, however often it sees them', function () {
    [$void, $draft] = [($this->export)(), ($this->export)('900', 'manual')];
    $this->fake->advance(600);
    ($this->edit)($void, ['status' => 'void', 'balance' => 0.0]);
    ($this->edit)($draft, ['status' => 'sent']);
    $before = ($this->events)();

    foreach ([1, 2, 3] as $run) {
        $this->fake->advance(60);
        ($this->poll)();
    }

    expect(($this->document)($void)->status())->toBe(DocumentStatus::CANCELLED)
        ->and(($this->document)($draft)->status())->toBe(DocumentStatus::ISSUED)
        ->and(($this->document)($draft)->links)->toHaveCount(1)
        ->and(($this->events)()['DocumentStatusChanged'] - ($before['DocumentStatusChanged'] ?? 0))->toBe(1)
        ->and(($this->events)()['DocumentIssued'] - $before['DocumentIssued'])->toBe(1)
        ->and(($this->events)()['InvoiceCreated'])->toBe($before['InvoiceCreated']);
});

it('does not issue a draft that waits for an approval in Zoho', function () {
    $id = ($this->export)('813', 'manual');
    $this->fake->advance(600);
    ($this->edit)($id, ['status' => 'pending_approval']);
    ($this->poll)();

    expect(($this->row)($id)->status)->toBe('pending_approval')->and(($this->document)($id)->status())->toBe(DocumentStatus::DRAFT);
});

it('keeps what Zoho leaves out of the list', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->edit)($id, ['status' => null, 'total' => null, 'balance' => null, 'invoice_number' => null]);
    $before = ($this->row)($id);
    ($this->poll)();

    expect(($this->row)($id))->toMatchObject(['status' => 'sent', 'zoho_number' => $before->zoho_number, 'total' => $before->total, 'balance' => $before->balance]);
});

it('does not put an older answer of Zoho over what an export stored meanwhile, and looks again', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->edit)($id, ['status' => 'viewed']);
    $this->fake->advance(540);
    ($this->edit)(($this->export)('900'), []);
    $this->fake->advance(60);
    ($this->after)(AZOHO_INVOICES, function () use ($id) {
        ($this->edit)($id, ['status' => 'paid', 'balance' => 0.0]);
        azohoInvoices($this->services, $this->shop)['documents']->status(($this->row)($id), 'paid', '0');
    });

    expect(($this->poll)()['changed'])->toBe(0)
        ->and(($this->row)($id)->status)->toBe('paid')
        // Not past the invoice it left out.
        ->and(($this->cursor)()['since'])->toBe('2026-12-10T10:10:00+00:00');

    $this->fake->advance(3600);
    ($this->edit)($id, ['status' => 'sent', 'balance' => 123.0]);
    ($this->poll)();
    expect(($this->row)($id)->status)->toBe('sent');
});

it('starts where the known invoices were last seen and then asks with an overlap', function () {
    ($this->export)();
    $this->fake->advance(3600);
    $other = ($this->export)('900');
    $this->fake->advance(600);
    ($this->poll)();
    $this->fake->advance(900);
    ($this->poll)(['poll' => ['overlap_seconds' => 120]]);
    ($this->poll)(['poll' => ['overlap_seconds' => 0]]);

    expect(array_map(fn ($call) => $call->query['last_modified_time'], ($this->lists)()))
        ->toBe(['2026-12-10T09:55:00+0000', '2026-12-10T10:58:00+0000', '2026-12-10T10:59:00+0000'])
        ->and(($this->row)($other)->last_seen_at)->toBe('2026-12-10 11:25:00');
});

it('stops listing the same invoices again an hour after the last change', function () {
    ($this->export)();
    ($this->poll)();
    $this->fake->advance(3000);
    ($this->poll)();
    $this->fake->advance(900);
    ($this->poll)();
    $this->fake->advance(900);
    ($this->poll)();

    expect(array_map(fn ($call) => $call->query['last_modified_time'], ($this->lists)()))
        ->toBe(['2026-12-10T09:55:00+0000', '2026-12-10T09:55:00+0000', '2026-12-10T09:55:00+0000', '2026-12-10T10:00:00+0000']);
});

it('looks back no further than the stale days on the first run', function () {
    $id = ($this->export)();
    $this->fake->advance(40 * 86400);
    ($this->poll)();

    expect(($this->lists)()[0]->query['last_modified_time'])->toBe('2027-01-12T09:55:00+0000')
        ->and(($this->reads)()[0]->path)->toEndWith($id);
});

it('corrects once what happened long before the first check to invoices stored as settled', function () {
    [$reopened, $voided, $voidOpen, $paid] = array_map(fn (string $n) => ($this->export)($n), ['901', '902', '903', '904']);
    DB::table('azoho_documents')->whereIn('zoho_id', [$reopened, $voided, $paid])->update(['status' => 'paid', 'balance' => 0]);
    DB::table('azoho_documents')->where('zoho_id', $voidOpen)->update(['status' => 'void', 'balance' => 0]);
    $this->fake->advance(10 * 86400);
    ($this->edit)($reopened, []);
    ($this->edit)($voidOpen, []);
    ($this->edit)($voided, ['status' => 'void', 'balance' => 0.0]);
    ($this->edit)($paid, ['status' => 'paid', 'balance' => 0.0]);
    $this->fake->advance(30 * 86400);
    $this->fake->clearJournal();
    $first = ($this->poll)();
    $this->fake->advance(900);
    $second = ($this->poll)();
    $status = fn (string $id) => ($this->row)($id)->status;

    expect(array_map($status, [$reopened, $voided, $voidOpen, $paid]))->toBe(['sent', 'void', 'sent', 'paid'])
        ->and(($this->document)($voided)->status())->toBe(DocumentStatus::CANCELLED)
        ->and([$first['changed'], $second['changed']])->toBe([3, 0])
        ->and(array_map(fn ($call) => $call->query['last_modified_time'], ($this->lists)()))->toBe(['2026-12-10T09:55:00+0000', '2027-01-19T08:55:00+0000'])
        // Each once, for its content.
        ->and(($this->reads)())->toHaveCount(4);
});

it('starts no earlier for settled invoices once a check has passed', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->poll)();
    DB::table('azoho_documents')->where('zoho_id', $id)->update(['status' => 'paid', 'last_seen_at' => '2026-01-01 00:00:00']);
    $this->fake->advance(60);
    ($this->poll)();

    expect(($this->lists)()[1]->query['last_modified_time'])->toBe('2026-12-10T09:55:00+0000');
});

it('starts the first list no earlier for an invoice known as deleted', function () {
    $id = ($this->export)();
    DB::table('azoho_documents')->where('zoho_id', $id)->update(['status' => InvoiceDocuments::DELETED]);
    $this->fake->advance(40 * 86400);
    ($this->poll)();

    expect(($this->lists)()[0]->query['last_modified_time'])->toBe('2027-01-12T09:55:00+0000');
});

it('starts the first list at the oldest open invoice when none is read by id', function () {
    $id = ($this->export)();
    $this->fake->advance(86400);
    ($this->edit)($id, ['status' => 'viewed']);
    $this->fake->advance(40 * 86400);
    ($this->poll)(['reconcile' => ['stale_days' => 0]]);

    expect(($this->row)($id)->status)->toBe('viewed')
        ->and(($this->lists)()[0]->query['last_modified_time'])->toBe('2026-12-10T09:55:00+0000');
});

/** 450 more invoices in Zoho, all newer than the exported one, which Zoho therefore lists last. */
function azohoManyInvoices(object $test, string $id): void
{
    $invoices = &$test->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];

    foreach (range(1, 450) as $n) {
        $invoices["9{$n}"] = ['invoice_id' => "9{$n}", 'created_time' => '2026-12-10T10:05:00+0000', 'last_modified_time' => '2026-12-10T10:09:00+0000'] + $invoices[$id];
    }
}

it('stops at the page limit and goes on there in the next run', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->edit)($id, ['status' => 'viewed']);
    azohoManyInvoices($this, $id);
    $package = ['poll' => ['max_pages' => 1]];
    $first = ($this->poll)($package);
    $cursor = ($this->cursor)();

    expect([$first['pages'], $first['stopped'], ($this->row)($id)->status])->toBe([1, 'max_pages', 'sent'])
        ->and([$cursor['since'], $cursor['page']])->toBe(['2026-12-10T10:00:00+00:00', 2]);

    $this->fake->advance(900);
    ($this->poll)($package);
    $last = ($this->poll)($package);

    expect($last['stopped'])->toBeNull()
        ->and(($this->row)($id)->status)->toBe('viewed')
        ->and(array_map(fn ($call) => (int) $call->query['page'], ($this->lists)()))->toBe([1, 2, 3])
        ->and(($this->cursor)())->toBe(['since' => '2026-12-10T10:10:00+00:00']);
});

it('goes on with the long first list after a page limit and a refusal', function () {
    $id = ($this->export)();
    DB::table('azoho_documents')->where('zoho_id', $id)->update(['status' => 'paid', 'balance' => 0]);
    $this->fake->advance(600);
    ($this->edit)($id, ['status' => 'void', 'balance' => 0.0]);
    azohoManyInvoices($this, $id);
    $this->fake->advance(30 * 86400);
    $package = ['poll' => ['max_pages' => 1]];
    ($this->poll)($package);
    $this->fake->inject(Fault::rateLimited(120), 'GET', AZOHO_INVOICES);
    azohoCatch(fn () => ($this->poll)($package));
    $this->fake->advance(180);
    ($this->poll)($package);
    ($this->poll)($package);

    expect(($this->row)($id)->status)->toBe('void')
        ->and(array_map(fn ($call) => [(int) $call->query['page'], $call->query['last_modified_time']], ($this->lists)()))
        ->toBe(array_map(fn (int $page) => [$page, '2026-12-10T09:55:00+0000'], [1, 2, 2, 3]));
});

it('keeps the pages before a refused one', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->edit)($id, ['status' => 'viewed']);
    azohoManyInvoices($this, $id);
    ($this->after)(AZOHO_INVOICES, fn () => $this->fake->inject(Fault::rateLimited(120), 'GET', AZOHO_INVOICES));
    $error = azohoCatch(fn () => ($this->poll)());

    expect($error)->toBeInstanceOf(Elcreator\aZoho\Exceptions\RateLimitException::class)
        ->and(($this->cursor)()['page'])->toBe(2);

    $this->fake->advance(180);
    ($this->poll)();

    expect(($this->row)($id)->status)->toBe('viewed')
        ->and(array_map(fn ($call) => (int) $call->query['page'], ($this->lists)()))->toBe([1, 2, 2, 3]);
});

it('handles a page again that broke off in the middle', function () {
    [$first, $second] = [($this->export)(), ($this->export)('900')];
    $this->fake->advance(600);
    ($this->edit)($first, ['status' => 'void', 'balance' => 0.0]);
    ($this->edit)($second, ['status' => 'viewed']);
    DB::statement("CREATE TRIGGER broken BEFORE UPDATE ON azoho_documents WHEN OLD.zoho_id = '{$second}' BEGIN SELECT RAISE(ABORT, 'lost'); END");

    expect(azohoCatch(fn () => ($this->poll)()))->toBeInstanceOf(Illuminate\Database\QueryException::class)
        ->and(($this->row)($first)->status)->toBe('void')
        ->and(($this->cursor)())->toBe([]);

    DB::statement('DROP TRIGGER broken');
    $this->fake->advance(60);
    ($this->poll)();

    expect(($this->row)($second)->status)->toBe('viewed')
        ->and(($this->events)()['DocumentStatusChanged'])->toBe(1);
});

it('reads an open invoice not seen for days by id and reports a deleted one once', function () {
    $id = ($this->export)();
    ($this->remove)($id);
    $this->fake->advance(7 * 86400 + 60);
    $before = ($this->events)();
    $this->fake->clearJournal();

    expect(($this->poll)()['deleted'])->toBe(1);
    $this->fake->advance(8 * 86400);

    expect(($this->poll)()['deleted'])->toBe(0)
        ->and(($this->row)($id)->status)->toBe(InvoiceDocuments::DELETED)
        ->and(($this->reads)())->toHaveCount(1)
        ->and($this->fake->writes())->toBe([])
        ->and(($this->warnings)('deleted in Zoho'))->toBe(1)
        ->and(($this->events)())->toBe($before)
        ->and(($this->document)($id)->status())->toBe(DocumentStatus::ISSUED);

    // Neither does the next change of the order.
    $this->shop->orders['813'] = azohoSimpleOrder(['lines' => [azohoLine()], 'reference' => 'SK-CHANGED']);
    azohoInvoices($this->services, $this->shop)['exporter']->orderChanged($this->shop->orders['813'], $this->connection);
    expect($this->fake->writes(AZOHO_INVOICES))->toBe([]);
});

it('reads a few of the open invoices a run, never the settled ones', function () {
    $ids = array_map(fn (int $n) => ($this->export)((string) $n), range(901, 908));
    // The first check has passed them, so no list names them again.
    $this->fake->advance(3600);
    ($this->export)();
    ($this->poll)();
    DB::table('azoho_documents')->where('zoho_id', $ids[0])->update(['status' => 'paid']);
    DB::table('azoho_documents')->where('zoho_id', $ids[1])->update(['status' => 'void']);
    $this->fake->advance(8 * 86400);
    $runs = [];

    foreach ([1, 2, 3] as $run) {
        $runs[] = ($this->poll)()['reread'];
        $this->fake->advance(900);
    }

    // The order exported right before the first check is read once more for its content.
    expect($runs)->toBe([6, 1, 0])
        ->and(($this->poll)(['reconcile' => ['stale_days' => 0]])['reread'])->toBe(0);
});

it('leaves a draft edited in Zoho to the accountant after the check saw the edit', function () {
    $id = ($this->export)('813', 'manual');
    $this->fake->advance(600);
    ($this->edit)($id, ['total' => 150.0, 'balance' => 150.0]);
    ($this->poll)();

    expect(($this->row)($id))->toMatchObject(['drift_flag' => 1, 'drift_note' => InvoiceDocuments::EDITED])
        ->and([(float) ($this->row)($id)->total, (float) ($this->row)($id)->exported_total, (float) ($this->row)($id)->drift_amount])->toBe([150.0, 123.0, 27.0]);

    $this->fake->advance(60);
    $this->shop->orders['813'] = azohoSimpleOrder(['reference' => 'SK-CHANGED']);
    azohoInvoices($this->services, $this->shop)['exporter']->orderChanged($this->shop->orders['813'], $this->connection);

    expect($this->fake->record('invoices', $id)['total'])->toBe(150.0);

    ($this->edit)($id, ['total' => 123.0, 'balance' => 123.0]);
    $this->fake->advance(60);
    ($this->poll)();
    expect(($this->row)($id))->toMatchObject(['drift_flag' => 0, 'drift_note' => null]);
});

it('takes its flag back when a later edit brings the total near the order again', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->edit)($id, ['total' => 150.0, 'balance' => 150.0]);
    ($this->poll)();
    expect(($this->row)($id)->drift_note)->toBe(InvoiceDocuments::EDITED);

    $this->fake->advance(60);
    ($this->edit)($id, ['total' => 123.03, 'balance' => 123.03]);
    $this->fake->advance(60);
    ($this->poll)();
    expect(($this->row)($id))->toMatchObject(['drift_flag' => 0, 'drift_note' => null])
        ->and((float) ($this->row)($id)->drift_amount)->toBe(0.03);
});

it('keeps the flag an export set for a smaller difference than the check flags', function () {
    $id = ($this->export)('813', 'manual');
    $this->fake->advance(600);
    ($this->edit)($id, ['total' => 123.03, 'balance' => 123.03]);
    $this->shop->orders['813'] = azohoSimpleOrder(['reference' => 'SK-CHANGED']);
    azohoInvoices($this->services, $this->shop)['exporter']->orderChanged($this->shop->orders['813'], $this->connection);
    $this->fake->advance(60);
    ($this->edit)($id, ['total' => 123.02, 'balance' => 123.02]);
    $this->fake->advance(60);
    ($this->poll)();

    expect(($this->row)($id))->toMatchObject(['drift_flag' => 1, 'drift_note' => InvoiceDocuments::EDITED]);
});

it('does not rewrite a draft edited in Zoho by less than the check flags', function () {
    $id = ($this->export)('813', 'manual');
    $this->fake->advance(600);
    ($this->edit)($id, ['total' => 123.03, 'balance' => 123.03]);
    ($this->poll)();
    expect((float) ($this->row)($id)->total)->toBe(123.03)->and(($this->row)($id)->drift_note)->toBeNull();

    $this->shop->orders['813'] = azohoSimpleOrder(['reference' => 'SK-CHANGED']);
    azohoInvoices($this->services, $this->shop)['exporter']->orderChanged($this->shop->orders['813'], $this->connection);

    expect($this->fake->record('invoices', $id))->toMatchArray(['total' => 123.03, 'reference_number' => 'DEMO-813'])
        ->and(($this->row)($id)->drift_note)->toBe(InvoiceDocuments::EDITED);
});

it('still keeps a cancellation from voiding an invoice edited in Zoho by a cent', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->edit)($id, ['total' => 123.01, 'balance' => 123.01]);
    ($this->poll)();
    expect(($this->row)($id))->toMatchObject(['drift_flag' => 0, 'drift_note' => null]);

    $this->fake->advance(60);
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
    $event = azohoOrderEvent();
    DB::table('afina_source_journal')->insert(['source' => 'scommerce', 'environment' => 'live', 'aggregate_key' => 'order:813', 'revision' => 1, 'mutation_key' => 'm1',
        'event_id' => $event->event_id, 'fingerprint' => 'f1', 'before' => '{"status":3}', 'after' => '{"status":9}']);
    $outcome = azohoDelivery($this->services, $this->shop)->order($this->connection->id(), $event);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_INVOICE_CHANGED'])
        ->and($this->fake->record('invoices', $id)['status'])->toBe('sent');
});

it('keeps the flag of an order changed since its invoice', function () {
    $id = ($this->export)();
    $this->shop->orders['813'] = azohoSimpleOrder(['reference' => 'SK-CHANGED']);
    azohoInvoices($this->services, $this->shop)['exporter']->orderChanged($this->shop->orders['813'], $this->connection);
    $this->fake->advance(600);
    ($this->edit)($id, ['total' => 130.0, 'balance' => 130.0]);
    ($this->poll)();

    expect(($this->row)($id))->toMatchObject(['drift_flag' => 1, 'drift_note' => InvoiceDocuments::ORDER_CHANGED])
        ->and((float) ($this->row)($id)->drift_amount)->toBe(7.0);
});

it('touches neither credit notes and their reservations nor the marker of a void', function () {
    $id = ($this->export)();
    DB::table('azoho_documents')->where('zoho_id', $id)->update(['voiding_until' => '2026-12-10 10:20:00', 'emitted' => 1]);
    $note = ['doc_type' => 'credit_note', 'parent_zoho_id' => $id, 'last_seen_at' => '2026-11-01 00:00:00'] + (array) ($this->row)($id);
    unset($note['id']);
    // Also one with the id of an invoice Zoho lists.
    DB::table('azoho_documents')->insert([['zoho_id' => 'pending-1', 'status' => 'pending'] + $note, ['zoho_id' => $id, 'status' => 'open'] + $note]);
    $notes = fn () => DB::table('azoho_documents')->where('doc_type', 'credit_note')->orderBy('id')->get()->toArray();
    $before = $notes();
    $this->fake->advance(600);
    ($this->edit)($id, ['status' => 'viewed']);
    $this->fake->clearJournal();
    ($this->poll)();

    expect($notes())->toEqual($before)
        ->and(($this->row)($id))->toMatchObject(['status' => 'viewed', 'voiding_until' => '2026-12-10 10:20:00', 'emitted' => 1])
        ->and(($this->reads)())->toHaveCount(1);
});

it('asks Zoho nothing without an exported invoice or while it is switched off', function (Closure $off) {
    $package = $off->call($this) ?? [];
    $this->fake->clearJournal();

    expect(($this->poll)($package)['stopped'])->toBe('not_wanted')->and($this->fake->calls())->toBe([]);
})->with([
    'no invoice' => [function () {}],
    'poll.enabled' => [function () { ($this->export)(); return ['poll' => ['enabled' => false]]; }],
    'poll.enabled of the connection' => [function () {
        ($this->export)();
        $this->services['connections']->updateSettings($this->connection, fn (array $s) => ['azoho' => ['poll.enabled' => false]] + $s);
    }],
    'the export' => [function () {
        ($this->export)();
        $this->services['connections']->updateSettings($this->connection, fn (array $s) => ['export_enabled' => false] + $s);
    }],
]);

it('leaves the last quarter of the daily budget to the exports', function () {
    ($this->export)();
    $this->fake->advance(600);
    $this->services['clients']->forConnection($this->connection)->get('/settings/taxes');
    $used = (int) DB::table('azoho_rate_windows')->where('window_kind', 'd')->value('used');
    DB::table('azoho_rate_windows')->where('window_kind', 'd')->update(['used' => 1350]);
    $this->fake->clearJournal();

    expect($used)->toBeGreaterThan(0)
        ->and(($this->poll)()['stopped'])->toBe('budget')
        ->and($this->fake->calls())->toBe([]);
});

it('stops after one page when Zoho ignores the filter', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    azohoManyInvoices($this, $id);
    $this->http->globalRequestMiddleware(fn ($request) => $request->withUri($request->getUri()->withQuery(preg_replace('/last_modified_time=[^&]*&?/', '', $request->getUri()->getQuery()))));
    ($this->edit)('91', ['last_modified_time' => '2020-01-01T00:00:00+0000', 'created_time' => '2026-12-10T10:08:00+0000']);

    expect(($this->poll)())->toMatchArray(['pages' => 0, 'stopped' => 'filter_ignored'])
        ->and(($this->lists)())->toHaveCount(1)
        ->and(($this->cursor)())->toBe([]);
});

/** @return array{0: DatabaseTaskQueue, 1: Closure(): object, 2: Closure(string): int} the queue, the worker and the command */
function azohoPollJobs(object $test): array
{
    $poller = azohoPoller($test->services, $test->shop);
    $registry = new JobHandlerRegistry();
    $registry->register(StatusJob::TYPE, new StatusJob($test->services['connections'], $poller, $test->services['clients']));
    $jobs = new DatabaseTaskQueue($registry);
    $test->app->instance(StatusPoller::class, $poller);
    $test->app->instance(TaskQueue::class, $jobs);
    $command = function (string $connection = '') use ($test): int {
        $command = new PollCommand();
        $command->setLaravel($test->app);
        $command->setInput(new ArrayInput($connection === '' ? [] : ['connection' => $connection], $command->getDefinition()));
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));

        return $test->app->call([$command, 'handle']);
    };

    return [$jobs, fn () => (new JobWorker($registry, new Heartbeat()))->run(10), $command];
}

it('queues one check for each exporting connection with invoices', function () {
    [, $work, $command] = azohoPollJobs($this);
    $count = fn () => DB::table(JobTable::TABLE)->where('job_type', StatusJob::TYPE)->count();

    expect([$command(), $count()])->toBe([0, 0]);

    ($this->export)();
    $this->fake->advance(600);
    $command();
    $command($this->connection->accountKey());
    expect($count())->toBe(1)->and($command('nobody'))->toBe(1);

    $work();
    expect(StatusJob::last($this->app->make(TaskQueue::class), $this->connection->id()))->toMatchObject(['state' => JobStatus::SUCCEEDED])
        ->and(StatusJob::last($this->app->make(TaskQueue::class), $this->connection->id())->result['pages'])->toBe(1);
    $command();
    expect($count())->toBe(2);
});

it('does not repeat a check that fails for good at every tick', function (Closure $break, int $lists) {
    [$jobs, $work, $command] = azohoPollJobs($this);
    $id = ($this->export)();
    $this->fake->advance(600);
    $break->call($this, $id);
    $this->fake->clearJournal();
    $tick = function (int $minutes, string $connection = '') use ($work, $command): int {
        $this->fake->advance($minutes * 60);
        Carbon::setTestNow(Carbon::instance($this->fake->now()));
        $command($connection);
        $work();

        return DB::table(JobTable::TABLE)->count();
    };

    expect([$tick(0), $tick(15), $tick(15)])->toBe([1, 1, 1])
        ->and(StatusJob::last($jobs, $this->connection->id())->state)->toBe(JobStatus::DEAD)
        ->and(($this->lists)())->toHaveCount($lists)
        ->and($tick(15, $this->connection->accountKey()))->toBe(2)
        ->and([$tick(15), $tick(360)])->toBe([2, 3]);
})->with([
    'the filter is ignored' => [function (string $id) {
        ($this->edit)($id, ['last_modified_time' => '2020-01-01T00:00:00+0000']);
        $this->http->globalRequestMiddleware(fn ($request) => $request->withUri($request->getUri()->withQuery(preg_replace('/last_modified_time=[^&]*&?/', '', $request->getUri()->getQuery()))));
    }, 1],
    'the sign-in was revoked' => [function () {
        $this->fake->inject(Fault::invalidJson(401), 'GET', AZOHO_INVOICES, 100);
    }, 2],
]);

it('waits for the end of a rate limit without spending an attempt or piling up checks', function () {
    [$jobs, $work, $command] = azohoPollJobs($this);
    ($this->export)();
    $this->fake->advance(600);
    Carbon::setTestNow(Carbon::instance($this->fake->now()));
    $this->fake->inject(Fault::rateLimited(120), 'GET', AZOHO_INVOICES);
    $command();
    $work();
    $command();
    $job = StatusJob::last($jobs, $this->connection->id());

    expect([$job->state, $job->attempts, $job->pending])->toBe([JobStatus::RETRY, 0, false])
        ->and($job->availableAt->toDateTimeString())->toBe('2026-12-10 10:12:00')
        ->and(DB::table(JobTable::TABLE)->count())->toBe(1);

    $this->fake->advance(130);
    Carbon::setTestNow(Carbon::instance($this->fake->now()));
    $work();
    expect(StatusJob::last($jobs, $this->connection->id())->state)->toBe(JobStatus::SUCCEEDED);
});

it('tells the last of two checks of one second, and lets an index carry the order', function () {
    $row = ['job_type' => StatusJob::TYPE, 'deduplication_key' => $this->connection->id(), 'created_at' => '2026-12-10 11:00:00', 'updated_at' => '2026-12-10 11:00:00'];
    DB::table(JobTable::TABLE)->insert([$row + ['id' => 'z', 'status' => JobStatus::DEAD], ['updated_at' => '2026-12-10 11:00:01'] + $row + ['id' => 'a', 'status' => JobStatus::SUCCEEDED]]);
    DB::connection()->flushQueryLog();
    DB::connection()->enableQueryLog();

    expect(MetadataJob::lastRow(StatusJob::TYPE, $this->connection->id())->id)->toBe('a')
        ->and(DB::connection()->getQueryLog()[0]['query'])->toEndWith('order by "created_at" desc limit 10')
        ->and(MetadataJob::lastRow(MetadataJob::TYPE, $this->connection->id()))->toBeNull();
});
