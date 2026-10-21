<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Services\Auth\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;

final class PasswordRecoveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $phone = '';
        if (is_string($this->input('phone'))) {
            try {
                $phone = app(PhoneNormalizer::class)->normalize($this->input('phone'));
            } catch (\InvalidArgumentException) {
            }
        }
        $this->merge(['phone' => $phone]);
    }

    public function rules(): array
    {
        return ['phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/']];
    }
}
