<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreWompiPaymentMethodRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->isSuperAdmin() || $user->currentRole() === 'owner');
    }

    /**
     * Get the validation rules that apply to the request.
     * Card number and CVC must never be sent to the backend.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'card_token' => ['required', 'string', 'max:255'],
            'acceptance_token' => ['required', 'string'],
            'accept_personal_auth' => ['required', 'string'],
            'card_brand' => ['required', 'string', 'max:30'],
            'card_last_four' => ['required', 'string', 'size:4'],
            'card_exp_month' => ['required', 'string', 'min:1', 'max:2'],
            'card_exp_year' => ['required', 'string', 'min:2', 'max:4'],
        ];
    }

    /**
     * Get custom error messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'card_token.required' => 'El token de la tarjeta generado por Wompi es obligatorio.',
            'acceptance_token.required' => 'Debes aceptar los términos y condiciones de Wompi.',
            'accept_personal_auth.required' => 'Debes aceptar la autorización de tratamiento de datos personales de Wompi.',
            'card_brand.required' => 'La franquicia de la tarjeta es obligatoria.',
            'card_last_four.required' => 'Los últimos 4 dígitos de la tarjeta son obligatorios.',
            'card_exp_month.required' => 'El mes de expiración es obligatorio.',
            'card_exp_year.required' => 'El año de expiración es obligatorio.',
        ];
    }
}
