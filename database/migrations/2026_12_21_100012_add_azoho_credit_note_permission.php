<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers `azoho_credit_notes` for sites that ran the first permission migration before it existed; that one upserts every
 * permission of {@see Permissions::ALL} and may run again.
 */
return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        (require __DIR__ . '/2026_12_07_100002_add_azoho_permissions.php')->up();
    }

    public function down(): void
    {
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission', Permissions::CREDIT_NOTES)->delete();
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('key', Permissions::CREDIT_NOTES)->delete();
        }
    }
};
