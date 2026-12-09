<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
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
     * Raw card numbers and CVC are strictly forbidden on the backend (PCI-DSS).
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'owner_name' => ['required', 'string', 'max:150'],
            'workshop_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'plan_type' => ['nullable', 'string', 'in:basic,pro'],
            'plan' => ['nullable', 'string', 'in:basic,pro,standard'],
            'billing_cycle' => ['nullable', 'string', 'in:monthly,annual'],
            'card_token' => ['nullable', 'string', 'max:255'],
            'acceptance_token' => ['required_with:card_token', 'nullable', 'string'],
            'accept_personal_auth' => ['required_with:card_token', 'nullable', 'string'],
            'card_brand' => ['required_with:card_token', 'nullable', 'string', 'max:50'],
            'card_last_four' => ['required_with:card_token', 'nullable', 'digits:4'],
            'card_exp_month' => ['required_with:card_token', 'nullable', 'string', 'max:2'],
            'card_exp_year' => ['required_with:card_token', 'nullable', 'string', 'max:4'],
        ];
    }

    /**
     * Custom messages for validation errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'owner_name.required' => 'El nombre del propietario o dueño es obligatorio.',
            'workshop_name.required' => 'El nombre del taller o negocio es obligatorio.',
            'email.required' => 'El correo electrónico es obligatorio.',
            'email.email' => 'Ingresa un correo electrónico válido.',
            'email.unique' => 'Este correo electrónico ya se encuentra registrado.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
            'acceptance_token.required_with' => 'Debes aceptar los términos y condiciones de Wompi para registrar tu tarjeta.',
            'accept_personal_auth.required_with' => 'Debes aceptar la autorización de datos personales de Wompi para registrar tu tarjeta.',
            'card_brand.required_with' => 'La franquicia de la tarjeta es obligatoria.',
            'card_last_four.required_with' => 'Los últimos 4 dígitos de la tarjeta son obligatorios.',
            'card_last_four.digits' => 'Los últimos 4 dígitos de la tarjeta deben ser numéricos.',
            'card_exp_month.required_with' => 'El mes de expiración de la tarjeta es obligatorio.',
            'card_exp_year.required_with' => 'El año de expiración de la tarjeta es obligatorio.',
        ];
    }
}
