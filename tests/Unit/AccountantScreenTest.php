<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aZoho\Console\RefundReportCommand;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Delivery\WaitingDeliveries;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Http\Controllers\TabActionsController;
use Elcreator\aZoho\Manager\LogPanel;
use Elcreator\aZoho\Manager\OrdersPanel;
use Elcreator\aZoho\Manager\RefundsPanel;
use Elcreator\aZoho\Manager\TasksPanel;
use Elcreator\aZoho\Manager\ZohoTab;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Readiness\ReadinessChecker;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\RefundBacklog;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\SiteUrls;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Console\OutputStyle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->package = ['refund' => ['export' => 'accountant']];
    $this->shop = azohoShop([azohoSimpleOrder()]);
    // 7 manages the connections, 8 only looks, 9 is the accountant.
    Schema::create('user_attributes', function ($t) { $t->unsignedInteger('internalKey'); $t->unsignedInteger('role'); $t->unsignedInteger('blocked')->default(0); $t->string('fullname')->default(''); });
    Schema::create('role_permissions', function ($t) { $t->string('permission'); $t->unsignedInteger('role_id'); });
    DB::table('user_attributes')->insert([['internalKey' => 7, 'role' => 1, 'fullname' => 'Owner'], ['internalKey' => 8, 'role' => 2, 'fullname' => 'Clerk'], ['internalKey' => 9, 'role' => 3, 'fullname' => 'Accountant']]);
    DB::table('role_permissions')->insert([['role_id' => 1, 'permission' => Permissions::MANAGE], ['role_id' => 1, 'permission' => Permissions::VIEW], ['role_id' => 2, 'permission' => Permissions::VIEW],
        ['role_id' => 3, 'permission' => Permissions::VIEW], ['role_id' => 3, 'permission' => Permissions::CREDIT_NOTES]]);

    $wired = azohoRefunds($this->services, $this->shop, $this->package);
    ['refunds' => $this->refunds, 'accountant' => $this->accountant] = $wired;
    $this->app->instance(AccountantRefunds::class, $this->accountant);
    $this->delivery = fn () => azohoDelivery($this->services, $this->shop, $this->package, wired: $wired);
    ($this->delivery)()->payment($this->connection->id(), azohoCapture());
    ($this->delivery)()->refund($this->connection->id(), azohoRefund());
    $this->task = fn (): object => DB::table(AccountantRefunds::TABLE)->first();
    $this->fake->advance(3600);
    // The accountant's credit note in Zoho, of $refund.
    $this->credit = function (float $refund = 123.0): void {
        $books = $this->services['clients']->forConnection($this->connection);
        $invoice = $this->fake->record('invoices', ($this->task)()->invoice_id);
        $id = $books->post('/creditnotes', ['customer_id' => $invoice['customer_id'], 'date' => '2026-12-12', 'reference_number' => ($this->task)()->reference, 'is_inclusive_tax' => true,
            'line_items' => array_map(fn (array $l) => array_intersect_key($l, array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id'])), $invoice['line_items'])])->json('creditnote.creditnote_id');
        $books->post("/creditnotes/{$id}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => $refund]);
        $this->fake->advance(120);
        azohoPoller($this->services, $this->shop, $this->package)->poll(azohoConnections()->get($this->connection->id()));
    };
    $this->html = fn (array $filters, int $user = 9): string => (new ZohoTab($this->services['connections'], $this->app->make(ReadinessChecker::class), new ManagerAccess(fn () => $user),
        new DatabaseTaskQueue(new JobHandlerRegistry()), azohoPoller($this->services, $this->shop, $this->package),
        new OrdersPanel(new WaitingDeliveries(), new OrderSource($this->shop), azohoIssuers($this->services)->claims, $wired['ledger'], $this->accountant), new LogPanel(), new TasksPanel(),
        new RefundsPanel($this->accountant, $this->refunds)))->render($filters, new Ui(null, '/manager/modules/' . md5('aFina'), 'csrf-of-the-session', 'zoho', $filters));
    $this->backlog = fn (array $deliveries = []) => new RefundBacklog($this->refunds, $this->accountant, $this->delivery, fn () => $deliveries);
    $this->controller = fn (int $user) => new TabActionsController($this->services['connections'], new ManagerAccess(fn () => $user),
        new SiteUrls('https://shop.example.test/', 'https://shop.example.test/manager/', true), new DatabaseTaskQueue(new JobHandlerRegistry()));
    $this->post = fn (array $body = ['reason' => 'Checked against the bank statement']) => Request::create('/x', 'POST', $body, [], [], ['HTTP_ACCEPT' => 'application/json']);
});

it('lists the refunds left to the accountant and shows the reconciliation of one, with the approval only to the accountant', function () {
    ($this->credit)(100.0);
    $id = (string) ($this->task)()->id;
    $list = ($this->html)(['view' => ZohoTab::REFUNDS]);
    $report = ($this->html)(['view' => ZohoTab::REFUNDS, 'task' => $id]);

    expect($list)->toContain('Refunds left to the accountant')->toContain('differs')->toContain('123.00 EUR')->toContain('task=' . $id)
        ->toContain('refund-tasks/queue')
        ->and($report)->toContain('Reconciliation of the refund of order 813')->toContain('Left on the credit note')->toContain('23.00')
        ->toContain('refund-tasks/' . $id . '/approve')->toContain('CN-00001')
        ->toContain('aFina correction ledger')->toContain('reserved for the accountant')->toContain('when the task opened')
        ->and(($this->html)(['view' => ZohoTab::REFUNDS, 'task' => $id], 8))->toContain('Left on the credit note')->not->toContain('/approve')
        ->and(($this->html)(['view' => ZohoTab::REFUNDS], 7))->not->toContain('refund-tasks/queue');
});

it('shows on the reconciliation that the ledger refused to reserve the task\'s credit note, and why', function () {
    ($this->credit)(100.0);
    $id = (string) ($this->task)()->id;
    DB::table(AccountantRefunds::TABLE)->where('id', $id)->update(['ledger_state' => AccountantRefunds::LEDGER_REFUSED, 'correction_id' => null, 'ledger_refusal' => 'exceeds_correctable']);

    expect(($this->html)(['view' => ZohoTab::REFUNDS, 'task' => $id]))->toContain('refused (exceeds_correctable); the task stays open');
});

it('names the refund left to the accountant on the order in the Orders view', function () {
    expect(($this->html)(['view' => ZohoTab::ORDERS, 'q' => '813']))->toContain('Credit note for the accountant: 123.00 EUR, refunded on 2026-12-12.')->toContain('waits for the accountant');
});

it('lets only the accountant approve, with a reason, not a manager of the connections', function () {
    ($this->credit)();
    $task = (string) ($this->task)()->id;

    expect(($this->controller)(7)->approveRefund(($this->post)(), $task, $this->accountant)->getStatusCode())->toBe(403)
        ->and(($this->controller)(8)->approveRefund(($this->post)(), $task, $this->accountant)->getStatusCode())->toBe(403)
        ->and(($this->controller)(9)->approveRefund(($this->post)([]), $task, $this->accountant)->getStatusCode())->toBe(422);

    $answer = ($this->controller)(9)->approveRefund(($this->post)(), $task, $this->accountant);

    expect([$answer->getStatusCode(), json_decode($answer->getContent(), true)['status']])->toBe([200, AccountantRefunds::APPROVED])
        ->and(($this->task)())->toMatchObject(['approved_by' => 9, 'approved_by_name' => 'Accountant', 'approval_reason' => 'Checked against the bank statement'])
        ->and(($this->controller)(9)->approveRefund(($this->post)(), $task, $this->accountant)->getStatusCode())->toBe(409)
        ->and(($this->controller)(9)->approveRefund(($this->post)(), '999', $this->accountant)->getStatusCode())->toBe(404);
});

it('makes tasks of refunds skipped while refunds were off only when asked, once', function () {
    DB::table(AccountantRefunds::TABLE)->delete();
    $event = azohoRefund();
    $skipped = new DeliveryRecord('d1', PaymentsSubscriber::consumer($this->connection->id()), $event->event_id, 'PaymentRefunded', 'afina', 'payment', $event->source_entity_id, 'succeeded', 1, null, '', '',
        ['skipped' => 'refund_export_off'], null, new DateTimeImmutable('2026-12-11T23:31:00Z'), null, null, null, $event->payload);
    $other = new DeliveryRecord('d2', PaymentsSubscriber::consumer($this->connection->id()), 'e2', 'PaymentRefunded', 'afina', 'payment', 'p2', 'succeeded', 1, null, '', '',
        ['creditnote_id' => '1'], null, null, null, null, null, $event->payload);

    expect(DB::table(AccountantRefunds::TABLE)->count())->toBe(0)
        ->and((($this->backlog)([$skipped, $other]))->queue($this->connection))->toBe(['queued' => 1, 'refunds' => 1, 'failed' => 0, 'complete' => true])
        ->and(($this->task)())->toMatchObject(['origin' => AccountantRefunds::FROM_BACKLOG, 'local_id' => '813', 'refunded_on' => '2026-12-12'])
        ->and((($this->backlog)([$skipped]))->queue($this->connection))->toBe(['queued' => 0, 'refunds' => 1, 'failed' => 0, 'complete' => true]);

    $off = new RefundBacklog(azohoRefunds($this->services, $this->shop)['refunds'], $this->accountant, $this->delivery, fn () => [$skipped]);

    expect(fn () => $off->queue($this->connection))->toThrow(ValidationException::class);
});

it('reaches a skipped refund older than a page of refund deliveries, and stops when the pages repeat', function () {
    DB::table(AccountantRefunds::TABLE)->delete();
    $event = azohoRefund();
    $consumer = PaymentsSubscriber::consumer($this->connection->id());
    $later = array_map(fn (int $i) => new DeliveryRecord("n{$i}", $consumer, "e{$i}", 'PaymentRefunded', 'afina', 'payment', "p{$i}", 'succeeded', 1, null, '', '',
        ['creditnote_id' => (string) $i], null, null, null, null, null, $event->payload), range(1, RefundBacklog::READ));
    $skipped = new DeliveryRecord('d1', $consumer, $event->event_id, 'PaymentRefunded', 'afina', 'payment', $event->source_entity_id, 'succeeded', 1, null, '', '',
        ['skipped' => 'refund_export_off'], null, new DateTimeImmutable('2026-12-11T23:31:00Z'), null, null, null, $event->payload);
    $all = [...$later, $skipped];
    $paged = new RefundBacklog($this->refunds, $this->accountant, $this->delivery, fn (DeliveryFilter $filter, int $limit, int $offset = 0) => array_slice($all, $offset, $limit));

    expect($paged->queue($this->connection))->toBe(['queued' => 1, 'refunds' => 1, 'failed' => 0, 'complete' => true])
        ->and(($this->task)())->toMatchObject(['origin' => AccountantRefunds::FROM_BACKLOG, 'local_id' => '813']);

    // A list that gives the same page whatever the offset ends each reading, and the result says it is not complete.
    DB::table(AccountantRefunds::TABLE)->delete();
    $same = [...array_slice($later, 1), $skipped];

    expect((($this->backlog)($same))->queue($this->connection))->toBe(['queued' => 1, 'refunds' => 1, 'failed' => 0, 'complete' => false])
        // aFina's own list is read by page as well.
        ->and((new RefundBacklog($this->refunds, $this->accountant, $this->delivery))->queue($this->connection))->toBe(['queued' => 0, 'refunds' => 0, 'failed' => 0, 'complete' => true]);
});

it('does not pass over a skipped refund when the list of deliveries moves while it is read', function (Closure $move) {
    DB::table(AccountantRefunds::TABLE)->delete();
    $event = azohoRefund();
    $consumer = PaymentsSubscriber::consumer($this->connection->id());
    $later = array_map(fn (int $i) => new DeliveryRecord("n{$i}", $consumer, "e{$i}", 'PaymentRefunded', 'afina', 'payment', "p{$i}", 'succeeded', 1, null, '', '',
        ['creditnote_id' => (string) $i], null, null, null, null, null, $event->payload), range(1, RefundBacklog::READ + 200));
    $skipped = new DeliveryRecord('d1', $consumer, $event->event_id, 'PaymentRefunded', 'afina', 'payment', $event->source_entity_id, 'succeeded', 1, null, '', '',
        ['skipped' => 'refund_export_off'], null, new DateTimeImmutable('2026-12-11T23:31:00Z'), null, null, null, $event->payload);
    // The skipped refund comes right after the first page.
    $list = [...array_slice($later, 0, RefundBacklog::READ), $skipped, ...array_slice($later, RefundBacklog::READ)];
    $calls = 0;
    $paged = new RefundBacklog($this->refunds, $this->accountant, $this->delivery, function (DeliveryFilter $filter, int $limit, int $offset) use (&$list, &$calls, $move) {
        $calls++ === 1 && $list = $move($list);

        return array_slice($list, $offset, $limit);
    });

    expect($paged->queue($this->connection))->toBe(['queued' => 1, 'refunds' => 1, 'failed' => 0, 'complete' => true])
        ->and(($this->task)())->toMatchObject(['origin' => AccountantRefunds::FROM_BACKLOG, 'local_id' => '813']);
})->with([
    // Offsets of 500 would then begin one after it.
    'a delivery read already goes away' => [fn (array $list) => array_values(array_slice($list, 1))],
    // It is read in the next reading of the whole list.
    'the skipped refund changes and comes first' => [function (array $list) {
        $at = array_search('d1', array_map(static fn ($d) => $d->id, $list), true);
        $first = array_splice($list, $at, 1);

        return [...$first, ...$list];
    }],
    // Both at once: the next page still begins on the last row read, as the two shifts cancel.
    'the skipped refund comes first while a delivery read already goes away' => [function (array $list) {
        $at = array_search('d1', array_map(static fn ($d) => $d->id, $list), true);
        $first = array_splice($list, $at, 1);

        return [...$first, ...array_slice($list, 1)];
    }],
]);

it('takes a delivery again when it was run again between two readings and now says the refund was skipped', function () {
    DB::table(AccountantRefunds::TABLE)->delete();
    $event = azohoRefund();
    $consumer = PaymentsSubscriber::consumer($this->connection->id());
    $as = fn (array $receipt, string $at) => new DeliveryRecord('d1', $consumer, $event->event_id, 'PaymentRefunded', 'afina', 'payment', $event->source_entity_id, 'succeeded', 1, null, '', '',
        $receipt, null, new DateTimeImmutable('2026-12-11T23:31:00Z'), new DateTimeImmutable($at), null, null, $event->payload);
    $calls = 0;
    // Same id and place: first read as handled, then, run again, as skipped while refunds were off.
    $rerun = new RefundBacklog($this->refunds, $this->accountant, $this->delivery, function () use (&$calls, $as): array {
        return ++$calls === 1 ? [$as(['creditnote_id' => '1'], '2026-12-11T23:31:00Z')] : [$as(['skipped' => 'refund_export_off'], '2026-12-12T08:00:00Z')];
    });

    expect($rerun->queue($this->connection))->toMatchArray(['queued' => 1, 'complete' => true])
        ->and(($this->task)())->toMatchObject(['origin' => AccountantRefunds::FROM_BACKLOG, 'local_id' => '813']);
});

it('says on the page that the skipped refunds may be incomplete when the deliveries never held still', function () {
    DB::table(AccountantRefunds::TABLE)->delete();
    $event = azohoRefund();
    $consumer = PaymentsSubscriber::consumer($this->connection->id());
    $skipped = new DeliveryRecord('d1', $consumer, $event->event_id, 'PaymentRefunded', 'afina', 'payment', $event->source_entity_id, 'succeeded', 1, null, '', '',
        ['skipped' => 'refund_export_off'], null, new DateTimeImmutable('2026-12-11T23:31:00Z'), null, null, null, $event->payload);
    $calls = 0;
    // Every reading finds one more delivery than the one before.
    $moving = new RefundBacklog($this->refunds, $this->accountant, $this->delivery, function () use (&$calls, $skipped, $consumer, $event): array {
        $calls++;

        return [...array_map(fn (int $i) => new DeliveryRecord("n{$i}", $consumer, "e{$i}", 'PaymentRefunded', 'afina', 'payment', "p{$i}", 'succeeded', 1, null, '', '',
            ['creditnote_id' => (string) $i], null, null, null, null, null, $event->payload), range(1, $calls)), $skipped];
    });
    $page = ($this->controller)(9)->queueRefunds(Request::create('/x', 'POST'), $this->connection->id(), $moving);
    $json = ($this->controller)(9)->queueRefunds(($this->post)([]), $this->connection->id(), $moving);

    expect($page->getStatusCode())->toBe(200)
        ->and((string) $page->getContent())->toContain('Tasks were made of 1 of the 1 skipped refunds found.')->toContain('kept changing')
        ->and(json_decode((string) $json->getContent(), true))->toMatchArray(['ok' => true, 'complete' => false])
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(1)
        // A reading that held still goes back to the view.
        ->and(($this->controller)(9)->queueRefunds(Request::create('/x', 'POST'), $this->connection->id(), ($this->backlog)([$skipped]))->getStatusCode())->toBe(303);
});

it('prints the reconciliation of one refund and records its approval from the console', function () {
    ($this->credit)();
    $run = function (array $input): array {
        $command = new RefundReportCommand();
        $command->setLaravel($this->app);
        $command->setInput($in = new ArrayInput($input, $command->getDefinition()));
        $command->setOutput(new OutputStyle($in, $output = new BufferedOutput()));

        return [$this->app->call([$command, 'handle']), $output->fetch()];
    };
    $id = (string) ($this->task)()->id;
    [$code, $text] = $run(['task' => $id]);

    expect($code)->toBe(0)->and($text)->toContain('Refund task ' . $id . ' of order 813')->toContain('| amount')->toContain('| ok')
        ->toContain("aFina's correction ledger: reserved.");

    [$code, $text] = $run(['task' => $id, '--approve' => true, '--name' => 'Accountant', '--reason' => 'First one checked']);

    expect([$code, ($this->task)()->status, ($this->task)()->approval_reason])->toBe([0, AccountantRefunds::APPROVED, 'First one checked'])
        ->and($run(['task' => $id, '--approve' => true, '--reason' => 'again'])[0])->toBe(1)
        ->and($run(['task' => $id])[1])->toContain('Approved by Accountant');

    // Its credit note was voided in Zoho since.
    DB::table(AccountantRefunds::TABLE)->where('id', $id)->update(['status' => AccountantRefunds::WAITING, 'creditnote_id' => null, 'report' => null]);

    expect($run(['task' => $id])[1])->toContain('Approved for an earlier reconciliation by Accountant');
});

it('lets only the accountant dismiss a task that waits, with a reason, and shows who did', function () {
    $task = (string) ($this->task)()->id;
    $view = ['view' => ZohoTab::REFUNDS, 'task' => $task];

    expect(($this->html)($view))->toContain('refund-tasks/' . $task . '/dismiss')->toContain('csrf-of-the-session')->toContain('This cannot be undone')
        ->and(($this->html)($view, 8))->not->toContain('/dismiss')
        ->and(($this->controller)(7)->dismissRefund(($this->post)(), $task, $this->accountant)->getStatusCode())->toBe(403)
        ->and(($this->controller)(8)->dismissRefund(($this->post)(), $task, $this->accountant)->getStatusCode())->toBe(403)
        ->and(($this->controller)(9)->dismissRefund(($this->post)([]), $task, $this->accountant)->getStatusCode())->toBe(422)
        ->and(($this->controller)(9)->dismissRefund(($this->post)(), '999', $this->accountant)->getStatusCode())->toBe(404);

    $answer = ($this->controller)(9)->dismissRefund(($this->post)(['reason' => 'No correction <needed>']), $task, $this->accountant);

    expect([$answer->getStatusCode(), json_decode($answer->getContent(), true)['status']])->toBe([200, AccountantRefunds::DISMISSED])
        ->and(($this->controller)(9)->dismissRefund(($this->post)(), $task, $this->accountant)->getStatusCode())->toBe(409)
        ->and(($this->html)($view))->toContain('dismissed: no credit note')->toContain('by Accountant at 20')->toContain('No correction &lt;needed&gt;')->not->toContain('/dismiss"')->not->toContain('/approve')
        ->and(($this->html)(['view' => ZohoTab::REFUNDS, 'status' => 'open']))->toContain('No refunds here')
        ->and(($this->html)(['view' => ZohoTab::REFUNDS, 'status' => 'dismissed']))->toContain('task=' . $task)
        ->and(($this->html)(['view' => ZohoTab::ORDERS, 'q' => '813']))->toContain('dismissed: no credit note');
});
