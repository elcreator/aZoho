<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aZoho\Console\CreditNotesScanCommand;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Refunds\CreditNoteDiscovery;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, $this->http = azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->package = ['refund' => ['export' => 'accountant']];
    azohoDelivery($this->services, $this->shop, $this->package)->payment($this->connection->id(), azohoCapture());
    $invoice = $this->fake->record('invoices', (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id'));
    $this->customer = (string) $invoice['customer_id'];
    // Credit notes of 2025, long before the first list of the status check.
    $this->old = function (int $from, int $to, ?string $customer = null): void {
        $notes = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'];

        for ($i = $from; $i <= $to; $i++) {
            $at = gmdate('Y-m-d\TH:i:sO', strtotime('2025-01-01T00:00:00Z') + $i * 3600);
            $notes[(string) (8000000000000 + $i)] = ['creditnote_id' => (string) (8000000000000 + $i), 'creditnote_number' => "OLD-{$i}", 'customer_id' => $customer ?? $this->customer, 'reference_number' => '',
                'status' => 'closed', 'currency_code' => 'EUR', 'total' => 5.0 + $i, 'balance' => 0.0, 'date' => substr($at, 0, 10), 'created_time' => $at, 'last_modified_time' => $at,
                'line_items' => [], 'taxes' => []];
        }
    };
    $this->discovery = function (): CreditNoteDiscovery {
        ['refunds' => $refunds, 'accountant' => $accountant, 'exporter' => $exporter] = azohoRefunds($this->services, $this->shop, $this->package);

        return new CreditNoteDiscovery($refunds, $accountant, $exporter, $this->services['clients'], new ExternalReferenceRepository(), new CheckpointRepository(), new Reviews($this->services['clients']->clock()));
    };
    $this->scan = fn (bool $apply = true, int $pages = 10): array => ($this->discovery)()->scan(azohoConnections()->get($this->connection->id()), $apply, $pages);
    $this->states = fn (): array => DB::table('azoho_credit_notes')->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state')->map(fn ($n) => (int) $n)->all();
    $this->pages = fn (): array => array_values(array_map(fn ($call) => (int) $call->query['page'], array_filter($this->fake->calls('GET'), fn ($call) => $call->path === '/books/v3/creditnotes' && isset($call->query['sort_order']))));
});

it('reads from the oldest, stops after its pages and goes on there, also past a credit note added meanwhile, and starts again once done', function () {
    ($this->old)(1, 450);
    $first = ($this->scan)(true, 1);

    expect($first)->toMatchArray(['done' => false, 'stopped' => 'pages', 'page' => 2, 'seen' => 200, 'stored' => 200])
        ->and(substr($first['created'], 0, 10))->toBe('2025-01-09')
        ->and(DB::table('azoho_credit_notes')->orderBy('id')->value('number'))->toBe('OLD-1');

    ($this->old)(451, 452);
    $rest = ($this->scan)();

    expect($rest)->toMatchArray(['done' => true, 'stopped' => null, 'seen' => 452, 'stored' => 452, 'pages' => 2])
        ->and(($this->states)())->toBe([CreditNoteDiscovery::OLDER => 452])
        ->and(($this->pages)())->toBe([1, 2, 3]);

    // Again: from the first page, and nothing twice.
    expect(($this->scan)())->toMatchArray(['done' => true, 'seen' => 452, 'stored' => 0, 'pages' => 3])
        ->and(($this->states)())->toBe([CreditNoteDiscovery::OLDER => 452])
        ->and(count($this->fake->calls('POST')))->toBe(count(array_filter($this->fake->calls('POST'), fn ($call) => !str_contains($call->path, 'creditnotes'))));
});

it('keeps its place at a rate limit and when Zoho fails', function (Fault $fault, bool $throws) {
    ($this->old)(1, 450);
    ($this->scan)(true, 1);
    $this->fake->inject($fault, 'GET', '/books/v3/creditnotes', 5);

    if ($throws) {
        expect(fn () => ($this->scan)())->toThrow(\Elcreator\aZoho\Exceptions\TransientException::class);
    } else {
        expect(($this->scan)())->toMatchArray(['done' => false, 'stopped' => 'rate_limit', 'page' => 2, 'seen' => 200]);
    }

    expect(($this->states)())->toBe([CreditNoteDiscovery::OLDER => 200]);

    $this->fake->clearFaults();
    $this->fake->advance(7200);

    expect(($this->scan)())->toMatchArray(['done' => true, 'seen' => 450, 'stored' => 450, 'pages' => 2]);
})->with(['rate limit' => [fn () => Fault::rateLimited(60), false], 'outage' => [fn () => Fault::serverError(503), true]]);

it('stops when another run goes on at the same time, and loses nothing', function () {
    ($this->old)(1, 450);
    $other = false;
    $this->http->globalRequestMiddleware(function ($request) use (&$other) {
        if (!$other && str_contains($request->getUri()->getQuery(), 'sort_order=A')) {
            $other = true;
            ($this->scan)(true, 1);
        }

        return $request;
    });

    expect(($this->scan)())->toMatchArray(['done' => false, 'stopped' => 'other_run', 'page' => 2])
        ->and(($this->scan)())->toMatchArray(['done' => true, 'seen' => 450])
        ->and(($this->states)())->toBe([CreditNoteDiscovery::OLDER => 450]);
});

it('writes neither rows nor its place in a dry run', function () {
    ($this->old)(1, 250);
    $checkpoints = DB::table('afina_checkpoints')->get()->all();

    expect(($this->scan)(false))->toMatchArray(['done' => true, 'seen' => 250, 'stored' => 250])
        ->and(DB::table('azoho_credit_notes')->count())->toBe(0)
        ->and(DB::table('afina_checkpoints')->get()->all())->toEqual($checkpoints);
});

it('stores only what may concern the shop, leaves known rows alone, and lets newer ones be read first', function () {
    ($this->old)(1, 7);
    ($this->old)(8, 9, '9999999999999');
    ($this->scan)();

    expect(($this->states)())->toBe([CreditNoteDiscovery::OLDER => 7]);

    // Four that changed now: read before the older ones, which get what is left of the five.
    foreach (range(101, 104) as $i) {
        DB::table('azoho_credit_notes')->insert(['connection_id' => $this->connection->id(), 'environment' => 'live', 'creditnote_id' => (string) (8000000000000 + $i), 'status' => 'closed', 'state' => 'due',
            'zoho_modified_at' => gmdate('Y-m-d H:i:s', strtotime('2025-01-01T00:00:00Z') + $i * 3600),
            'created_at' => '2026-12-10 12:00:00', 'updated_at' => '2026-12-10 12:00:00']);
    }
    ($this->old)(101, 104);
    $poll = function (): void {
        $this->fake->advance(120);
        azohoPoller($this->services, $this->shop, $this->package)->poll(azohoConnections()->get($this->connection->id()));
    };
    $poll();

    expect(($this->states)())->toBe([CreditNoteDiscovery::OLDER => 6, CreditNoteDiscovery::READ => 5]);

    $poll();
    $poll();

    expect(($this->states)())->toBe([CreditNoteDiscovery::READ => 11])
        ->and(DB::table(Reviews::TABLE)->where(['code' => Reviews::CREDIT_NOTE_UNMATCHED, 'status' => 'open'])->count())->toBe(11);

    ($this->scan)();

    expect(($this->states)())->toBe([CreditNoteDiscovery::READ => 11]);
});

it('says in the command how far it is, and refuses while refunds are off', function () {
    ($this->old)(1, 250);
    $run = function (array $input): array {
        $command = new CreditNotesScanCommand();
        $args = new ArrayInput(['connection' => $this->connection->id()] + $input, $command->getDefinition());
        $command->setInput($args);
        $command->setOutput(new OutputStyle($args, $output = new BufferedOutput()));

        return [$command->handle($this->services['connections'], ($this->discovery)()), $output->fetch()];
    };

    expect($run(['--pages' => '1'])[1])->toContain('200 credit notes looked at')->toContain('nothing was written')
        ->and($run(['--pages' => '1', '--apply' => true])[1])->toContain('made up to 2025-01-09')->toContain('200 stored.')->toContain('Stopped before page 2')->toContain('200 older credit notes wait')
        ->and($run(['--apply' => true])[1])->toContain('250 credit notes looked at')->toContain('reached the end');

    $this->package = ['refund' => ['export' => 'off']];

    expect($run(['--apply' => true]))->toMatchArray([0 => 1]);
});
