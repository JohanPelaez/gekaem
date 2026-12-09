<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InitiatePsePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->isSuperAdmin() || $user->currentRole() === 'owner');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purpose' => ['required', 'string', 'in:subscription,renewal,upgrade,addon'],
            'plan_type' => ['nullable', 'string', 'in:basic,pro'],
            'billing_cycle' => ['nullable', 'string', 'in:monthly,annual'],
            'addon_type' => ['nullable', 'string', 'in:ceo,worker,workflow', 'required_if:purpose,addon'],
            'addon_quantity' => ['nullable', 'integer', 'min:1', 'max:20'],
            'user_type' => ['required', 'in:0,1'],
            'user_legal_id_type' => ['required', 'string', 'in:CC,NIT,CE'],
            'user_legal_id' => ['required', 'string', 'min:4', 'max:20'],
            'financial_institution_code' => ['required', 'string', 'max:20'],
            'phone_number' => ['required', 'string', 'min:7', 'max:15'],
            'full_name' => ['required', 'string', 'min:3', 'max:120'],
            'acceptance_token' => ['required', 'string'],
            'accept_personal_auth' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'financial_institution_code.required' => 'Selecciona tu banco o entidad financiera.',
            'user_legal_id.required' => 'Ingresa tu número de documento.',
            'user_legal_id.min' => 'El número de documento debe tener al menos 4 caracteres.',
            'phone_number.required' => 'Ingresa un número de celular de contacto.',
            'full_name.required' => 'Ingresa el nombre completo del pagador.',
            'acceptance_token.required' => 'Debes aceptar los términos y condiciones de Wompi.',
            'accept_personal_auth.required' => 'Debes aceptar la autorización de tratamiento de datos personales.',
        ];
    }
}
