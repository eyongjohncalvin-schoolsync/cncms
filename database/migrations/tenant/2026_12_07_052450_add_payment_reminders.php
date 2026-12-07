<?php

use App\Auth\PermissionSplits;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment reminders from "Not paid yet" (owner, 2026-12-07): a friendly
 * WhatsApp reminder to customers who have not paid, or paid part of, a
 * month's bill. Each one is a `messages` row (type payment_reminder):
 *
 *  - messages.sent_by — who sent it ("Reminded 2 Dec by Kelvin");
 *  - messages.period — the bill month it reminds about, so a customer
 *    already reminded about this month is shown as such.
 *
 * payments.send_reminder goes to the roles that see "Not paid yet"
 * (App\Auth\PermissionSplits); unticked in Settings → Roles for anyone else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->string('period', 7)->nullable();
            $table->index(['type', 'period', 'customer_id'], 'idx_messages_type_period_customer');
        });

        $roleIds = DB::table('role_permissions')->whereIn('permission', PermissionSplits::FROM['payments.send_reminder'])->pluck('role_id')->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission' => 'payments.send_reminder']);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'payments.send_reminder')->delete();

        Schema::table('messages', function (Blueprint $table): void {
            $table->dropIndex('idx_messages_type_period_customer');
            $table->dropColumn(['sent_by', 'period']);
        });
    }
};
