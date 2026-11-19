<?php

namespace App\Http\Requests;

use App\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ConfirmPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $sale = $this->route('sale');

        if (! $sale instanceof Sale || $this->user() === null) {
            return false;
        }

        return $this->user()->can('confirmPayment', $sale);
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if ($this->has('method') && is_string($this->input('method'))) {
            $merged['method'] = strtolower(trim($this->input('method')));
        }

        if ($this->has('amount_paid') && is_string($this->input('amount_paid'))) {
            $trimmedAmount = trim($this->input('amount_paid'));
            $merged['amount_paid'] = $trimmedAmount === '' ? null : $trimmedAmount;
        }

        if ($this->has('reference_number') && is_string($this->input('reference_number'))) {
            $trimmedRef = trim($this->input('reference_number'));
            $merged['reference_number'] = $trimmedRef === '' ? null : $trimmedRef;
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'method' => ['required', 'string', Rule::in(['cash', 'qris'])],
            'amount_paid' => [
                Rule::requiredIf(fn (): bool => $this->input('method') === 'cash'),
                'nullable',
                'numeric',
                'min:0',
                'max:9999999999.99',
            ],
            'reference_number' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'method.required' => 'Metode pembayaran wajib dipilih.',
            'method.in' => 'Metode pembayaran harus Tunai atau QRIS.',
            'amount_paid.required' => 'Nominal uang tunai diterima wajib diisi.',
            'amount_paid.numeric' => 'Nominal uang tunai harus berupa angka yang valid.',
            'amount_paid.min' => 'Nominal uang tunai tidak boleh bernilai negatif.',
            'amount_paid.max' => 'Nominal uang tunai melebihi batas maksimum sistem.',
            'reference_number.max' => 'Nomor referensi QRIS maksimal 100 karakter.',
        ];
    }
}
