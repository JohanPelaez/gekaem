<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SuperAdminWompiPseTestRequest extends FormRequest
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
            'user_type' => ['required', 'in:0,1'],
            'user_legal_id_type' => ['required', 'string', 'in:CC,NIT,CE'],
            'user_legal_id' => ['required', 'string', 'min:4', 'max:30'],
            'financial_institution_code' => ['required', 'string', 'max:20'],
            'phone_number' => ['required', 'string', 'min:7', 'max:25'],
            'full_name' => ['required', 'string', 'min:3', 'max:150'],
            'acceptance_token' => ['required', 'string'],
            'accept_personal_auth' => ['required', 'string'],
        ];
    }
}
