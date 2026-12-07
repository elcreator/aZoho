<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aZoho\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers the aZoho manager permissions in the EVO permission tables and gives them to
 * the Administrator role (id 1) only.
 *
 * Re-runnable: upserts everywhere, and a unique-key race counts as done. Does nothing
 * where the core permission tables are absent.
 */
return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasTable('permissions_groups') || !Schema::hasTable('permissions')) {
            return;
        }

        $groupId = $this->group();

        foreach (Permissions::ALL as $key => $meta) {
            $attributes = $meta + ['group_id' => $groupId, 'disabled' => 0, 'updated_at' => Carbon::now()];

            if (DB::table('permissions')->where('key', $key)->exists()) {
                DB::table('permissions')->where('key', $key)->update($attributes);
            } else {
                try {
                    DB::table('permissions')->insert($attributes + ['key' => $key, 'created_at' => Carbon::now()]);
                } catch (QueryException $e) {
                    if (!DB::table('permissions')->where('key', $key)->exists()) {
                        throw $e;
                    }

                    DB::table('permissions')->where('key', $key)->update($attributes);
                }
            }
        }

        foreach (Permissions::ADMINISTRATOR_DEFAULTS as $key) {
            $this->grantToAdministrator($key);
        }
    }

    public function down(): void
    {
        $keys = array_keys(Permissions::ALL);

        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->whereIn('permission', $keys)->delete();
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->whereIn('key', $keys)->delete();
        }

        if (Schema::hasTable('permissions_groups') && Schema::hasTable('permissions')) {
            $group = DB::table('permissions_groups')->where('name', Permissions::GROUP)->first();

            if ($group && !DB::table('permissions')->where('group_id', $group->id)->exists()) {
                DB::table('permissions_groups')->where('id', $group->id)->delete();
            }
        }
    }

    private function group(): int
    {
        $group = DB::table('permissions_groups')->where('name', Permissions::GROUP)->first();

        if ($group) {
            return (int) $group->id;
        }

        try {
            return (int) DB::table('permissions_groups')->insertGetId([
                'name' => Permissions::GROUP,
                'lang_key' => Permissions::GROUP_LANG_KEY,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (QueryException $e) {
            $group = DB::table('permissions_groups')->where('name', Permissions::GROUP)->first();

            return $group ? (int) $group->id : throw $e;
        }
    }

    private function grantToAdministrator(string $permission): void
    {
        if (!Schema::hasTable('role_permissions')
            || DB::table('role_permissions')->where('role_id', 1)->where('permission', $permission)->exists()) {
            return;
        }

        try {
            DB::table('role_permissions')->insert([
                'role_id' => 1,
                'permission' => $permission,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (QueryException $e) {
            // Only a concurrent run that inserted it first counts as done.
            if (!DB::table('role_permissions')->where('role_id', 1)->where('permission', $permission)->exists()) {
                throw $e;
            }
        }
    }
};
