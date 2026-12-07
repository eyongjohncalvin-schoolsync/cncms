<?php

declare(strict_types=1);

use App\Auth\PermissionSplits;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling a bill sent by mistake (owner, 2026-12-06). Each new
 * permission goes to the roles holding the one it comes from
 * (App\Auth\PermissionSplits), so nobody gains or loses anything today;
 * unticked in Settings → Roles for anyone else.
 */
return new class extends Migration
{
    private const array PERMISSIONS = ['bills.cancel_request', 'bills.cancel_approve', 'bills.cancel_approve_final'];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            $roleIds = DB::table('role_permissions')->whereIn('permission', PermissionSplits::FROM[$permission])->pluck('role_id')->unique();

            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission' => $permission]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', self::PERMISSIONS)->delete();
    }
};
