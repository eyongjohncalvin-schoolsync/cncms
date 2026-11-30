<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bill messages and branding (owner, 2026-11-30) — see
     * App\Support\BillBranding:
     *  - bill_note_receipt / bill_note_momo: the two standing warnings
     *    ("never pay without a receipt", "MoMo only to the number on this
     *    bill"), on by default.
     *  - bill_note_custom: the company's own short line (greetings, …),
     *    capped so it always fits the 3-per-A4 card.
     *  - bill_color_primary / bill_color_accent: null = taken from the logo.
     *  - bill_watermark: the logo faded behind each bill — off, very_light, light.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('bill_note_receipt')->default(true);
            $table->boolean('bill_note_momo')->default(true);
            $table->string('bill_note_custom', 90)->nullable();
            $table->string('bill_color_primary', 7)->nullable();
            $table->string('bill_color_accent', 7)->nullable();
            $table->string('bill_watermark', 16)->default('light');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['bill_note_receipt', 'bill_note_momo', 'bill_note_custom', 'bill_color_primary', 'bill_color_accent', 'bill_watermark']);
        });
    }
};
