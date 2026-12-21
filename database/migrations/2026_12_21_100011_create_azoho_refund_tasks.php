<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit notes the accountant makes in Zoho:
 *
 * - `azoho_refund_tasks`: one row for each refund of the shop left to the accountant, with what was found in Zoho for it;
 * - `azoho_credit_notes`: credit notes made in Zoho, not by aZoho, for customers of the shop, as the status check last read them.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('azoho_refund_tasks')) {
            Schema::create('azoho_refund_tasks', static function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('connection_id', 36);
                $table->string('environment', 16);
                // The identity of the refund of this order, as the credit notes of aZoho use it.
                $table->string('refund_key', 64);
                $table->string('reference', 50);
                $table->string('payment_id', 64);
                $table->string('local_type', 64);
                $table->string('local_id', 64);
                $table->string('invoice_id', 64);
                $table->string('invoice_number', 64)->nullable();
                $table->string('customer_id', 64)->nullable();
                $table->char('currency', 3);
                // What the credit note should be of, and what of it the shop gave back as money.
                $table->decimal('amount', 18, 4);
                $table->decimal('returned', 18, 4);
                $table->date('refunded_on')->nullable();
                $table->string('method_code', 64)->nullable();
                $table->string('payment_mode', 64)->nullable();
                $table->string('account_id', 64)->nullable();
                $table->string('provider_ref', 64)->nullable();
                // refund: made by the delivery of the refund | backlog: asked for by a person
                $table->string('origin', 8);
                // waiting | differs | matched | approved
                $table->string('status', 16);
                $table->string('creditnote_id', 64)->nullable();
                $table->string('creditnote_number', 64)->nullable();
                // The last comparison with Zoho; no personal data.
                $table->text('report')->nullable();
                $table->dateTime('checked_at')->nullable();
                $table->unsignedInteger('approved_by')->nullable();
                $table->string('approved_by_name', 100)->nullable();
                $table->string('approval_reason', 500)->nullable();
                $table->text('approved_report')->nullable();
                $table->dateTime('approved_at')->nullable();
                $table->dateTime('created_at');
                $table->dateTime('updated_at');

                $table->unique(['connection_id', 'refund_key'], 'azoho_refund_tasks_refund');
                $table->index(['connection_id', 'status'], 'azoho_refund_tasks_status');
                $table->index(['connection_id', 'invoice_id'], 'azoho_refund_tasks_invoice');
                $table->index(['local_type', 'local_id'], 'azoho_refund_tasks_order');
            });
        }

        if (!Schema::hasTable('azoho_credit_notes')) {
            Schema::create('azoho_credit_notes', static function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('connection_id', 36);
                $table->string('environment', 16);
                $table->string('creditnote_id', 64);
                $table->string('number', 64)->nullable();
                $table->string('customer_id', 64)->nullable();
                $table->string('reference', 64)->nullable();
                // Zoho's status, or deleted_remote.
                $table->string('status', 32);
                $table->char('currency', 3)->nullable();
                $table->decimal('total', 18, 4)->nullable();
                $table->decimal('balance', 18, 4)->nullable();
                $table->date('issued_on')->nullable();
                $table->dateTime('zoho_modified_at')->nullable();
                // JSON: invoice id => amount applied to it.
                $table->text('applied')->nullable();
                $table->decimal('refunded', 18, 4)->nullable();
                $table->unsignedBigInteger('task_id')->nullable();
                // due: to read | reading: being read, read again when it fails | read
                $table->string('state', 8);
                $table->dateTime('read_at')->nullable();
                $table->dateTime('created_at');
                $table->dateTime('updated_at');

                $table->unique(['connection_id', 'creditnote_id'], 'azoho_credit_notes_identity');
                $table->index(['connection_id', 'state'], 'azoho_credit_notes_state');
                $table->index('task_id', 'azoho_credit_notes_task');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('azoho_credit_notes');
        Schema::dropIfExists('azoho_refund_tasks');
    }
};
