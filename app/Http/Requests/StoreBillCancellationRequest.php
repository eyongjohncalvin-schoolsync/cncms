<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\BillCancellation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /customers/{customer}/bill-cancellations — cancel the whole bill of
 * from_period..to_period ("bill them from the month after"), or `amount`
 * off one month (type = partial). Which months are open, overlaps and what
 * the months charge are App\Services\BillCancellationService's to check.
 */
class StoreBillCancellationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', BillCancellation::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $period = ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

        return [
            'type' => ['required', 'in:full,partial'],
            'from_period' => $period,
            // A partial cancellation is one month: to_period is from_period.
            'to_period' => ['required_if:type,full', 'nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'amount' => ['required_if:type,partial', 'nullable', 'numeric', 'gt:0', 'max:999999999.99', 'decimal:0,2'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to_period.required_if' => 'Choose the last month to cancel.',
            'amount.required_if' => 'Say how much of the bill to cancel.',
        ];
    }
}
