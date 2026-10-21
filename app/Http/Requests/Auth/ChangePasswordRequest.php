<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_password' => [
                'required',
                'string',
                'max:128',
            ],

            'new_password' => [
                'required',
                'string',
                'min:8',
                'max:128',
            ],

            'password_confirmation' => [
                'required',
                'string',
                'max:128',
                'same:new_password',
            ],
        ];
    }
}
