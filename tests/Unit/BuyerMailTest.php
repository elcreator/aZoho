<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aZoho\Invoices\InvoiceMails;
use Elcreator\aZoho\Invoices\InvoiceTrigger;
use Elcreator\aZoho\Invoices\ZohoMailSender;
use Elcreator\aZoho\Jobs\InvoicePdfJob;
use Elcreator\aZoho\Manager\LogPanel;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Support\Facades\DB;

/*
 * MAIL4: with aFina's ledger of e-mails aFina decides, an e-mail never finalizes an invoice, and Zoho sends only what was claimed, once.
 */

const AZOHO_MAIL = '/books/v3/invoices/*/email';
const AZOHO_BUYER = 'jana@example.test';

beforeEach(function () {
    if (!class_exists(BuyerMails::class)) {
        $this->markTestSkipped('This aFina has no ledger of e-mails to buyers.');
    }

    $this->app = azohoBoot();
    Carbon::setTestNow('2026-12-10T10:00:00Z');
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake)) + ['disk' => sys_get_temp_dir() . '/azoho-mail-' . bin2hex(random_bytes(6))];
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->ledger = fn (array $senders = ['invoice' => 'service']) => $this->mail = azohoMailLedger($this->services, $this->shop, $senders);
    // A status that no payment follows, unless a test says so.
    $this->package = ['payments' => ['export' => false]];
    $this->export = fn (string $trigger = InvoiceTrigger::ON_ORDER, $cause = null): array => azohoInvoices($this->services, $this->shop, $this->package)['exporter']
        ->export($this->shop->orders['813'], $this->connection, $trigger, null, $cause);
    $this->travel = function (int $seconds): void {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
        $this->fake->freeze(Carbon::now()->toImmutable());
    };
    $this->poll = fn (): array => azohoPoller($this->services, $this->shop, $this->package)->poll(azohoConnections()->get($this->connection->id()));
    $this->mails = fn (): array => array_map(fn ($call) => $call->body['to_mail_ids'], array_values($this->fake->writes(AZOHO_MAIL)));
    $this->row = fn (): ?object => DB::table('afina_buyer_mails')->orderByDesc('id')->first();
    $this->id = fn (): string => (string) DB::table('azoho_documents')->value('zoho_id');
    // What somebody does in Zoho itself.
    $this->edit = function (array $values): void {
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $invoices[($this->id)()] = $values + ['last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')] + $invoices[($this->id)()];
    };
    $this->remote = fn (): array => $this->fake->record('invoices', ($this->id)());
    $this->pdfs = fn (): int => count(array_filter($this->fake->calls('GET'), static fn ($call) => ($call->query['accept'] ?? null) === 'pdf'));
    $this->work = function (): void {
        $registry = new JobHandlerRegistry();
        $registry->register(InvoicePdfJob::TYPE, InvoicePdfJob::class);
        (new JobWorker($registry, new Heartbeat()))->run(10);
    };
    $this->files = fn (): array => (new DocumentQueries())->forOrder('813', 'live', 'scommerce', 'order')[0]->files;
});

afterEach(function () {
    Carbon::setTestNow();
    isset($this->services['disk']) && is_dir($this->services['disk']) && (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->services['disk']);
});

it('marks the invoice as sent and has Zoho email it once, whatever runs again', function () {
    ($this->ledger)();
    ($this->export)();
    expect(($this->mails)())->toBe([])->and(($this->remote)()['status'])->toBe('sent');

    ($this->mail->run)();
    ($this->export)();
    ($this->poll)();
    ($this->mail->run)();

    expect(($this->mails)())->toBe([[AZOHO_BUYER]])
        ->and(($this->row)())->toMatchObject(['status' => 'sent', 'provider' => 'zoho', 'day_zone' => $this->connection->config()['organization']['time_zone']])
        ->and($this->fake->writes('/books/v3/invoices/*/status/sent'))->toHaveCount(1);
});

it('e-mails nothing while aFina has it off, whatever invoice.send_email says, nor when it is turned on later', function () {
    $this->package['invoice'] = ['send_email' => true];
    ($this->ledger)([]);
    ($this->export)();
    ($this->ledger)();
    ($this->export)();
    ($this->mail->run)();

    expect(($this->mails)())->toBe([])->and(($this->row)()->reason)->toBe('off')->and(($this->remote)()['status'])->toBe('sent');
});

it('never finalizes a draft by an e-mail, and e-mails it once a person finalized it in Zoho', function (string $status) {
    $this->package['invoice'] = ['mark_sent' => false, 'send_email' => true];
    ($this->ledger)();
    ($this->export)();
    ($this->mail->run)();
    expect(($this->remote)()['status'])->toBe('draft')->and(($this->mails)())->toBe([])->and(($this->row)())->toBeNull();

    ($this->travel)(3600);
    ($this->edit)(['status' => $status]);
    ($this->poll)();
    ($this->mail->run)();

    expect(($this->mails)())->toBe([[AZOHO_BUYER]])->and(($this->row)()->status)->toBe('sent');
})->with(['sent', 'overdue']);

it('tells of an invoice a person finalized that an export finds', function () {
    $this->package['invoice'] = ['mark_sent' => false];
    ($this->ledger)();
    ($this->export)();
    ($this->edit)(['status' => 'sent']);
    $this->shop->orders['813'] = azohoSimpleOrder(['reference' => 'DEMO-813-B']);
    ($this->export)();

    expect(($this->row)()?->status)->toBe('waiting');
});

it('tells of an invoice behind many newer ones it cannot tell of', function () {
    $this->package['invoice'] = ['mark_sent' => false];
    ($this->ledger)();
    ($this->export)();
    ($this->travel)(3600);
    ($this->edit)(['status' => 'sent']);
    $this->shop->orders['900'] = azohoSimpleOrder(['localId' => '900', 'status' => 9]);
    $row = (array) DB::table('azoho_documents')->first();

    for ($i = 1; $i <= 120; $i++) {
        DB::table('azoho_documents')->insert(['id' => $row['id'] + $i, 'zoho_id' => 'other-' . $i, 'local_id' => '900', 'status' => 'sent', 'updated_at' => date('Y-m-d H:i:s', strtotime($row['updated_at']) + 1800)] + $row);
    }

    ($this->poll)();

    expect(($this->row)()?->status)->toBe('waiting');
});

it('tells of nothing while an approval in Zoho is open', function () {
    $this->package['invoice'] = ['mark_sent' => false];
    ($this->ledger)();
    ($this->export)();
    ($this->travel)(3600);
    ($this->edit)(['status' => 'pending_approval']);
    ($this->poll)();

    expect(($this->row)())->toBeNull();
});

it('refuses to email a draft, a void or a deleted invoice without a request', function (?string $status, string $row, string $code) {
    ($this->ledger)();
    ($this->export)();

    if ($status === null) {
        unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][($this->id)()]);
    } else {
        ($this->edit)(['status' => $status]);
    }

    ($this->mail->run)();

    expect(($this->mails)())->toBe([])->and(($this->row)())->toMatchObject(['status' => $row, 'error_code' => $code]);
})->with([
    'draft' => ['draft', 'waiting', 'EMAIL_INVOICE_NOT_FINAL'],
    'in approval' => ['approved', 'waiting', 'EMAIL_INVOICE_NOT_FINAL'],
    'void' => ['void', 'failed', 'EMAIL_INVOICE_VOID_OR_DELETED'],
    'deleted' => [null, 'failed', 'EMAIL_INVOICE_VOID_OR_DELETED'],
]);

it('does not email the invoice of another customer', function () {
    ($this->ledger)();
    ($this->export)();
    ($this->edit)(['customer_id' => '4600000099999']);
    ($this->mail->run)();

    expect(($this->mails)())->toBe([])->and(($this->row)())->toMatchObject(['status' => 'waiting', 'error_code' => ZohoMailSender::OTHER_CUSTOMER]);
});

it('does not repeat an e-mail a person sent from Zoho', function () {
    $this->package['invoice'] = ['mark_sent' => false];
    ($this->ledger)();
    ($this->export)();
    ($this->travel)(3600);
    ($this->edit)(['status' => 'sent', 'is_emailed' => true]);
    ($this->poll)();
    ($this->mail->run)();
    expect(($this->mails)())->toBe([])->and(($this->row)())->toMatchObject(InvoiceMails::knowsSentElsewhere()
        ? ['status' => 'skipped', 'reason' => 'sent_elsewhere', 'error_code' => null] : ['status' => 'failed', 'error_code' => ZohoMailSender::SENT_IN_ZOHO]);

    $this->mail->ledger->resend(($this->row)()->uuid, 'manager:1');
    ($this->mail->run)();
    expect(($this->mails)())->toBe([[AZOHO_BUYER]]);
});

it('e-mails an invoice it marked as sent itself, should Zoho show that as e-mailed', function (string $sender, string $state) {
    $this->fake->markingSetsEmailed = true;
    ($this->ledger)(['invoice' => $sender]);
    ($this->export)();
    expect(DB::table('afina_operations')->where('target', 'invoice.mark_sent')->update(['state' => $state]))->toBe(1)
        ->and(($this->remote)()['is_emailed'])->toBeTrue();
    ($this->travel)(3600);
    ($this->edit)([]);
    ($this->poll)();
    ($this->work)();
    ($this->mail->run)();

    expect(($this->row)()->status)->toBe('sent')->and(count(($this->mails)()) + count($this->mail->transport->sent))->toBe(1);
})->with(['service', 'afina'])->with(['succeeded', 'unknown']);

it('does not count an invoice a person e-mailed as one it marked as sent, when it finds that while marking it', function () {
    $this->package['invoice'] = ['mark_sent' => false];
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    ($this->edit)(['status' => 'sent', 'is_emailed' => true]);
    $this->package['invoice'] = ['mark_sent' => true];
    ($this->export)();

    expect(DB::table('afina_operations')->where('target', 'invoice.mark_sent')->count())->toBe(0)->and(($this->row)()->status)->toBe('waiting');
});

it('sends nothing for an order that was cancelled while the e-mail waited', function () {
    ($this->ledger)();
    ($this->export)();
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
    ($this->mail->run)();
    expect(($this->mails)())->toBe([])->and(($this->row)())->toMatchObject(['status' => 'waiting'] + (InvoiceMails::knowsSentElsewhere()
        // That aFina does not even ask Zoho.
        ? ['reason' => 'order_cancelled'] : ['error_code' => ZohoMailSender::ORDER_CANCELLED]));

    // The cancellation voids the invoice.
    ($this->travel)(60);
    ($this->edit)(['status' => 'void']);
    ($this->poll)();
    ($this->travel)(3600);
    ($this->mail->run)();
    expect(($this->mails)())->toBe([])->and(($this->row)()->reason)->toBe('document_gone');
});

it('sends one request when a second worker comes, and none after a process that ended with the claim', function () {
    ($this->ledger)();
    ($this->export)();
    $claim = $this->mail->ledger->claim(($this->row)()->uuid, 'zoho', $this->shop->orders['813']);
    ($this->mail->run)();
    ($this->export)();
    ($this->travel)(BuyerMails::LEASE_SECONDS + 1);
    ($this->mail->run)();
    ($this->poll)();

    expect($claim)->not->toBeNull()->and(($this->mails)())->toBe([])->and(($this->row)()->status)->toBe('unconfirmed');
});

it('does not send again after a lost answer, and does when a person asks', function (Fault $fault) {
    ($this->ledger)();
    ($this->export)();
    $this->fake->inject($fault, 'POST', AZOHO_MAIL);
    ($this->mail->run)();
    $tried = count($this->fake->calls('POST', AZOHO_MAIL));
    $first = ($this->row)();
    ($this->travel)(4000);
    ($this->export)();
    ($this->mail->run)();

    expect([$first->status, $first->error_code])->toBe(['unconfirmed', ZohoMailSender::NO_ANSWER])
        ->and($tried)->toBe(1)->and($this->fake->calls('POST', AZOHO_MAIL))->toHaveCount(1);

    $this->fake->clearFaults();
    $this->mail->ledger->resend($first->uuid, 'manager:1');
    ($this->mail->run)();
    ($this->mail->run)();

    expect($this->fake->calls('POST', AZOHO_MAIL))->toHaveCount(2)
        ->and(($this->row)())->toMatchObject(['status' => 'sent', 'resend_of' => $first->uuid])
        ->and(DB::table('afina_operations')->where('target', 'invoice.email')->pluck('state')->all())->toEqualCanonicalizing(['unknown', 'succeeded']);
})->with(['not applied' => [fn () => Fault::timeout()], 'applied' => [fn () => Fault::timeoutAfterWrite()], '5xx' => [fn () => Fault::serverError()]]);

it('never replays the claim of an e-mail whose request is on record', function () {
    ($this->ledger)();
    ($this->export)();
    $claim = $this->mail->ledger->claim(($this->row)()->uuid, 'zoho', $this->shop->orders['813']);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', AZOHO_MAIL);
    $sender = $this->mail->senders->get('zoho');
    $first = $sender->send($claim, $this->shop->orders['813']);
    ($this->edit)(['is_emailed' => false]);
    $second = $sender->send($claim, $this->shop->orders['813']);

    expect([$first->status, $second->status])->toBe(['unconfirmed', 'unconfirmed'])->and($this->fake->calls('POST', AZOHO_MAIL))->toHaveCount(1);
});

it('tries again after a limit and stops at a refusal, and keeps the address out of every record', function () {
    ($this->ledger)();
    ($this->export)();
    $this->fake->inject(Fault::rateLimited(), 'POST', AZOHO_MAIL);
    ($this->mail->run)();
    expect(($this->row)()->status)->toBe('waiting');

    // Zoho may repeat the address it refuses.
    $this->fake->clearFaults();
    ($this->travel)(3600);
    $refusing = new Illuminate\Http\Client\Factory();
    $refusing->fake(fn ($request) => str_contains($request->url(), '/email')
        ? Illuminate\Http\Client\Factory::response(['code' => 99999, 'message' => 'Cannot send to ' . AZOHO_BUYER], 400)
        : (function () use ($request) {
            $answer = $this->fake->handle($request->method(), $request->url(), $request->headers(), $request->body());

            return Illuminate\Http\Client\Factory::response($answer->body, $answer->status, $answer->headers);
        })());
    $services = azohoServices($this->fake, $refusing);
    $sender = new ZohoMailSender($services['connections'], azohoInvoices($services, $this->shop, $this->package)['exporter'], $services['clients'], new DocumentQueries(),
        new Elcreator\aZoho\Operations\ZohoOperations(new Elcreator\aFina\Operations\DatabaseOperationRunner()));
    $claim = $this->mail->ledger->claim(($this->row)()->uuid, 'zoho', $this->shop->orders['813']);
    $outcome = $sender->send($claim, $this->shop->orders['813']);

    expect([$outcome->status, $outcome->code, $outcome->retry])->toBe(['failed', 'EMAIL_ZOHO_REFUSED_99999', false])
        ->and(json_encode([$this->services['logger']->records, $services['logger']->records, DB::table('afina_operations')->get(), DB::table('afina_jobs')->get(), DB::table('afina_buyer_mails')->get()]))
        ->not->toContain(AZOHO_BUYER)
        ->and(DB::table('afina_operations')->where('target', 'invoice.email')->value('last_error'))->toContain('99999');
});

it('answers for invoices only, and from what is stored', function () {
    ($this->ledger)();
    $this->fake->clearJournal();
    $sender = $this->mail->senders->get('zoho');
    $problem = fn (string $purpose, ?string $id = null, string $environment = 'live') => $sender->problem($environment, $id ?? $this->connection->id(), $purpose);

    expect([$problem('invoice'), $problem('correction'), $problem('proforma'), $problem('payment_thanks')])->toBe([null, 'NOT_SUPPORTED', 'NOT_SUPPORTED', 'NOT_SUPPORTED'])
        ->and([$problem('invoice', 'none'), $problem('invoice', null, 'test'), $problem('invoice', azohoPendingConnection('other')->id())])
        ->toBe([ZohoMailSender::NO_CONNECTION, ZohoMailSender::NO_CONNECTION, ZohoMailSender::NO_ORGANIZATION])
        ->and($this->fake->calls())->toBe([]);
});

it('waits with the e-mail for the payment that caused the invoice', function (bool $paid) {
    $this->package = [];
    ($this->ledger)();
    $event = azohoCapture();
    ($this->export)(InvoiceTrigger::ON_PAYMENT, $event);
    ($this->mail->run)();
    expect(($this->mails)())->toBe([])->and(($this->row)()->reason)->toBe('awaits_payment');

    if ($paid) {
        ($this->edit)(['status' => 'paid', 'balance' => 0.0]);
        azohoInvoices($this->services, $this->shop, $this->package)['exporter']->refresh($this->connection, ($this->id)());
    } else {
        ($this->travel)(BuyerMails::PAID_WAIT_SECONDS + 1);
    }

    ($this->mail->run)();
    expect(($this->mails)())->toHaveCount(1)->and(($this->row)()->paid_ts !== null)->toBe($paid);
})->with(['paid' => [true], 'not paid within the hour' => [false]]);

it('tells of the draft a payment opens, whose own setting leaves it a draft', function () {
    $this->package = ['invoice' => ['mark_sent' => false]];
    ($this->ledger)();
    ($this->export)();
    azohoInvoices($this->services, $this->shop, $this->package)['exporter']->openForPayment($this->shop->orders['813'], $this->connection);

    expect(($this->remote)()['status'])->toBe('sent')->and(($this->row)())->toMatchObject(['status' => 'waiting', 'reason' => 'awaits_payment']);
});

it('e-mails nothing about a payment of long ago', function () {
    ($this->ledger)();
    ($this->export)(InvoiceTrigger::ON_PAYMENT, azohoCapture(['813'], ['captured_at' => '2026-11-30T09:00:00.000Z']));

    expect(($this->row)()->reason)->toBe('history');
});

it('makes up for a run that ended before aFina was told, or while the migrations of aFina had not run', function (bool $migrated) {
    if ($migrated) {
        ($this->export)();
        ($this->ledger)();
    } else {
        ($this->ledger)();
        Illuminate\Support\Facades\Schema::table(BuyerMails::TABLE, fn ($table) => $table->renameColumn(BuyerMails::LAST_COLUMN, 'later'));
        ($this->export)();
        Illuminate\Support\Facades\Schema::table(BuyerMails::TABLE, fn ($table) => $table->renameColumn('later', BuyerMails::LAST_COLUMN));
    }

    expect(($this->row)())->toBeNull()->and(($this->remote)()['status'])->toBe('sent');
    ($this->travel)(900);
    ($this->poll)();
    expect(($this->row)()?->status)->toBe('waiting');

    // Told already, so the order is not read again.
    $reads = $this->shop->reads;
    ($this->travel)(900);
    ($this->poll)();
    expect($this->shop->reads)->toBe($reads);
})->with(['ended' => [true], 'not migrated' => [false]]);

it('tells aFina outside every database transaction', function (string $path) {
    $this->package = ['invoice' => ['mark_sent' => false]];
    ($this->ledger)();
    ($this->export)();
    $levels = [];
    $this->app->bind('azoho.test.mails', function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return $this->mail;
    });
    $exporter = fn () => azohoInvoices($this->services, $this->shop, $this->package)['exporter'];
    $path === 'open' || ($this->edit)(['status' => 'sent']);
    // An unchanged order whose invoice is a draft as far as aZoho knows is not read from Zoho; the poll finds that one.
    $path === 'export' && $this->shop->orders['813'] = azohoSimpleOrder(['reference' => 'DEMO-813-B']);
    ($this->travel)(3600);
    match ($path) {
        'export' => ($this->export)(),
        'open' => $exporter()->openForPayment($this->shop->orders['813'], $this->connection),
        'refresh' => $exporter()->refresh($this->connection, ($this->id)()),
        'poll' => ($this->poll)(),
    };

    expect(array_values(array_unique($levels)))->toBe([0])->and(($this->row)()?->status)->toBe('waiting');
})->with(['export', 'open', 'refresh', 'poll']);

it('shows the e-mail among the writes of its order in the Sync log', function () {
    ($this->ledger)();
    ($this->export)();
    ($this->mail->run)();
    $html = (new LogPanel())->render([$this->connection], ['q' => '813'], new Elcreator\aFina\Manager\Ui(null, '/manager/', 'csrf', 'zoho', ['q' => '813']));

    expect($html)->toContain('Email invoice</td>')->not->toContain(AZOHO_BUYER);
});

// ---- After an upgrade ---------------------------------------------------------------------

it('does not e-mail again what aZoho had Zoho e-mail before aFina decided', function (string $state) {
    $this->package['invoice'] = ['send_email' => true];
    ($this->export)();
    DB::table('afina_operations')->where('target', 'invoice.email')->update(['state' => $state]);
    expect(($this->mails)())->toHaveCount(1);

    ($this->ledger)();
    ($this->export)();
    ($this->poll)();
    ($this->mail->run)();

    expect(($this->mails)())->toHaveCount(1)->and(($this->row)()->reason)->toBe('history');
})->with(['done' => ['succeeded'], 'in doubt' => ['unknown'], 'running' => ['running']]);

it('ends an old e-mail in doubt by what Zoho shows, without sending it again', function (Fault $fault, bool $emailed) {
    $this->package['invoice'] = ['send_email' => true];
    $this->fake->inject($fault, 'POST', AZOHO_MAIL);
    azohoCatch(fn () => ($this->export)());
    $this->fake->clearFaults();
    ($this->ledger)();

    if (!$emailed) {
        // Zoho may still apply it, which a cancellation waits for too.
        $exporter = azohoInvoices($this->services, $this->shop, $this->package)['exporter'];
        expect(azohoCatch(fn () => ($this->export)()))->toBeInstanceOf(Elcreator\aZoho\Exceptions\InDoubtException::class)
            ->and($exporter->finalizing($this->shop->orders['813'], $this->connection))->toBeTrue();
        ($this->travel)(610);
    }

    ($this->export)();
    ($this->mail->run)();

    expect(($this->remote)()['status'])->toBe('sent')
        // Once by the old way, or once by aFina when that one never arrived.
        ->and($this->fake->calls('POST', AZOHO_MAIL))->toHaveCount($emailed ? 1 : 2)
        ->and(($this->row)())->toMatchObject($emailed ? ['status' => 'skipped', 'reason' => 'history'] : ['status' => 'sent'])
        ->and($this->fake->writes('/books/v3/invoices/*/status/sent'))->toHaveCount($emailed ? 0 : 1);
})->with(['applied' => [fn () => Fault::timeoutAfterWrite(), true], 'not applied' => [fn () => Fault::timeout(), false]]);

it('keeps a cancellation waiting for an old e-mail in doubt', function () {
    $this->package['invoice'] = ['send_email' => true];
    $this->fake->inject(Fault::timeout(), 'POST', AZOHO_MAIL);
    azohoCatch(fn () => ($this->export)());
    ($this->ledger)();
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
    $event = azohoOrderEvent();
    $outcome = azohoDelivery($this->services, $this->shop, $this->package)->order($this->connection->id(), $event);

    expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)->and($this->fake->writes('/books/v3/invoices/*/status/void'))->toBe([]);
});

// ---- The PDF of an e-mail that aFina sends -------------------------------------------------

it('fetches the PDF once for an e-mail of aFina and attaches it', function () {
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    ($this->export)();
    ($this->poll)();
    ($this->work)();
    ($this->mail->run)();
    ($this->export)();
    ($this->work)();

    expect(($this->mails)())->toBe([])
        ->and($this->mail->transport->sent)->toHaveCount(1)
        ->and($this->mail->transport->sent[0]->attachment)->toStartWith('%PDF-')
        ->and(($this->pdfs)())->toBe(1)
        ->and(array_map(fn ($file) => [$file->role, $file->mime, $file->name], ($this->files)()))->toBe([['visual', 'application/pdf', 'INV-000001.pdf']]);
});

it('fetches no PDF when aFina does not send', function (array $senders) {
    ($this->ledger)($senders);
    ($this->export)();
    ($this->work)();

    expect(DB::table(JobTable::TABLE)->where('job_type', InvoicePdfJob::TYPE)->count())->toBe(0)->and(($this->pdfs)())->toBe(0);
})->with(['off' => [[]], 'Zoho sends' => [['invoice' => 'service']]]);

it('fetches the PDF of an invoice issued on payment after the payment, or after the hour', function (bool $paid) {
    $this->package = [];
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)(InvoiceTrigger::ON_PAYMENT, azohoCapture());
    ($this->work)();
    expect(($this->pdfs)())->toBe(0);

    if ($paid) {
        ($this->edit)(['status' => 'paid', 'balance' => 0.0]);
        azohoInvoices($this->services, $this->shop, $this->package)['exporter']->refresh($this->connection, ($this->id)());
    } else {
        ($this->travel)(BuyerMails::PAID_WAIT_SECONDS + 1);
    }

    ($this->work)();
    ($this->mail->run)();

    expect(($this->pdfs)())->toBe(1)->and($this->mail->transport->sent[0]->attachment)->toContain('balance ' . ($paid ? '0' : '123'))->and($this->mail->transport->sent[0]->params['PAID'])->toBe($paid);
})->with(['paid' => [true], 'not paid' => [false]]);

it('tries the PDF again later and not with every run, and never fails the export', function (Fault $fault) {
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    $this->fake->inject($fault, 'GET', '/books/v3/invoices/' . ($this->id)());
    ($this->work)();
    expect(($this->files)())->toBe([]);
    $asked = count($this->fake->calls('GET', '/books/v3/invoices/' . ($this->id)()));

    expect(($this->export)()['status'])->toBe('sent');
    ($this->work)();
    expect($this->fake->calls('GET', '/books/v3/invoices/' . ($this->id)()))->toHaveCount($asked);

    ($this->travel)(1200);
    ($this->work)();
    expect(($this->files)())->toHaveCount(1);
})->with(['5xx' => [fn () => Fault::serverError()], 'limit' => [fn () => Fault::rateLimited()], 'no answer' => [fn () => Fault::timeout()], 'no PDF' => [fn () => Fault::invalidJson()]]);

it('attaches no invoice of another customer', function () {
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    ($this->edit)(['customer_id' => '4600000099999']);
    ($this->work)();

    expect(($this->pdfs)())->toBe(0)->and(($this->files)())->toBe([])
        ->and(DB::table(JobTable::TABLE)->where('job_type', InvoicePdfJob::TYPE)->value('status'))->toBe('retry');
});

it('stops asking for a PDF once aFina gave the e-mail up', function () {
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    ($this->travel)(BuyerMails::GIVE_UP_SECONDS + 1);
    ($this->work)();

    expect(($this->pdfs)())->toBe(0)->and(DB::table(JobTable::TABLE)->where('job_type', InvoicePdfJob::TYPE)->value('status'))->toBe('succeeded');
});

it('begins no second time for a PDF that is too large, nor after an erasure', function () {
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    DB::table(JobTable::TABLE)->where('job_type', InvoicePdfJob::TYPE)->update(['status' => 'dead', 'active_key' => null]);
    ($this->export)();
    ($this->work)();
    expect(($this->pdfs)())->toBe(0);

    DB::table(JobTable::TABLE)->delete();
    ($this->export)();
    DB::table('afina_documents')->update(['restricted_at' => '2026-12-10 10:00:00']);
    ($this->work)();
    expect(($this->pdfs)())->toBe(0);
});

// ---- With an aFina that knows an e-mail sent elsewhere, and asks for a missing PDF ----------

$knows = static fn (): bool => class_exists(BuyerMails::class) && InvoiceMails::knowsSentElsewhere();
$job = static fn (): Illuminate\Database\Query\Builder => DB::table(JobTable::TABLE)->where('job_type', InvoicePdfJob::TYPE);

it('has aFina send nothing about an invoice a person e-mailed from Zoho, and fetches its PDF when a person asks', function () {
    $this->package['invoice'] = ['mark_sent' => false];
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    ($this->travel)(3600);
    ($this->edit)(['status' => 'sent', 'is_emailed' => true]);
    ($this->poll)();
    ($this->work)();
    ($this->mail->run)();
    expect(($this->row)())->toMatchObject(['status' => 'skipped', 'reason' => 'sent_elsewhere'])->and(($this->pdfs)())->toBe(0);

    $this->mail->ledger->resend(($this->row)()->uuid, 'manager:1');
    ($this->mail->run)();
    ($this->work)();
    ($this->travel)(1200);
    ($this->poll)();
    ($this->mail->run)();
    expect($this->mail->transport->sent)->toHaveCount(1)->and($this->mail->transport->sent[0]->attachment)->toStartWith('%PDF-')->and(($this->pdfs)())->toBe(1);
})->skip(fn () => !$knows(), 'This aFina does not know an e-mail sent elsewhere.');

it('tells aFina of an invoice that a person e-mailed from Zoho after its PDF was fetched', function () {
    $this->package['invoice'] = ['mark_sent' => false];
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    ($this->travel)(3600);
    ($this->edit)(['status' => 'sent']);
    ($this->poll)();
    ($this->work)();
    expect(($this->row)()->status)->toBe('waiting')->and(($this->files)())->toHaveCount(1);

    ($this->travel)(600);
    ($this->edit)(['is_emailed' => true]);
    ($this->poll)();
    ($this->mail->run)();
    expect(($this->row)()->reason)->toBe('sent_elsewhere')->and($this->mail->transport->sent)->toBe([]);
})->skip(fn () => !$knows(), 'This aFina does not know an e-mail sent elsewhere.');

it('queues the PDF aFina asks for once, without a request to Zoho, also after a job that gave up', function () use ($job) {
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    $before = count($this->fake->calls());
    ($this->mail->run)();
    ($this->travel)(1200);
    ($this->mail->run)();
    expect($job()->count())->toBe(1)->and($job()->value('generation'))->toEqual(1)->and($this->fake->calls())->toHaveCount($before);

    // Not every 15 minutes, as most causes stay.
    $job()->update(['status' => 'dead', 'active_key' => null, 'updated_at' => Carbon::now()]);
    ($this->travel)(1200);
    ($this->mail->run)();
    expect($job()->count())->toBe(1);

    ($this->travel)(21600);
    ($this->mail->run)();
    ($this->travel)(1200);
    ($this->mail->run)();
    expect($job()->count())->toBe(2)->and($this->fake->calls())->toHaveCount($before);

    ($this->work)();
    ($this->travel)(1200);
    ($this->mail->run)();
    expect($this->mail->transport->sent)->toHaveCount(1);
})->skip(fn () => !$knows(), 'This aFina does not ask for a file.');

it('queues the PDF at once for an e-mail a person has sent again after its job gave up', function () use ($job) {
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    $job()->update(['status' => 'dead', 'active_key' => null]);
    DB::table('afina_buyer_mails')->update(['status' => 'failed', 'reason' => 'refused']);
    $this->mail->ledger->resend(($this->row)()->uuid, 'manager:1');
    ($this->mail->run)();

    expect($job()->count())->toBe(2)->and($job()->where('status', 'queued')->count())->toBe(1);
})->skip(fn () => !$knows(), 'This aFina does not ask for a file.');

it('queues no PDF for a file an erasure removed', function (string $table, array $values) use ($job) {
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    ($this->work)();
    $job()->delete();
    DB::table($table)->update($values);
    $mail = $this->mail->ledger->find(($this->row)()->uuid);
    $this->mail->senders->get('zoho')->provideFile($mail);

    expect($mail->status)->toBe('waiting')->and($job()->count())->toBe(0);
})->with([
    'document restricted' => ['afina_documents', ['restricted_at' => '2026-12-10 10:00:00']],
    'file removed' => ['afina_document_files', ['erased_at' => '2026-12-10 10:00:00']],
])->skip(fn () => !$knows(), 'This aFina does not ask for a file.');

it('goes on with the status check when the order of an invoice e-mailed in Zoho cannot be read', function () {
    $this->package['invoice'] = ['mark_sent' => false];
    ($this->ledger)(['invoice' => 'afina']);
    ($this->export)();
    ($this->travel)(3600);
    ($this->edit)(['status' => 'sent', 'is_emailed' => true]);
    $this->shop->onRead = static fn () => throw new RuntimeException('The shop does not answer.');
    $result = ($this->poll)();
    $this->shop->onRead = null;

    expect($result['stopped'])->toBeNull()->and($result['reread'])->toBe(1);
})->skip(fn () => !$knows(), 'This aFina does not know an e-mail sent elsewhere.');
