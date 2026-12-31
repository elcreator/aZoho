<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const AZOHO_TABLES = ['azoho_documents', 'azoho_oauth_states', 'azoho_rate_windows'];

beforeEach(function () {
    $this->app = azohoBoot(migrate: false);

    foreach (azohoMigrations('aFina') as $file) {
        (require $file)->up();
    }

    $this->tables = fn () => (require azohoPath('database/migrations/2026_12_07_100001_create_azoho_tables.php'));
});

/** @return list<string> */
function azohoAllTables(): array
{
    return array_map(static fn ($row) => $row->name, DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name"));
}

/** @return list<string> index names of a table */
function azohoIndexes(string $table): array
{
    return array_map(static fn ($row) => $row->name, DB::select("select name from sqlite_master where type = 'index' and tbl_name = ? and name not like 'sqlite_%' order by name", [$table]));
}

function azohoDocument(array $override = []): array
{
    return $override + [
        'connection_id' => 1,
        'doc_type' => 'invoice',
        'zoho_id' => '460000000000001',
        'local_type' => 'scommerce.order',
        'local_id' => '813',
        'status' => 'draft',
        'currency' => 'EUR',
        'created_at' => '2026-12-07 10:00:00',
        'updated_at' => '2026-12-07 10:00:00',
    ];
}

it('creates the three aZoho tables with the spec columns and indexes', function () {
    ($this->tables)()->up();

    expect(Schema::hasTable('azoho_documents'))->toBeTrue()
        ->and(Schema::getColumnListing('azoho_documents'))->toEqualCanonicalizing([
            'id', 'connection_id', 'external_ref_id', 'doc_type', 'role', 'zoho_id', 'zoho_number', 'parent_zoho_id',
            'local_type', 'local_id', 'status', 'finalized', 'currency', 'total', 'balance', 'exchange_rate', 'local_total',
            'drift_amount', 'drift_flag', 'drift_resolved_by', 'drift_note', 'emitted', 'trigger_name', 'correlation_id',
            'zoho_last_modified_at', 'last_seen_at', 'created_at', 'updated_at',
        ])
        ->and(azohoIndexes('azoho_documents'))->toEqualCanonicalizing([
            'azoho_documents_conn_type_zoho', 'azoho_documents_local', 'azoho_documents_conn_status',
            'azoho_documents_drift', 'azoho_documents_seen',
        ])
        ->and(Schema::getColumnListing('azoho_oauth_states'))->toEqualCanonicalizing([
            'id', 'state_hash', 'connection_id', 'user_id', 'data_centre', 'redirect_uri', 'code_verifier_enc',
            'expires_at', 'consumed_at', 'created_at',
        ])
        ->and(azohoIndexes('azoho_oauth_states'))->toEqualCanonicalizing(['azoho_oauth_states_hash', 'azoho_oauth_states_expiry'])
        ->and(Schema::getColumnListing('azoho_rate_windows'))->toEqualCanonicalizing([
            'organization_id', 'window_kind', 'window_start', 'used', 'updated_at',
        ]);
});

it('fills the documented defaults of a document row', function () {
    ($this->tables)()->up();
    DB::table('azoho_documents')->insert(azohoDocument());

    $row = DB::table('azoho_documents')->first();

    expect($row->role)->toBe('primary')
        ->and((int) $row->finalized)->toBe(0)
        ->and((int) $row->drift_flag)->toBe(0)
        ->and((int) $row->emitted)->toBe(0)
        ->and((float) $row->total)->toBe(0.0);
});

it('keeps one document per connection, type and Zoho id', function () {
    ($this->tables)()->up();
    DB::table('azoho_documents')->insert(azohoDocument());
    DB::table('azoho_documents')->insert(azohoDocument(['doc_type' => 'credit_note']));
    DB::table('azoho_documents')->insert(azohoDocument(['connection_id' => 2]));

    expect(fn () => DB::table('azoho_documents')->insert(azohoDocument()))->toThrow(QueryException::class)
        ->and(DB::table('azoho_documents')->count())->toBe(3);
});

it('keeps one OAuth state per hash', function () {
    ($this->tables)()->up();
    $state = [
        'state_hash' => hash('sha256', 'state'), 'connection_id' => 1, 'user_id' => 1, 'data_centre' => 'eu',
        'redirect_uri' => 'https://shop.example.test/azoho/oauth/callback', 'expires_at' => '2026-12-07 10:10:00', 'created_at' => '2026-12-07 10:00:00',
    ];
    DB::table('azoho_oauth_states')->insert($state);

    expect(fn () => DB::table('azoho_oauth_states')->insert($state))->toThrow(QueryException::class);
});

it('keys rate windows by organization, kind and start', function () {
    ($this->tables)()->up();
    $window = ['organization_id' => '20000000001', 'window_kind' => 'm', 'window_start' => '2026-12-07 10:00:00', 'used' => 1, 'updated_at' => '2026-12-07 10:00:05'];
    DB::table('azoho_rate_windows')->insert($window);
    DB::table('azoho_rate_windows')->insert(['window_kind' => 'd'] + $window);

    expect(fn () => DB::table('azoho_rate_windows')->insert($window))->toThrow(QueryException::class);
});

it('runs up twice without harm and keeps existing rows', function () {
    ($this->tables)()->up();
    DB::table('azoho_documents')->insert(azohoDocument());

    ($this->tables)()->up();

    expect(DB::table('azoho_documents')->count())->toBe(1);
});

it('drops only its own tables on down and can migrate up again', function () {
    $kernel = azohoAllTables();
    ($this->tables)()->up();

    expect(array_values(array_diff(azohoAllTables(), $kernel)))->toEqualCanonicalizing(AZOHO_TABLES);

    ($this->tables)()->down();

    expect(azohoAllTables())->toBe($kernel);

    ($this->tables)()->up();

    expect(Schema::hasTable('azoho_documents'))->toBeTrue();
});

it('creates no kernel table and no afina_ table of its own', function () {
    $sources = implode("\n", array_map('file_get_contents', azohoMigrations()));

    preg_match_all("~(?:create|table|dropIfExists|hasTable)\\('([a-z_]+)'~", $sources, $m);

    expect(array_values(array_unique(array_filter($m[1], static fn ($t) => str_starts_with($t, 'afina_')))))->toBe([]);
});

it('runs the full kernel plus aZoho migration set on SQLite, without core permission tables', function () {
    $this->app = azohoBoot();

    expect(Schema::hasTable('afina_connections'))->toBeTrue()
        ->and(Schema::hasTable('azoho_documents'))->toBeTrue()
        ->and(Schema::hasTable('permissions'))->toBeFalse();
});

it('keeps one organization claim per data centre and organization, re-runnably', function () {
    $claims = require azohoPath('database/migrations/2026_12_07_100004_create_azoho_organization_claims.php');
    $claims->up();
    $claims->up();
    $row = ['data_centre' => 'eu', 'organization_id' => '20000000001', 'connection_id' => '0b7c5d2e-1f3a-4c5b-9d6e-7f8091a2b3c4', 'claimed_at' => '2026-12-07 10:00:00'];
    DB::table('azoho_organization_claims')->insert($row);

    expect(fn () => DB::table('azoho_organization_claims')->insert(['connection_id' => 'another'] + $row))->toThrow(QueryException::class)
        ->and(fn () => DB::table('azoho_organization_claims')->insert(['data_centre' => 'com'] + $row))->not->toThrow(QueryException::class)
        ->and(azohoIndexes('azoho_organization_claims'))->toBe(['azoho_organization_claims_connection']);

    $claims->down();

    expect(Schema::hasTable('azoho_organization_claims'))->toBeFalse();
});

it('keeps one acceptance in force for an invoice beside the ended ones, re-runnably', function () {
    $accepted = require azohoPath('database/migrations/2026_12_19_100009_create_azoho_accepted_differences.php');
    $accepted->up();
    $accepted->up();
    $row = ['document_id' => 1, 'connection_id' => '0b7c5d2e-1f3a-4c5b-9d6e-7f8091a2b3c4', 'zoho_id' => '46', 'local_type' => 'scommerce.order', 'local_id' => '813', 'currency' => 'EUR', 'order_total' => 1,
        'invoice_total' => 2, 'hash_version' => 1, 'order_hash' => str_repeat('a', 64), 'invoice_hash' => str_repeat('b', 64), 'compare_tried_at' => '2026-12-19 10:00:00', 'accepted_by' => 7, 'reason' => 'R', 'accepted_at' => '2026-12-19 10:00:00'];
    DB::table('azoho_accepted_differences')->insert([['open_document_id' => null] + $row, ['open_document_id' => null] + $row, ['open_document_id' => 1] + $row]);

    expect(fn () => DB::table('azoho_accepted_differences')->insert(['open_document_id' => 1] + $row))->toThrow(QueryException::class)
        ->and(azohoIndexes('azoho_accepted_differences'))->toEqualCanonicalizing(['azoho_accepted_open', 'azoho_accepted_document', 'azoho_accepted_connection']);

    $accepted->down();

    expect(Schema::hasTable('azoho_accepted_differences'))->toBeFalse();
});

it('keys OAuth states by the kernel connection uuid', function () {
    ($this->tables)()->up();
    $uuid = require azohoPath('database/migrations/2026_12_07_100003_oauth_states_connection_uuid.php');
    $uuid->up();
    $uuid->up();

    DB::table('azoho_oauth_states')->insert([
        'state_hash' => str_repeat('a', 64), 'connection_id' => '0b7c5d2e-1f3a-4c5b-9d6e-7f8091a2b3c4', 'user_id' => 1,
        'data_centre' => 'eu', 'redirect_uri' => 'https://shop.example.test/azoho/oauth/callback',
        'expires_at' => '2026-12-07 10:10:00', 'created_at' => '2026-12-07 10:00:00',
    ]);

    expect(Schema::getColumnType('azoho_oauth_states', 'connection_id'))->toBe('varchar')
        ->and(DB::table('azoho_oauth_states')->value('connection_id'))->toBe('0b7c5d2e-1f3a-4c5b-9d6e-7f8091a2b3c4')
        ->and(azohoIndexes('azoho_oauth_states'))->toEqualCanonicalizing(['azoho_oauth_states_hash', 'azoho_oauth_states_expiry']);

    $uuid->down();

    expect(Schema::getColumnType('azoho_oauth_states', 'connection_id'))->toBe('integer');
});

it('never drops exported documents to change the id columns', function () {
    ($this->tables)()->up();
    $migration = require azohoPath('database/migrations/2026_12_15_100005_documents_connection_uuid.php');
    $migration->up();
    DB::table('azoho_documents')->insert(azohoDocument());

    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(DB::table('azoho_documents')->count())->toBe(1);
});

it('adds and drops the column :dataset of an invoice without touching its row', function (string $file, string $column) {
    ($this->tables)()->up();
    DB::table('azoho_documents')->insert(azohoDocument());
    $migration = require azohoPath("database/migrations/{$file}.php");
    $migration->up();
    $migration->up();

    expect(DB::table('azoho_documents')->first())->toMatchObject([$column => null, 'zoho_id' => '460000000000001']);

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('azoho_documents', $column))->toBeFalse()
        ->and(DB::table('azoho_documents')->count())->toBe(1);
})->with([
    'voiding_until' => ['2026_12_19_100006_documents_voiding_until', 'voiding_until'],
    'refund_total' => ['2026_12_19_100008_documents_refund_total', 'refund_total'],
    'exported_total' => ['2026_12_19_100007_documents_exported_total', 'exported_total'],
]);

it('adds and drops the taxes of a credit note found in Zoho without touching its row', function () {
    (require azohoPath('database/migrations/2026_12_21_100011_create_azoho_refund_tasks.php'))->up();
    DB::table('azoho_credit_notes')->insert(['connection_id' => '00000000-0000-4000-8000-000000000001', 'environment' => 'live', 'creditnote_id' => '460000000000009',
        'status' => 'open', 'state' => 'read', 'created_at' => '2026-12-21 10:00:00', 'updated_at' => '2026-12-21 10:00:00']);
    $migration = require azohoPath('database/migrations/2026_12_23_100011_credit_notes_taxes.php');
    $migration->up();
    $migration->up();

    expect(DB::table('azoho_credit_notes')->first())->toMatchObject(['taxes' => null, 'creditnote_id' => '460000000000009']);

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('azoho_credit_notes', 'taxes'))->toBeFalse()
        ->and(DB::table('azoho_credit_notes')->count())->toBe(1);
});

it('adds and drops the invoice of a credit note found in Zoho without touching its row', function () {
    (require azohoPath('database/migrations/2026_12_21_100011_create_azoho_refund_tasks.php'))->up();
    DB::table('azoho_credit_notes')->insert(['connection_id' => '00000000-0000-4000-8000-000000000001', 'environment' => 'live', 'creditnote_id' => '460000000000009',
        'status' => 'open', 'state' => 'read', 'created_at' => '2026-12-21 10:00:00', 'updated_at' => '2026-12-21 10:00:00']);
    $migration = require azohoPath('database/migrations/2026_12_21_100013_credit_notes_invoice.php');
    $migration->up();
    $migration->up();

    expect(DB::table('azoho_credit_notes')->first())->toMatchObject(['invoice_id' => null, 'creditnote_id' => '460000000000009'])
        ->and(azohoIndexes('azoho_credit_notes'))->toContain('azoho_credit_notes_invoice');

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('azoho_credit_notes', 'invoice_id'))->toBeFalse()
        ->and(DB::table('azoho_credit_notes')->count())->toBe(1);
});

it('adds what aFina was told about an invoice to an existing table, twice without harm, and takes it back', function () {
    $told = require azohoPath('database/migrations/2026_12_29_100001_documents_mail_told.php');
    ($this->tables)()->up();
    DB::table('azoho_documents')->insert(azohoDocument());
    $told->up();
    $told->up();

    expect(DB::table('azoho_documents')->value('mail_told'))->toBeNull();

    $told->down();
    $told->down();
    expect(Schema::hasColumn('azoho_documents', 'mail_told'))->toBeFalse()->and(DB::table('azoho_documents')->count())->toBe(1);
});

it('adds who dismissed a refund task to an existing table, twice without harm, and takes it back', function () {
    (require azohoPath('database/migrations/2026_12_21_100011_create_azoho_refund_tasks.php'))->up();
    $migration = require azohoPath('database/migrations/2026_12_30_100001_refund_tasks_dismissed.php');
    // A run that stopped after its first column.
    Schema::table('azoho_refund_tasks', fn ($t) => $t->unsignedInteger('dismissed_by')->nullable());
    $migration->up();
    $migration->up();

    expect(Schema::hasColumns('azoho_refund_tasks', ['dismissed_by', 'dismissed_by_name', 'dismissal_reason', 'dismissed_ts', 'dismissed_zone']))->toBeTrue();

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('azoho_refund_tasks', 'dismissed_ts'))->toBeFalse()->and(Schema::hasColumn('azoho_refund_tasks', 'approved_at'))->toBeTrue();
});
