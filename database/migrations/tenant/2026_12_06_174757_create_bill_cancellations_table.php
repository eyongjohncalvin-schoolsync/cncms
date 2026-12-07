<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelling a customer's bill (owner, 2026-12-06): a bill sent out by
 * mistake — e.g. a customer told at connection their bill starts in
 * January, but billed from December — is cancelled in full (one or more
 * months: "bill them from January / February") or in part (one month, an
 * amount), approved by someone else under the arrears adjustments'
 * second-approval threshold.
 *
 *  - bill_cancellations — one request: months `from_period`..`to_period`,
 *    `amount` per month (null = the whole bill). The billing engine reads
 *    approved ones statelessly, like free months (FreeMonthPlan).
 *  - manuscripts.cancelled_value — what was cancelled off that month's
 *    bill: the bill shows CORRECTED, and the month's charge (`bill`, the
 *    collectors' target) is already net of it.
 *  - manuscripts.needs_resend — a bill already sent that a cancellation
 *    changed: it goes back on the "not sent" lists until sent again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_cancellations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('from_period', 7);
            $table->string('to_period', 7);
            // Per month; null = the whole bill of every month in the range.
            $table->decimal('amount', 12, 2)->nullable();
            // What the request takes off, worked out when it was asked — the
            // figure the approver sees and the second-approval threshold reads.
            $table->decimal('total', 12, 2);
            $table->text('reason');
            $table->string('status', 30);
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->unsignedBigInteger('second_approved_by')->nullable();
            $table->timestampTz('second_approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestampsTz();

            $table->index(['customer_id', 'status']);
            $table->index('status');
        });

        DB::statement("ALTER TABLE bill_cancellations ADD CONSTRAINT bill_cancellations_status_check CHECK (status IN ('pending_approval', 'pending_second_approval', 'approved', 'rejected'))");
        DB::statement('ALTER TABLE bill_cancellations ADD CONSTRAINT bill_cancellations_range_check CHECK (from_period <= to_period)');
        DB::statement('ALTER TABLE bill_cancellations ADD CONSTRAINT bill_cancellations_partial_check CHECK (amount IS NULL OR (amount > 0 AND from_period = to_period))');

        Schema::table('manuscripts', function (Blueprint $table): void {
            $table->decimal('cancelled_value', 12, 2)->default(0);
            $table->boolean('needs_resend')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('manuscripts', function (Blueprint $table): void {
            $table->dropColumn(['cancelled_value', 'needs_resend']);
        });

        Schema::dropIfExists('bill_cancellations');
    }
};
