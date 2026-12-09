<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Models\BillingTransaction;
use App\Models\Tenant;
use App\Services\WompiService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class InitiatePsePaymentAction
{
    public function __construct(
        protected WompiService $wompiService
    ) {}

    /**
     * Create a PSE BillingTransaction in Wompi and resolve the bank async redirect URL.
     *
     * @param array<string, mixed> $validated
     * @return array{
     *     transaction_id: int,
     *     wompi_transaction_id: string,
     *     async_payment_url: string
     * }
     * @throws ValidationException|RuntimeException
     */
    public function execute(Tenant $tenant, array $validated, string $customerEmail): array
    {
        $purpose = (string) $validated['purpose'];
        $targetPlan = null;
        $targetCycle = ($validated['billing_cycle'] ?? ($tenant->isAnnual() ? 'annual' : 'monthly')) === 'annual'
            ? 'annual'
            : 'monthly';
        $addonType = null;
        $addonQuantity = 1;

        if ($purpose === 'addon') {
            $addonType = (string) ($validated['addon_type'] ?? '');
            if (!in_array($addonType, ['ceo', 'worker', 'workflow'], true)) {
                throw ValidationException::withMessages([
                    'addon_type' => 'Selecciona un tipo de adicional válido.',
                ]);
            }

            $addonQuantity = max(1, min(20, (int) ($validated['addon_quantity'] ?? 1)));
            // Use active tenant billing cycle for addon pricing
            $targetCycle = $tenant->isAnnual() ? 'annual' : 'monthly';
            $priceField = $targetCycle === 'annual' ? 'annual_price' : 'monthly_price';
            $unitPrice = (int) config("plans.addons.{$addonType}.{$priceField}", 0);

            if ($unitPrice <= 0) {
                throw new RuntimeException('No se encontró una tarifa válida para el adicional seleccionado.');
            }

            $amountCop = $unitPrice * $addonQuantity;
            $addonLabel = match ($addonType) {
                'ceo' => 'CEO',
                'worker' => 'Operario',
                default => 'Flujo',
            };
            $description = "gipPyme Adicional {$addonQuantity}x {$addonLabel}";
        } else {
            $targetPlan = ($validated['plan_type'] ?? $tenant->normalizedPlanType()) === 'pro' ? 'pro' : 'basic';

            if ($targetPlan === 'basic' && $tenant->normalizedPlanType() === 'pro') {
                $this->validateDowngradeToBasic($tenant);
            }

            $amountCop = $tenant->calculateSubscriptionTotal($targetPlan, $targetCycle);
            $planLabel = $targetPlan === 'pro' ? 'Plan Profesional' : 'Plan Basico';
            $cycleLabel = $targetCycle === 'annual' ? 'Anual' : 'Mensual';
            $description = "gipPyme {$planLabel} {$cycleLabel}";
        }

        $reference = 'GIP-PSE-' . $tenant->id . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(5));

        $tx = BillingTransaction::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'reference' => $reference,
            'purpose' => $purpose,
            'payment_method_type' => 'PSE',
            'plan_type' => $targetPlan,
            'billing_cycle' => $targetCycle,
            'addon_type' => $addonType,
            'addon_quantity' => $addonQuantity,
            'amount' => $amountCop,
            'amount_in_cents' => $amountCop * 100,
            'currency' => 'COP',
            'status' => 'PENDING',
        ]);

        try {
            $wompiData = $this->wompiService->createPseTransaction([
                'acceptance_token' => (string) $validated['acceptance_token'],
                'accept_personal_auth' => (string) $validated['accept_personal_auth'],
                'amount_cop' => $amountCop,
                'customer_email' => $customerEmail,
                'reference' => $reference,
                'redirect_url' => route('billing.wompi.callback'),
                'user_type' => (int) $validated['user_type'],
                'user_legal_id_type' => (string) $validated['user_legal_id_type'],
                'user_legal_id' => (string) $validated['user_legal_id'],
                'financial_institution_code' => (string) $validated['financial_institution_code'],
                'payment_description' => $description,
                'phone_number' => (string) $validated['phone_number'],
                'full_name' => (string) $validated['full_name'],
            ]);
        } catch (\Throwable $e) {
            $tx->update([
                'status' => 'ERROR',
                'status_message' => Str::limit($e->getMessage(), 240),
            ]);

            throw $e;
        }

        $wompiTxId = (string) ($wompiData['id'] ?? '');
        $tx->update([
            'wompi_transaction_id' => $wompiTxId,
            'raw_payload' => $wompiData,
        ]);

        $asyncUrl = $this->wompiService->resolvePseAsyncPaymentUrl($wompiTxId, $wompiData);

        if ($asyncUrl === null || $asyncUrl === '') {
            $tx->update([
                'status' => 'ERROR',
                'status_message' => 'El banco no respondió con el enlace de pago PSE a tiempo. Por favor intenta nuevamente.',
            ]);

            throw new RuntimeException('No fue posible obtener el enlace de redirección de tu banco en PSE. Por favor intenta nuevamente o elige otro banco.');
        }

        return [
            'transaction_id' => $tx->id,
            'wompi_transaction_id' => $wompiTxId,
            'async_payment_url' => $asyncUrl,
        ];
    }

    /**
     * Ensure tenant quotas fit within Basic plan + addons before downgrading.
     *
     * @throws ValidationException
     */
    protected function validateDowngradeToBasic(Tenant $tenant): void
    {
        $basicLimits = config('plans.plans.basic.limits', ['ceo' => 1, 'worker' => 0, 'workflows' => 2]);

        $maxCeo = (int) ($basicLimits['ceo'] ?? 1) + (int) ($tenant->extra_ceo_seats ?? 0);
        $maxWorker = (int) ($basicLimits['worker'] ?? 0) + (int) ($tenant->extra_worker_seats ?? 0);
        $maxWorkflow = (int) ($basicLimits['workflows'] ?? 2) + (int) ($tenant->extra_workflows ?? 0);

        $issues = [];

        if ($tenant->usedWorkerSeats() > $maxWorker) {
            $issues[] = "Tienes {$tenant->usedWorkerSeats()} usuario(s) Operario activo(s) y en Plan Básico tu cupo sería {$maxWorker}.";
        }
        if ($tenant->usedWorkflowsCount() > $maxWorkflow) {
            $issues[] = "Tienes {$tenant->usedWorkflowsCount()} flujo(s) de trabajo activo(s) y en Plan Básico tu cupo sería {$maxWorkflow}.";
        }
        if ($tenant->usedCeoSeats() > $maxCeo) {
            $issues[] = "Tienes {$tenant->usedCeoSeats()} usuario(s) CEO activo(s) y en Plan Básico tu cupo sería {$maxCeo}.";
        }

        if ($issues !== []) {
            throw ValidationException::withMessages([
                'plan_type' => implode(' ', $issues),
            ]);
        }
    }
}
