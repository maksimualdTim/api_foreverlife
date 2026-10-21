<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Services\Auth\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $rawPhone = $this->input('phone');
        $phone = '';

        if (is_string($rawPhone)) {
            try {
                $phone = app(PhoneNormalizer::class)->normalize(trim($rawPhone));
            } catch (\InvalidArgumentException) {
                // Invalid numbers must fail validation, including syntactically valid E.164 values.
            }
        }

        $names = [];
        foreach (['first_name', 'last_name'] as $field) {
            $value = $this->input($field);
            $names[$field] = is_string($value) ? trim($value) : $value;
        }

        $this->merge([...$names, 'phone' => $phone]);
    }

    public function rules(): array
    {
        return [
            'first_name' => [
                'required',
                'string',
                'max:50',
            ],

            'last_name' => [
                'required',
                'string',
                'max:50',
            ],

            'phone' => [
                'required',
                'string',
                'regex:/^\+[1-9]\d{7,14}$/',
            ],

            'sponsor_id' => [
                'required',
                'integer',
                'min:1',
            ],

            'password' => [
                'required',
                'confirmed',
                Password::min(8),
                'max:128',
            ],

            'agreement_accepted' => [
                'accepted',
            ],
        ];
    }
}
