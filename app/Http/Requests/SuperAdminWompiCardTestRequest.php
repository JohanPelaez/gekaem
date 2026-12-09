<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SuperAdminWompiCardTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->isSuperAdmin() || (($user->role ?? null) === 'super_admin'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'card_token' => ['required', 'string', 'max:255'],
            'acceptance_token' => ['required', 'string'],
            'accept_personal_auth' => ['required', 'string'],
            'card_brand' => ['nullable', 'string', 'max:50'],
            'card_last_four' => ['nullable', 'string', 'max:4'],
        ];
    }
}
