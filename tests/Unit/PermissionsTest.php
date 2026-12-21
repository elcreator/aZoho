<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = azohoBoot(migrate: false);
    $this->migration = fn () => require azohoPath('database/migrations/2026_12_07_100002_add_azoho_permissions.php');
});

/** The core 3.5 permission tables, as far as the migration uses them. */
function azohoCorePermissionTables(): void
{
    Schema::create('permissions_groups', function (Blueprint $t) {
        $t->increments('id');
        $t->string('name');
        $t->string('lang_key')->default('');
        $t->timestamps();
    });
    Schema::create('permissions', function (Blueprint $t) {
        $t->increments('id');
        $t->string('name');
        $t->string('key');
        $t->string('lang_key')->default('');
        $t->unsignedInteger('group_id')->nullable();
        $t->unsignedInteger('disabled')->nullable();
        $t->timestamps();
    });
    Schema::create('role_permissions', function (Blueprint $t) {
        $t->increments('id');
        $t->string('permission');
        $t->unsignedInteger('role_id');
        $t->timestamps();
    });
}

it('does nothing without the core permission tables', function () {
    ($this->migration)()->up();
    ($this->migration)()->down();

    expect(Schema::hasTable('permissions'))->toBeFalse();
});

it('registers azoho_view, azoho_manage and azoho_credit_notes once, granted to the administrator role only', function () {
    azohoCorePermissionTables();

    ($this->migration)()->up();
    ($this->migration)()->up();

    $group = DB::table('permissions_groups')->where('name', 'aZoho')->first();

    expect(DB::table('permissions_groups')->count())->toBe(1)
        ->and($group->lang_key)->toBe('aZoho::global.permissions_group')
        ->and(DB::table('permissions')->where('group_id', $group->id)->orderBy('key')->pluck('name', 'key')->all())
        ->toBe(['azoho_credit_notes' => 'Reconcile credit notes in aZoho', 'azoho_manage' => 'Manage aZoho', 'azoho_view' => 'View aZoho'])
        ->and(DB::table('permissions')->where('key', 'azoho_view')->value('lang_key'))->toBe('aZoho::global.permission_view')
        ->and(DB::table('role_permissions')->orderBy('permission')->get(['role_id', 'permission'])->map(fn ($r) => [(int) $r->role_id, $r->permission])->all())
        ->toBe([[1, Permissions::CREDIT_NOTES], [1, Permissions::MANAGE], [1, Permissions::VIEW]]);
});

it('adds the accountant\'s permission where the first migration ran before it existed, and takes only it away', function () {
    azohoCorePermissionTables();
    ($this->migration)()->up();
    DB::table('permissions')->where('key', Permissions::CREDIT_NOTES)->delete();
    DB::table('role_permissions')->where('permission', Permissions::CREDIT_NOTES)->delete();
    $later = require azohoPath('database/migrations/2026_12_21_100012_add_azoho_credit_note_permission.php');
    $later->up();

    expect(DB::table('role_permissions')->where(['role_id' => 1, 'permission' => Permissions::CREDIT_NOTES])->exists())->toBeTrue();

    $later->down();

    expect(DB::table('permissions')->orderBy('key')->pluck('key')->all())->toBe(['azoho_manage', 'azoho_view'])
        ->and(DB::table('role_permissions')->where('permission', Permissions::CREDIT_NOTES)->exists())->toBeFalse();
});

it('leaves other packages and other roles alone', function () {
    azohoCorePermissionTables();
    $other = DB::table('permissions_groups')->insertGetId(['name' => 'aFina', 'lang_key' => 'aFina::global.permissions_group']);
    DB::table('permissions')->insert(['name' => 'View aFina', 'key' => 'afina_view', 'group_id' => $other]);
    DB::table('role_permissions')->insert(['role_id' => 2, 'permission' => 'afina_view']);

    ($this->migration)()->up();
    ($this->migration)()->down();

    expect(DB::table('permissions')->pluck('key')->all())->toBe(['afina_view'])
        ->and(DB::table('permissions_groups')->pluck('name')->all())->toBe(['aFina'])
        ->and(DB::table('role_permissions')->pluck('permission')->all())->toBe(['afina_view']);
});

it('rethrows a permission insert failure that is not a race', function () {
    azohoCorePermissionTables();
    DB::statement("CREATE TRIGGER refuse_permission BEFORE INSERT ON permissions BEGIN SELECT RAISE(ABORT, 'refused'); END");

    expect(fn () => ($this->migration)()->up())->toThrow(QueryException::class, 'refused');
});

it('rethrows an administrator grant failure that is not a race', function () {
    azohoCorePermissionTables();
    DB::statement("CREATE TRIGGER refuse_grant BEFORE INSERT ON role_permissions BEGIN SELECT RAISE(ABORT, 'refused'); END");

    expect(fn () => ($this->migration)()->up())->toThrow(QueryException::class, 'refused');
});

it('counts a unique-key race on insert as done', function () {
    azohoCorePermissionTables();
    DB::statement('CREATE UNIQUE INDEX permissions_key ON permissions (key)');
    DB::statement('CREATE UNIQUE INDEX role_permissions_pair ON role_permissions (role_id, permission)');
    $raced = [];
    // A concurrent run inserts the row right after our existence check said it was missing.
    DB::listen(function ($query) use (&$raced) {
        if (!str_starts_with($query->sql, 'select exists') || in_array($query->bindings, $raced, true)) {
            return;
        }

        $raced[] = $query->bindings;

        if (str_contains($query->sql, '"role_permissions"')) {
            DB::table('role_permissions')->insert(['role_id' => $query->bindings[0], 'permission' => $query->bindings[1]]);
        } elseif (str_contains($query->sql, '"permissions"')) {
            DB::table('permissions')->insert(['name' => 'race', 'key' => $query->bindings[0]]);
        }
    });

    ($this->migration)()->up();

    expect(DB::table('permissions')->orderBy('key')->pluck('name', 'key')->all())->toBe(['azoho_credit_notes' => 'Reconcile credit notes in aZoho', 'azoho_manage' => 'Manage aZoho', 'azoho_view' => 'View aZoho'])
        ->and(DB::table('role_permissions')->count())->toBe(3);
});

it('repairs a renamed permission row instead of duplicating it', function () {
    azohoCorePermissionTables();
    DB::table('permissions')->insert(['name' => 'old', 'key' => 'azoho_view', 'disabled' => 1]);

    ($this->migration)()->up();

    $row = DB::table('permissions')->where('key', 'azoho_view')->first();

    expect(DB::table('permissions')->where('key', 'azoho_view')->count())->toBe(1)
        ->and($row->name)->toBe('View aZoho')
        ->and((int) $row->disabled)->toBe(0);
});

it('removes its permissions, grants and group on down', function () {
    azohoCorePermissionTables();
    ($this->migration)()->up();

    ($this->migration)()->down();

    expect(DB::table('permissions')->count())->toBe(0)
        ->and(DB::table('role_permissions')->count())->toBe(0)
        ->and(DB::table('permissions_groups')->count())->toBe(0);
});

it('has an English label for every permission and the group', function () {
    $messages = require azohoPath('lang/en/global.php');

    foreach ([...array_column(Permissions::ALL, 'lang_key'), Permissions::GROUP_LANG_KEY] as $key) {
        expect($messages)->toHaveKey(substr($key, strlen('aZoho::global.')));
    }
});
