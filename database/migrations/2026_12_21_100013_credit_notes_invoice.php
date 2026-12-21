<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_credit_notes.invoice_id`: the invoice the credit note was made from in Zoho; null until it is read. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('azoho_credit_notes') && !Schema::hasColumn('azoho_credit_notes', 'invoice_id')) {
            Schema::table('azoho_credit_notes', static function (Blueprint $table) {
                $table->string('invoice_id', 64)->nullable();
                $table->index(['connection_id', 'invoice_id'], 'azoho_credit_notes_invoice');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_credit_notes', 'invoice_id')) {
            Schema::table('azoho_credit_notes', static function (Blueprint $table) {
                $table->dropIndex('azoho_credit_notes_invoice');
                $table->dropColumn('invoice_id');
            });
        }
    }
};
