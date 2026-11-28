<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /free-months/{freeMonthGrant}/cancel — free months given by mistake.
 * App\Policies\FreeMonthGrantPolicy::cancel() decides who and when; the
 * reason is required so the customer's history says why.
 */
class CancelFreeMonthGrantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('cancel', $this->route('freeMonthGrant'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
