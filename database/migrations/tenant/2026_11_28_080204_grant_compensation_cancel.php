<?php

declare(strict_types=1);

use App\Auth\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling free months given by mistake (owner, 2026-11-28). Given to the
 * roles that approve free months (compensation.approve), as in
 * App\Auth\PermissionSplits; unticked in Settings → Roles for anyone else.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleIds = DB::table('role_permissions')->where('permission', Permission::CompensationApprove->value)->pluck('role_id')->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission' => Permission::CompensationCancel->value]);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', Permission::CompensationCancel->value)->delete();
    }
};
