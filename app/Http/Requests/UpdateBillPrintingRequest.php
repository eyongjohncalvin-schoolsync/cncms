<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Company;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBillPrintingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', Company::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'bill_template' => ['required', 'string', Rule::in(Company::BILL_TEMPLATES)],
            'bills_per_page' => ['required', 'integer', Rule::in(Company::BILLS_PER_PAGE_OPTIONS)],
            // Bill messages and branding (owner, 2026-11-30 — App\Support\BillBranding).
            'bill_note_receipt' => ['sometimes', 'boolean'],
            'bill_note_momo' => ['sometimes', 'boolean'],
            'bill_note_custom' => ['sometimes', 'nullable', 'string', 'max:'.Company::BILL_NOTE_MAX],
            'bill_color_primary' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'bill_color_accent' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'bill_watermark' => ['sometimes', 'string', Rule::in(Company::BILL_WATERMARKS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'bill_note_custom.max' => 'Keep the message to '.Company::BILL_NOTE_MAX.' characters so it fits on every bill.',
            'bill_color_primary.regex' => 'Choose a colour.',
            'bill_color_accent.regex' => 'Choose a colour.',
        ];
    }
}
