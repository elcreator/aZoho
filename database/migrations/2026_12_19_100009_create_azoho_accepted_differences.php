<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_accepted_differences`: who accepted that an invoice differs from its order, for which content of both, and when that ended. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('azoho_accepted_differences')) {
            return;
        }

        Schema::create('azoho_accepted_differences', static function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('document_id');
            // `document_id` while the acceptance is in force, null once it ended: one at a time for each invoice.
            $table->unsignedBigInteger('open_document_id')->nullable();
            $table->string('connection_id', 36);
            $table->string('zoho_id', 64);
            $table->string('local_type', 64);
            $table->string('local_id', 64);
            $table->char('currency', 3);
            $table->decimal('order_total', 18, 4);
            $table->decimal('invoice_total', 18, 4);
            $table->unsignedSmallInteger('hash_version');
            $table->char('order_hash', 64);
            $table->char('invoice_hash', 64);
            $table->unsignedBigInteger('order_revision')->default(0);
            // `last_modified_time` of the invoice its content was last compared at; null: compare again.
            $table->dateTime('compared_modified_at')->nullable();
            // When its content was last compared or that was tried: the one waiting longest is next.
            $table->dateTime('compare_tried_at');
            $table->unsignedInteger('accepted_by');
            $table->string('accepted_by_name', 100)->nullable();
            $table->string('reason', 500);
            $table->dateTime('accepted_at');
            $table->dateTime('ended_at')->nullable();
            $table->string('end_reason', 32)->nullable();

            $table->unique('open_document_id', 'azoho_accepted_open');
            $table->index('document_id', 'azoho_accepted_document');
            $table->index(['connection_id', 'open_document_id'], 'azoho_accepted_connection');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('azoho_accepted_differences');
    }
};
