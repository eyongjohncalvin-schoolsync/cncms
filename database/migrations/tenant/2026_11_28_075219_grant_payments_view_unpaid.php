<?php

declare(strict_types=1);

use App\Auth\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Not paid yet" (owner, 2026-11-28): who has not paid this month's bill,
 * live, before the next manuscript. Given to the roles that see the bills
 * (manuscripts.view), as in App\Auth\PermissionSplits; unticked in
 * Settings → Roles for anyone else.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleIds = DB::table('role_permissions')->where('permission', Permission::ManuscriptsView->value)->pluck('role_id')->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission' => Permission::PaymentsViewUnpaid->value]);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', Permission::PaymentsViewUnpaid->value)->delete();
    }
};
