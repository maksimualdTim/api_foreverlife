<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/** The registration form after a first Telegram sign-in: the phone comes from Telegram. */
final class TelegramRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $names = [];
        foreach (['first_name', 'last_name'] as $field) {
            $value = $this->input($field);
            $names[$field] = is_string($value) ? trim($value) : $value;
        }

        $this->merge($names);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'sponsor_id' => ['required', 'integer', 'min:1'],
            'agreement_accepted' => ['accepted'],
        ];
    }
}
