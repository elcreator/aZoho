<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** `azoho_documents.refund_total`: what of a credit note goes back to the customer as money; null for one an older version made. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('azoho_documents', 'refund_total')) {
            Schema::table('azoho_documents', static fn (Blueprint $table) => $table->decimal('refund_total', 18, 4)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('azoho_documents', 'refund_total')) {
            Schema::table('azoho_documents', static fn (Blueprint $table) => $table->dropColumn('refund_total'));
        }
    }
};
