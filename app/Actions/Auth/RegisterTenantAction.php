<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\Tenant;
use App\Models\User;
use App\Services\WompiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegisterTenantAction
{
    public function __construct(
        protected WompiService $wompiService
    ) {}

    /**
     * Register a new Tenant with default settings, create the owner User,
     * optionally register a Wompi CARD payment source atomically without charging today,
     * seed default workflow/stages/statuses, and link the owner.
     *
     * @param array{
     *     owner_name: string,
     *     workshop_name: string,
     *     email: string,
     *     password: string,
     *     plan?: string|null,
     *     plan_type?: string|null,
     *     billing_cycle?: string|null,
     *     card_token?: string|null,
     *     acceptance_token?: string|null,
     *     accept_personal_auth?: string|null,
     *     card_brand?: string|null,
     *     card_last_four?: string|null,
     *     card_exp_month?: string|null,
     *     card_exp_year?: string|null
     * } $data
     * @return array{0: User, 1: Tenant}
     * @throws ValidationException
     */
    public function execute(array $data): array
    {
        return DB::transaction(function () use ($data): array {
            $rawPlan = $data['plan_type'] ?? $data['plan'] ?? 'basic';
            $planType = $rawPlan === 'pro' ? 'pro' : 'basic';
            $billingCycle = ($data['billing_cycle'] ?? 'monthly') === 'annual' ? 'annual' : 'monthly';
            $isPro = $planType === 'pro';

            $workshopName = trim($data['workshop_name']);
            $baseSlug = Str::slug($workshopName);
            if (empty($baseSlug)) {
                $baseSlug = 'taller';
            }

            $slug = $baseSlug . '-' . Str::lower(Str::random(4));
            while (Tenant::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . Str::lower(Str::random(4));
            }

            $trialEnds = now()->addDays(15);
            $ownerEmail = Str::lower(trim($data['email']));

            $settings = [
                'currency' => 'COP',
                'parallel_workers' => $isPro ? 3 : 1,
                'workdays' => [1, 2, 3, 4, 5, 6],
                'plan' => $planType,
                'plan_name' => $isPro ? 'Plan Profesional' : 'Plan Básico',
                'billing_cycle' => $billingCycle,
                'trial_ends_at' => $trialEnds->toIso8601String(),
                'trial_active' => true,
            ];

            /** @var Tenant $tenant */
            $tenant = Tenant::create([
                'name' => $workshopName,
                'slug' => $slug,
                'email' => $ownerEmail,
                'daily_productive_minutes' => 480,
                'default_buffer_percent' => 20,
                'settings' => $settings,
                'trial_ends_at' => $trialEnds,
                'subscription_status' => 'trialing',
                'plan_type' => $planType,
                'billing_cycle' => $billingCycle,
                'extra_ceo_seats' => 0,
                'extra_worker_seats' => 0,
                'extra_workflows' => 0,
                'paid_seats' => $isPro ? 4 : 1,
                'payment_gateway' => 'wompi',
                'payment_retry_count' => 0,
            ]);

            // Inicializar estados Kanban, Flujo de producción y Unidades de medida
            Tenant::ensureDefaultData($tenant->id);

            /** @var User $user */
            $user = User::create([
                'name' => trim($data['owner_name']),
                'email' => $ownerEmail,
                'password' => Hash::make($data['password']),
                'is_super_admin' => false,
                'current_tenant_id' => $tenant->id,
            ]);

            $user->tenants()->attach($tenant->id, [
                'role' => 'owner',
            ]);

            // Si el usuario optó por registrar tarjeta durante el registro, crear el payment_source en Wompi atómicamente (sin cobrar hoy)
            if (!empty($data['card_token'])) {
                try {
                    $source = $this->wompiService->createPaymentSource(
                        (string) $data['card_token'],
                        $ownerEmail,
                        (string) ($data['acceptance_token'] ?? ''),
                        (string) ($data['accept_personal_auth'] ?? '')
                    );
                } catch (\Throwable $e) {
                    throw ValidationException::withMessages([
                        'card_token' => 'No pudimos registrar tu tarjeta en Wompi: ' . $e->getMessage(),
                    ]);
                }

                $paymentSourceId = (string) $source['id'];
                $cardBrand = strtoupper(trim((string) ($data['card_brand'] ?? 'CARD')));
                $rawLastFour = (string) ($data['card_last_four'] ?? '');
                $cardLastFour = substr(preg_replace('/\D/', '', $rawLastFour) ?: $rawLastFour, -4);
                $rawExpMonth = (string) ($data['card_exp_month'] ?? '');
                $cardExpMonth = str_pad(preg_replace('/\D/', '', $rawExpMonth) ?: $rawExpMonth, 2, '0', STR_PAD_LEFT);
                $rawExpYear = (string) ($data['card_exp_year'] ?? '');
                $cardExpYear = preg_replace('/\D/', '', $rawExpYear) ?: $rawExpYear;

                $tenant->update([
                    'wompi_payment_source_id' => $paymentSourceId,
                    'payment_method_token' => $paymentSourceId,
                    'payment_gateway' => 'wompi',
                    'card_brand' => $cardBrand,
                    'card_last_four' => $cardLastFour,
                    'card_exp_month' => $cardExpMonth,
                    'card_exp_year' => $cardExpYear,
                ]);
            }

            return [$user, $tenant];
        });
    }
}
