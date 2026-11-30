<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Notifications go quiet once their cause is dealt with (owner,
     * 2026-11-30: "the notification system is very noisy"). When the thing a
     * notification is about is decided — a voucher approved, a complaint
     * resolved, a run published — every notification about it gets
     * `resolved_at`, and counts as read and acknowledged for everyone
     * (App\Services\NotificationService::resolveSource()).
     */
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->timestampTz('resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('resolved_at');
        });
    }
};
