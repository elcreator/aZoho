<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_documents.voiding_until`: until when (UTC) no refund may credit the invoice, because it is being voided. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('azoho_documents', 'voiding_until')) {
            Schema::table('azoho_documents', static fn (Blueprint $table) => $table->dateTime('voiding_until')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_documents', 'voiding_until')) {
            Schema::table('azoho_documents', static fn (Blueprint $table) => $table->dropColumn('voiding_until'));
        }
    }
};
