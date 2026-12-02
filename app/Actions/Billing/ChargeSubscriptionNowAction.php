<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Models\BillingTransaction;
use App\Models\Tenant;
use App\Services\WompiService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ChargeSubscriptionNowAction
{
    public function __construct(
        protected WompiService $wompiService,
        protected ApplyBillingTransactionAction $applyTransactionAction
    ) {}

    /**
     * Charge a tenant immediately via Wompi to activate, renew, or change plan/cycle.
     *
     * @return array{
     *     success: bool,
     *     transaction_id: int,
     *     status: string,
     *     amount: int,
     *     message: string,
     *     tenant: Tenant
     * }
     * @throws ValidationException
     */
    public function execute(
        Tenant $tenant,
        string $planType,
        string $billingCycle,
        string $customerEmail
    ): array {
        if (empty($tenant->wompi_payment_source_id)) {
            throw ValidationException::withMessages([
                'payment_method' => 'Debes registrar una tarjeta en Wompi antes de realizar el pago.',
            ]);
        }

        $normalizedPlan = $planType === 'pro' ? 'pro' : 'basic';
        $normalizedCycle = $billingCycle === 'annual' ? 'annual' : 'monthly';

        if ($normalizedPlan === 'basic' && $tenant->normalizedPlanType() === 'pro') {
            $this->validateDowngradeToBasic($tenant);
        }

        $isUpgradeOrChange = $tenant->subscription_status === 'active'
            && ($normalizedPlan !== $tenant->normalizedPlanType() || $normalizedCycle !== ($tenant->isAnnual() ? 'annual' : 'monthly'));

        $purpose = $isUpgradeOrChange ? 'upgrade' : 'subscription';
        $amountCop = $tenant->calculateSubscriptionTotal($normalizedPlan, $normalizedCycle);
        $reference = 'GK-SUB-' . $tenant->id . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(4));

        $tx = BillingTransaction::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'reference' => $reference,
            'purpose' => $purpose,
            'plan_type' => $normalizedPlan,
            'billing_cycle' => $normalizedCycle,
            'amount' => $amountCop,
            'amount_in_cents' => $amountCop * 100,
            'currency' => 'COP',
            'status' => 'PENDING',
        ]);

        $wompiData = $this->wompiService->chargePaymentSource(
            $tenant->wompi_payment_source_id,
            $amountCop,
            $reference,
            $customerEmail,
            false
        );

        $tx = $this->applyTransactionAction->execute($tx, $wompiData);

        if ($tx->status === 'PENDING' && !empty($tx->wompi_transaction_id)) {
            sleep(2);
            $refreshedData = $this->wompiService->getTransaction($tx->wompi_transaction_id);
            if ($refreshedData !== null) {
                $tx = $this->applyTransactionAction->execute($tx, $refreshedData);
            }
        }

        $message = match ($tx->status) {
            'APPROVED' => '¡Pago aprobado con éxito! Tu suscripción quedó activa.',
            'PENDING' => 'Tu pago está siendo verificado por Wompi. En unos segundos confirmaremos el estado.',
            default => 'El pago no fue aprobado: ' . ($tx->status_message ?: $tx->status),
        };

        return [
            'success' => $tx->status === 'APPROVED' || $tx->status === 'PENDING',
            'transaction_id' => $tx->id,
            'status' => $tx->status,
            'amount' => $amountCop,
            'message' => $message,
            'tenant' => $tenant->fresh(),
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
