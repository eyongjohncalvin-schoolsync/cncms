<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /bill-cancellations/{billCancellation}/reject —
 * App\Policies\BillCancellationPolicy enforces maker ≠ checker; this only
 * adds the data-shape rule.
 */
class RejectBillCancellationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('reject', $this->route('billCancellation'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
