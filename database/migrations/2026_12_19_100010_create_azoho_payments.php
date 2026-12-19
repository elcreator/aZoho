<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payments entered in Zoho become payments of the shop's orders:
 *
 * - `azoho_payments`: one row for each Zoho payment on each invoice, the ones aZoho sent included;
 * - `azoho_payment_imports.since`: a connection that had invoices already records only what is entered after this day;
 * - `azoho_reviews`: what waits for a person;
 * - `azoho_documents.payments_*`: which invoices have payments still to read.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['payments_read_at', 'payments_next_at', 'payments_tried_at'] as $column) {
            if (!Schema::hasColumn('azoho_documents', $column)) {
                Schema::table('azoho_documents', static fn (Blueprint $table) => $table->dateTime($column)->nullable());
            }
        }

        if (!Schema::hasTable('azoho_payments')) {
            Schema::create('azoho_payments', static function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('connection_id', 36);
                $table->string('environment', 16);
                $table->string('organization_id', 32);
                // Zoho's id, or `attempt-{hash}` while the answer to a payment aZoho sends is not known.
                $table->string('payment_id', 80);
                $table->string('invoice_id', 64);
                // `invoice_payment_id`: the application of the payment to the invoice.
                $table->string('application_id', 191)->nullable();
                $table->string('payment_number', 64)->nullable();
                $table->string('local_type', 64);
                $table->string('local_id', 64);
                // shop: sent by aZoho | zoho: entered in Zoho
                $table->string('origin', 8);
                // sending | linked; waiting | held | captured | dismissed | history | gone
                $table->string('status', 16);
                // What is applied to the invoice; null while Zoho does not tell it exactly.
                $table->bigInteger('amount_minor')->nullable();
                $table->char('currency', 3)->nullable();
                $table->bigInteger('payment_minor')->nullable();
                $table->date('paid_on')->nullable();
                $table->string('payment_mode', 64)->nullable();
                $table->string('method_code', 64)->nullable();
                // Why a person is asked, and what a person agreed to.
                $table->text('doubts')->nullable();
                $table->text('accepted')->nullable();
                $table->string('fact_id', 64)->nullable();
                $table->string('finance_payment_id', 36)->nullable();
                $table->string('ledger_kind', 8)->nullable();
                // How a recorded payment differs in Zoho now; null while it does not.
                $table->string('problem', 64)->nullable();
                $table->dateTime('created_at');
                $table->dateTime('updated_at');

                $table->unique(['environment', 'organization_id', 'payment_id', 'invoice_id'], 'azoho_payments_identity');
                $table->index(['connection_id', 'invoice_id'], 'azoho_payments_invoice');
                $table->index('finance_payment_id', 'azoho_payments_finance');
                $table->index(['connection_id', 'fact_id'], 'azoho_payments_fact');
            });
        }

        if (!Schema::hasTable('azoho_reviews')) {
            Schema::create('azoho_reviews', static function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('connection_id', 36);
                $table->string('environment', 16);
                $table->string('code', 64);
                $table->string('subject_key', 128);
                $table->text('details');
                // open | resolved | dismissed
                $table->string('status', 16)->default('open');
                // 1 while open, else null: one open review for each subject and code.
                $table->boolean('open_marker')->nullable();
                $table->string('action', 64)->nullable();
                $table->string('closed_by', 64)->nullable();
                $table->string('reason', 500)->nullable();
                $table->dateTime('created_at');
                $table->dateTime('updated_at');

                $table->unique(['connection_id', 'code', 'subject_key', 'open_marker'], 'azoho_reviews_open');
                $table->index(['status', 'created_at'], 'azoho_reviews_status');
            });
        }

        if (!Schema::hasTable('azoho_payment_imports')) {
            Schema::create('azoho_payment_imports', static function (Blueprint $table) {
                $table->string('connection_id', 36)->primary();
                $table->dateTime('since');
            });

            // Payments of the time before may have been entered in the shop by hand.
            $now = Carbon::now('UTC')->format('Y-m-d H:i:s');
            $connections = DB::table('azoho_documents')->where('doc_type', 'invoice')->distinct()->pluck('connection_id');
            $connections->each(static fn ($id) => DB::table('azoho_payment_imports')->insertOrIgnore(['connection_id' => (string) $id, 'since' => $now]));
            DB::table('azoho_documents')->update(['payments_read_at' => DB::raw('zoho_last_modified_at')]);
        }
    }

    public function down(): void
    {
        foreach (['azoho_payment_imports', 'azoho_reviews', 'azoho_payments'] as $table) {
            Schema::dropIfExists($table);
        }

        foreach (['payments_read_at', 'payments_next_at', 'payments_tried_at'] as $column) {
            if (Schema::hasColumn('azoho_documents', $column)) {
                Schema::table('azoho_documents', static fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
