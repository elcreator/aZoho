<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who a manager request acts for and what that manager may do (§27). The identity is the
 * signed-in manager of the session; the permission is read from the stored role
 * (`user_attributes.role` → `role_permissions`), never from session flags, so the same check
 * works for task handlers that only know a user id.
 */
final class ManagerAccess
{
    /** @var \Closure(): int */
    private \Closure $currentUser;

    /** @param (callable(): int)|null $currentUser the signed-in manager id, 0 for none */
    public function __construct(?callable $currentUser = null)
    {
        $this->currentUser = $currentUser !== null ? \Closure::fromCallable($currentUser) : static function (): int {
            try {
                return function_exists('evo') ? (int) evo()->getLoginUserID('mgr') : 0;
            } catch (\Throwable) {
                return 0;
            }
        };
    }

    public function currentUserId(): int
    {
        return max(0, (int) ($this->currentUser)());
    }

    /** The name of a manager to keep with what they decided; null when the CMS has none. */
    public function name(int $userId): ?string
    {
        foreach (['user_attributes' => ['internalKey', 'fullname'], 'users' => ['id', 'username']] as $table => [$key, $column]) {
            $name = Schema::hasColumn($table, $column) ? trim((string) DB::table($table)->where($key, $userId)->value($column)) : '';

            if ($name !== '') {
                return mb_substr($name, 0, 100);
            }
        }

        return null;
    }

    public function allows(int $userId, string $permission): bool
    {
        if ($userId <= 0 || !Schema::hasTable('user_attributes') || !Schema::hasTable('role_permissions')) {
            return false;
        }

        $role = DB::table('user_attributes')->where('internalKey', $userId)->where('blocked', 0)->value('role');

        return $role !== null && (int) $role > 0
            && DB::table('role_permissions')->where('role_id', (int) $role)->where('permission', $permission)->exists();
    }

    /**
     * @return int the manager's user id
     * @throws ConnectionStateException FORBIDDEN without a signed-in manager or the permission
     */
    public function require(string $permission): int
    {
        $userId = $this->currentUserId();

        if (!$this->allows($userId, $permission)) {
            throw new ConnectionStateException(ConnectionStateException::FORBIDDEN, "The manager lacks the permission {$permission}.", ['permission' => $permission]);
        }

        return $userId;
    }
}
