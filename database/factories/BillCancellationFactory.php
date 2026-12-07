<?php

namespace Database\Factories;

use App\Models\BillCancellation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BillCancellation>
 */
class BillCancellationFactory extends Factory
{
    protected $model = BillCancellation::class;

    /**
     * An approved cancellation of one month's whole bill.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => CustomerFactory::new(),
            'from_period' => '2026-12',
            'to_period' => '2026-12',
            'amount' => null,
            'total' => '2500.00',
            'reason' => 'Told at connection their bill starts later',
            'status' => BillCancellation::STATUS_APPROVED,
            'requested_by' => 1,
        ];
    }

    public function pending(): static
    {
        return $this->state(['status' => BillCancellation::STATUS_PENDING_APPROVAL]);
    }

    /** Part of one month's bill. */
    public function partial(string $amount): static
    {
        return $this->state(['amount' => $amount, 'total' => $amount]);
    }
}
