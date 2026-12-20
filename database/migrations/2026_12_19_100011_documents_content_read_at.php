<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `azoho_documents.content_read_at`: `last_modified_time` of the invoice when its content was last compared with the order, and
 * `content_tried_at`: when that was last tried. Both only plan the requests; what was agreed on is in aFina.
 */
return new class extends Migration {
    public function up(): void
    {
        $new = !Schema::hasColumn('azoho_documents', 'content_read_at');

        foreach (['content_read_at', 'content_tried_at'] as $column) {
            if (!Schema::hasColumn('azoho_documents', $column)) {
                Schema::table('azoho_documents', static fn (Blueprint $table) => $table->dateTime($column)->nullable());
            }
        }

        if ($new) {
            // An update does not read every old invoice: they are compared once Zoho changes them or aZoho is to write them. Those
            // with an accepted difference are read soon, so that aFina gets to know it.
            DB::table('azoho_documents')->whereNotIn('id', DB::table('azoho_accepted_differences')->whereNotNull('open_document_id')->pluck('open_document_id')->all())
                ->update(['content_read_at' => DB::raw('zoho_last_modified_at')]);
        }
    }

    public function down(): void
    {
        foreach (['content_read_at', 'content_tried_at'] as $column) {
            if (Schema::hasColumn('azoho_documents', $column)) {
                Schema::table('azoho_documents', static fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
