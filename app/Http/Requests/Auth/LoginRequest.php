<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Services\Auth\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone' => $this->normalizePhone(
                $this->input('phone'),
            ),

            'remember' => $this->boolean(
                'remember',
            ),
        ]);
    }

    public function rules(): array
    {
        return [
            'phone' => [
                'required',
                'string',
                'regex:/^\+[1-9]\d{7,14}$/',
            ],

            'password' => [
                'required',
                'string',
                'max:128',
            ],

            'remember' => [
                'boolean',
            ],
        ];
    }

    private function normalizePhone(
        mixed $phone,
    ): string {
        if (! is_string($phone)) {
            return '';
        }

        try {
            return app(PhoneNormalizer::class)->normalize($phone);
        } catch (InvalidArgumentException) {
            return '';
        }
    }
}
