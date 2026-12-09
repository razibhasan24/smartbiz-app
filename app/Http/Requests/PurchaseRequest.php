<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('purchase.create');
    }

    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'doc_date' => ['required', 'date'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'use_advance' => ['nullable', 'numeric', 'min:0'],
            'payments.*.account' => ['required', 'integer', 'exists:accounts,id'],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
            'emi.enabled' => ['nullable', 'boolean'],
            'emi.installments' => ['required_if:emi.enabled,true', 'integer', 'between:2,120'],
            'emi.annual_rate' => ['required_if:emi.enabled,true', 'numeric', 'between:0,100'],
            'emi.type' => ['required_if:emi.enabled,true', 'in:flat,reducing'],
            'emi.interval_months' => ['nullable', 'integer', 'between:1,12'],
            'emi.first_due' => ['required_if:emi.enabled,true', 'date', 'after_or_equal:today'],
            'emi.bank_account_id' => ['required_if:emi.enabled,true', 'integer', 'exists:accounts,id'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.variation_id' => ['required', 'integer', 'exists:variations,id'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.tax_rate' => ['nullable', 'numeric', 'between:0,100'],
        ];
    }
}
