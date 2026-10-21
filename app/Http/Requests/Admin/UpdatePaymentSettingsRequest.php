<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePaymentSettingsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'usd_uzs_rate' => [
                'required',
                'numeric',
                'gt:0',
                'decimal:0,4',
                'max:1000000',
            ],
            'usd_kzt_rate' => [
                'required',
                'numeric',
                'gt:0',
                'decimal:0,4',
                'max:1000000',
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'usd_uzs_rate.required' => __('messages.invalidExchangeRate'),
            'usd_uzs_rate.numeric' => __('messages.invalidExchangeRate'),
            'usd_uzs_rate.gt' => __('messages.invalidExchangeRate'),
            'usd_uzs_rate.decimal' => __('messages.invalidExchangeRate'),
            'usd_uzs_rate.max' => __('messages.invalidExchangeRate'),
            'usd_kzt_rate.required' => __('messages.invalidExchangeRate'),
            'usd_kzt_rate.numeric' => __('messages.invalidExchangeRate'),
            'usd_kzt_rate.gt' => __('messages.invalidExchangeRate'),
            'usd_kzt_rate.decimal' => __('messages.invalidExchangeRate'),
            'usd_kzt_rate.max' => __('messages.invalidExchangeRate'),
        ];
    }
}
