<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Blank bills (owner, 2026-11-30): bills with no customer printed on
     * them, for agents who meet a real customer not yet in the system. One
     * row per print run: the month, optional zone, how many, and the serial
     * range (BL-{year}-{first}..{last}, from document_counters series 'BL')
     * so the office can see how many blank bills went to the field.
     *
     * `printed_by` is a cross-schema FK into public.users, added with a raw
     * statement like bill_batches.generated_by.
     */
    public function up(): void
    {
        Schema::create('blank_bill_prints', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->string('period', 7);
            $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedSmallInteger('serial_year');
            $table->unsignedInteger('first_number');
            $table->unsignedInteger('last_number');
            $table->unsignedTinyInteger('density');
            $table->decimal('price', 12, 2)->nullable();
            $table->unsignedBigInteger('printed_by')->nullable();
            $table->timestamps();

            $table->index(['period', 'created_at'], 'idx_blank_bill_prints_period');
        });

        DB::statement('ALTER TABLE blank_bill_prints ADD CONSTRAINT blank_bill_prints_printed_by_foreign FOREIGN KEY (printed_by) REFERENCES public.users(id) ON DELETE SET NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('blank_bill_prints');
    }
};
