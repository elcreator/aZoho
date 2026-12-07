<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The three aZoho tables. Kernel tables (connections, refs, mappings, operations,
 * deliveries, checkpoints, jobs) belong to aFina and are never touched here.
 *
 * Every table is derivable or ephemeral, so down() may drop them: `azoho_documents` is
 * rebuilt by reconcile from the kernel refs and Zoho, OAuth states live minutes and rate
 * windows a day. No foreign keys, so the order against kernel migrations does not matter.
 */
return new class extends Migration {
    public function up(): void
    {
        // Per-document accounting-state projection for the UI, polling and drift.
        if (!Schema::hasTable('azoho_documents')) {
            Schema::create('azoho_documents', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('connection_id');
                $table->unsignedBigInteger('external_ref_id')->nullable();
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

        if (!Schema::hasTable('azoho_oauth_states')) {
            Schema::create('azoho_oauth_states', function (Blueprint $table) {
                $table->bigIncrements('id');
                // sha256 hex of the state; the raw state is never stored.
                $table->char('state_hash', 64);
                $table->unsignedBigInteger('connection_id');
                // Manager user who started the flow.
                $table->unsignedInteger('user_id');
                $table->string('data_centre', 8);
                $table->string('redirect_uri', 500);
                // PKCE verifier, encrypted with the kernel Crypt.
                $table->text('code_verifier_enc')->nullable();
                $table->dateTime('expires_at');
                $table->dateTime('consumed_at')->nullable();
                $table->dateTime('created_at');

                $table->unique('state_hash', 'azoho_oauth_states_hash');
                $table->index('expires_at', 'azoho_oauth_states_expiry');
            });
        }

        if (!Schema::hasTable('azoho_rate_windows')) {
            Schema::create('azoho_rate_windows', function (Blueprint $table) {
                $table->string('organization_id', 32);
                // m = minute, d = day, p = paused until window_start (code 44), t = throttled until window_start (interim, until aFina K33)
                $table->char('window_kind', 1);
                // UTC minute, the organization-local day start stored in UTC, or the throttle end.
                $table->dateTime('window_start');
                $table->unsignedInteger('used')->default(0);
                $table->dateTime('updated_at');

                $table->primary(['organization_id', 'window_kind', 'window_start']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('azoho_rate_windows');
        Schema::dropIfExists('azoho_oauth_states');
        Schema::dropIfExists('azoho_documents');
    }
};
