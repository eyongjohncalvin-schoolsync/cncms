<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The day of the month a bill must be paid by (owner, 2026-11-30: it was
     * hard-coded to the 5th). Printed on bills ("Pay before"), used in the
     * bill reminder message, and the day after it customers above the
     * arrears threshold become eligible for disconnection. 1–28 so it exists
     * in every month.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedTinyInteger('payment_deadline_day')->default(5);
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('payment_deadline_day');
        });
    }
};
