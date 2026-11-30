<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\BlankBillPrint;
use App\Models\Branch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BlankBillPrint>
 */
class BlankBillPrintFactory extends Factory
{
    protected $model = BlankBillPrint::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $first = fake()->numberBetween(1, 5000);
        $quantity = fake()->numberBetween(1, 40);

        return [
            'period' => now()->format('Y-m'),
            'zone_id' => null,
            'branch_id' => fn (): ?int => Branch::headquartersId(),
            'quantity' => $quantity,
            'serial_year' => (int) now()->format('Y'),
            'first_number' => $first,
            'last_number' => $first + $quantity - 1,
            'density' => 3,
            'price' => '2500.00',
            'printed_by' => null,
        ];
    }
}
