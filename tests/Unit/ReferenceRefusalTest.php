<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\References\ReferenceConflictException;
use Elcreator\aFina\References\ReferenceContentionException;
use Elcreator\aFina\References\ReferenceErasedException;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\OutcomeMapper;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Support\References;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->delivery = fn () => azohoDelivery($this->services, $this->shop, ['refund' => ['export' => 'auto']]);
    $this->pay = fn () => ($this->delivery)()->payment($this->connection->id(), azohoCapture());
    $this->refund = fn (array $payload = []) => ($this->delivery)()->refund($this->connection->id(), azohoRefund(12300, $payload));
    $this->posts = fn (string $path): int => count(array_filter($this->fake->calls('POST'), fn ($call) => $call->path === '/books/v3' . $path));
    $this->linked = fn (string $entity) => DB::table('afina_external_refs')->where(['entity_type' => $entity, 'detached_key' => ''])->pluck('external_id')->all();
    // Another worker takes the link away the moment it was stored, once, which aFina answers with ReferenceContentionException.
    $this->contend = function (string $entity): object {
        $state = (object) ['hits' => 0];
        DB::listen(function ($query) use ($entity, $state) {
            if ($state->hits === 0 && str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'afina_external_refs') && in_array($entity, $query->bindings, true)) {
                $state->hits++;
                DB::table('afina_external_refs')->where('entity_type', $entity)->delete();
            }
        });

        return $state;
    };
});

it('tells the refusals of aFina apart, and names no local id where it retries or stops', function () {
    $secret = hash('sha256', 'guest@example.test');
    $of = fn (ReferenceException $e) => References::refusal($e, 'zoho.books.contact', ['invoice_id' => '9']);
    $busy = $of(new ReferenceContentionException("Binding evo.guest_email:{$secret} keeps changing; try again."));
    $erased = $of(new ReferenceErasedException("Subject {$secret} was erased."));
    $conflict = $of(new ReferenceConflictException('Bound to another.'));
    $map = fn ($e) => (new OutcomeMapper())->map($e, null, [['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813']]);

    expect([$busy::class, $busy->errorCode, $map($busy)->kind])->toBe([TransientException::class, 'azoho.reference.busy', DeliveryOutcome::RETRY])
        ->and([$erased->errorCode, $map($erased)->kind])->toBe(['azoho.reference.erased', DeliveryOutcome::PERMANENT])
        ->and([$conflict->errorCode, $map($conflict)->kind, $conflict->getMessage()])->toBe([ConflictException::REFERENCE, DeliveryOutcome::PERMANENT, 'Bound to another.'])
        ->and($of(new ReferenceException('A value is missing.'))->errorCode)->toBe('azoho.reference.invalid')
        ->and(json_encode([$busy->getMessage(), $busy->context, $erased->getMessage(), $erased->context]))->not->toContain($secret);
});

it('keeps every refusal of an aFina before 0.1.86 a conflict', function () {
    $process = new Process([PHP_BINARY, azohoPath('tests/Support/older-references.php'), AZOHO_AFINA_PATH . '/src', azohoPath('src')]);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and(json_decode($process->getOutput(), true))->toBe([ConflictException::class, 'azoho.reference.conflict', 'Refused.', ['entity' => 'zoho.books.contact', 'invoice_id' => '9']]);
});

it('retries when another worker changes the link after Zoho made the record, and links that record', function (string $entity, string $path, string $run) {
    $run === 'refund' && ($this->pay)();
    $state = ($this->contend)($entity);
    $first = ($this->{$run})();
    $sent = ($this->posts)($path);

    expect($state->hits)->toBe(1)
        ->and([$first->kind, $first->error])->toBe([DeliveryOutcome::RETRY, "AZOHO_REFERENCE_BUSY: Another worker is changing the link of this {$entity}."])
        ->and($sent)->toBe(1)
        ->and(($this->linked)($entity))->toBe([]);

    $second = ($this->{$run})();
    $third = ($this->{$run})();

    expect([$second->kind, $third->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and(($this->posts)($path))->toBe(1)
        ->and(($this->linked)($entity))->toHaveCount(1)
        ->and($this->fake->record(basename($path), ($this->linked)($entity)[0]))->not->toBeNull();
})->with([
    'contact' => ['zoho.books.contact', '/contacts', 'pay'],
    'item' => ['zoho.books.item', '/items', 'pay'],
    'invoice' => ['zoho.books.invoice', '/invoices', 'pay'],
    'payment' => ['zoho.books.payment', '/customerpayments', 'pay'],
    'credit note' => ['zoho.books.creditnote', '/creditnotes', 'refund'],
]);

it('sends nothing when another worker changes the note of what is about to be sent, and sends it once on the retry', function (string $entity, string $path, string $run) {
    $run === 'refund' && ($this->pay)();
    $state = ($this->contend)($entity);
    $first = ($this->{$run})();

    expect($state->hits)->toBe(1)
        ->and($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($first->error)->toStartWith('AZOHO_REFERENCE_BUSY')
        ->and(($this->posts)($path))->toBe(0)
        ->and(DB::table('azoho_documents')->where('status', 'pending')->count())->toBe(0)
        ->and(($this->{$run})()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->posts)($path))->toBe(1);
})->with([
    'invoice' => ['azoho.invoice_attempt', '/invoices', 'pay'],
    'payment' => ['azoho.payment_attempt', '/customerpayments', 'pay'],
    'credit note' => ['azoho.creditnote_attempt', '/creditnotes', 'refund'],
]);

it('pays a refund out once when the link of its credit note stays busy after Zoho recorded the money', function () {
    ($this->pay)();
    $refunds = fn (): int => count(array_filter($this->fake->calls('POST'), fn ($call) => preg_match('~/creditnotes/\d+/refunds$~', $call->path) === 1));
    $busy = true;
    DB::listen(function ($query) use (&$busy, $refunds) {
        if ($busy && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'afina_external_refs') && $refunds() === 1) {
            DB::table('afina_external_refs')->where('entity_type', 'zoho.books.creditnote')->increment('revision');
        }
    });
    $first = ($this->refund)();
    $busy = false;

    expect($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($first->error)->toStartWith('AZOHO_REFERENCE_BUSY')
        ->and([($this->refund)()->kind, ($this->refund)()->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and([($this->posts)('/creditnotes'), $refunds()])->toBe([1, 1])
        ->and(json_decode(DB::table('afina_external_refs')->where('entity_type', 'zoho.books.creditnote')->value('metadata'), true))->toMatchArray(['settled' => true, 'refunded' => '123.00']);
});

it('stops before anything of an erased customer goes to Zoho, however often it runs', function (array $order, string $erased) {
    $this->shop->orders['813'] = azohoSimpleOrder($order);
    (new Erasures())->remember('e-1', [$erased]);
    $outcomes = [($this->pay)(), ($this->pay)()];

    foreach ($outcomes as $outcome) {
        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PERMANENT, 'azoho.reference.erased'])
            ->and(json_encode([$outcome->error, $outcome->remedy]))->not->toContain($erased)->not->toContain('jana@example.test')->not->toContain('813');
    }

    expect(($this->posts)('/contacts') + ($this->posts)('/invoices'))->toBe(0)
        ->and(($this->linked)('zoho.books.contact'))->toBe([])
        ->and(json_encode(DB::table('afina_operations')->pluck('last_error')))->not->toContain($erased);
})->with([
    'a guest, by the hash of the email' => [['customerId' => null], hash('sha256', 'jana@example.test')],
    'a registered customer' => [['customerId' => '15'], '15'],
]);

it('links nothing when the customer is erased while Zoho makes the contact', function () {
    $this->shop->orders['813'] = azohoSimpleOrder(['customerId' => 'user-15']);
    $done = false;
    DB::listen(function () use (&$done) {
        if (!$done && ($this->posts)('/contacts') === 1) {
            $done = true;
            (new Erasures())->remember('e-1', ['user-15']);
        }
    });

    expect(($this->pay)()->code)->toBe('azoho.reference.erased')
        ->and(($this->pay)()->code)->toBe('azoho.reference.erased')
        ->and(($this->posts)('/contacts'))->toBe(1)
        ->and(($this->linked)('zoho.books.contact'))->toBe([]);
});

it('frees what it kept of the invoice when the refund itself was erased, so the next credit note is not held up', function () {
    ($this->pay)();
    (new Erasures())->remember('e-1', ['f0c1d2e3-0000-4000-8000-000000000002']);

    expect(($this->refund)()->code)->toBe('azoho.reference.erased')
        ->and(($this->posts)('/creditnotes'))->toBe(0)
        ->and(DB::table('azoho_documents')->where('status', 'pending')->count())->toBe(0)
        ->and(($this->refund)(['fact_id' => 'another-refund'])->kind)->toBe(DeliveryOutcome::SUCCEEDED);
});
