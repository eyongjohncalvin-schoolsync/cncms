<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Customer;
use App\Support\CameroonPhone;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The add-customer form's live preview of its "Installation & first
 * payment" section (docs/plans/installation-and-promotions.md, phase 2) —
 * the same fields as StoreCustomerRequest, all optional, nothing written.
 */
class PreviewCustomerInstallationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Customer::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:50'],
            'phone' => CameroonPhone::rules(required: false),
            'services' => ['nullable', 'array'],
            'services.*.service_uuid' => ['required', 'uuid'],
            'services.*.service_variant_uuid' => ['nullable', 'uuid'],
            'services.*.price' => ['required', 'numeric', 'gte:0', 'max:999999999.99', 'decimal:0,2'],
            ...StoreCustomerRequest::installationRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['phone.regex' => CameroonPhone::INPUT_MESSAGE];
    }
}
