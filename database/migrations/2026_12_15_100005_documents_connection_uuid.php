<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kernel connection and reference ids are UUIDs: `azoho_documents.connection_id` and
 * `external_ref_id` become 36-character strings. No version wrote the table before this one, so it
 * is rebuilt instead of altered; a table with rows is refused, as they say what was announced.
 */
return new class extends Migration {
    public function up(): void
    {
        $this->rebuild(static function (Blueprint $table): void {
            $table->string('connection_id', 36);
            $table->string('external_ref_id', 36)->nullable();
        });
    }

    public function down(): void
    {
        $this->rebuild(static function (Blueprint $table): void {
            $table->unsignedBigInteger('connection_id');
            $table->unsignedBigInteger('external_ref_id')->nullable();
        });
    }

    private function rebuild(callable $ids): void
    {
        if (Schema::hasTable('azoho_documents') && DB::table('azoho_documents')->exists()) {
            throw new RuntimeException('azoho_documents holds exported documents; they are not dropped to change its id columns.');
        }

        Schema::dropIfExists('azoho_documents');
        Schema::create('azoho_documents', function (Blueprint $table) use ($ids) {
            $table->bigIncrements('id');
            $ids($table);
            // invoice | retainer_invoice | credit_note | customer_payment | creditnote_refund
            $table->string('doc_type', 24);
            // primary | deposit | proforma | final | refund | adjustment
            $table->string('role', 16)->default('primary');
            $table->string('zoho_id', 64);
            $table->string('zoho_number', 64)->nullable();
            $table->string('parent_zoho_id', 64)->nullable();
            $table->string('local_type', 64);
            $table->string('local_id', 64);
            // Raw Zoho status, or deleted_remote.
            $table->string('status', 32);
            $table->boolean('finalized')->default(false);
            $table->char('currency', 3);
            $table->decimal('total', 18, 4)->default(0);
            $table->decimal('balance', 18, 4)->nullable();
            $table->decimal('exchange_rate', 18, 8)->nullable();
            $table->decimal('local_total', 18, 4)->nullable();
            $table->decimal('drift_amount', 18, 4)->nullable();
            $table->boolean('drift_flag')->default(false);
            $table->unsignedInteger('drift_resolved_by')->nullable();
            $table->string('drift_note', 500)->nullable();
            // Bitmask: 1 created, 2 paid, 4 cancelled, 8 creditnote.
            $table->unsignedSmallInteger('emitted')->default(0);
            $table->string('trigger_name', 16)->nullable();
            $table->char('correlation_id', 36)->nullable();
            $table->dateTime('zoho_last_modified_at')->nullable();
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['connection_id', 'doc_type', 'zoho_id'], 'azoho_documents_conn_type_zoho');
            $table->index(['local_type', 'local_id'], 'azoho_documents_local');
            $table->index(['connection_id', 'status'], 'azoho_documents_conn_status');
            $table->index(['connection_id', 'drift_flag'], 'azoho_documents_drift');
            $table->index(['connection_id', 'last_seen_at'], 'azoho_documents_seen');
        });
    }
};
