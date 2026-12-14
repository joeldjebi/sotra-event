<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:100'],
            // Personnel (app pro) : exactement 8 chiffres ; spectateur : 8 caractères avec lettres et chiffres.
            'password' => ['required', 'string', 'confirmed', 'different:current_password', SetPasswordRequest::passwordRule()],
        ];
    }
}
