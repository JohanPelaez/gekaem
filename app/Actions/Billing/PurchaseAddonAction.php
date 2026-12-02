<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Models\BillingTransaction;
use App\Models\Tenant;
use App\Services\WompiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseAddonAction
{
    public function __construct(
        protected WompiService $wompiService,
        protected ApplyBillingTransactionAction $applyTransactionAction
    ) {}

    /**
     * Purchase an extra addon (ceo, worker, or workflow) for the given tenant via Wompi.
     *
     * @return array{
     *     success: bool,
     *     charged_immediately: bool,
     *     transaction_id: int|null,
     *     status: string,
     *     amount: int,
     *     message: string,
     *     tenant: Tenant
     * }
     */
    public function execute(
        Tenant $tenant,
        string $addonType,
        int $quantity = 1,
        ?string $billingCycle = null,
        ?string $customerEmail = null
    ): array {
        $cycle = ($billingCycle ?? ($tenant->billing_cycle ?: 'monthly')) === 'annual' ? 'annual' : 'monthly';
        $priceField = $cycle === 'annual' ? 'annual_price' : 'monthly_price';

        /** @var array<string, mixed> $addonConfig */
        $addonConfig = config("plans.addons.{$addonType}", []);
        $addonName = (string) ($addonConfig['name'] ?? ucfirst($addonType));
        $unitPrice = (int) ($addonConfig[$priceField] ?? 15000);
        $totalAmount = $unitPrice * $quantity;
        $formattedTotal = '$' . number_format($totalAmount, 0, ',', '.');
        $cycleLabel = $cycle === 'annual' ? 'anual' : 'mensual';

        $column = match ($addonType) {
            'ceo' => 'extra_ceo_seats',
            'worker' => 'extra_worker_seats',
            'workflow' => 'extra_workflows',
            default => throw new \InvalidArgumentException("Tipo de adicional no válido: {$addonType}"),
        };

        $isActiveTrial = $tenant->subscription_status === 'trialing' && !$tenant->isTrialExpired();

        if ($isActiveTrial) {
            DB::transaction(function () use ($tenant, $column, $addonType, $quantity): void {
                $tenant->increment($column, $quantity);
                if (in_array($addonType, ['ceo', 'worker'], true)) {
                    $tenant->increment('paid_seats', $quantity);
                }
            });

            return [
                'success' => true,
                'charged_immediately' => false,
                'transaction_id' => null,
                'status' => 'APPROVED',
                'amount' => $totalAmount,
                'message' => "¡Adicional activado! Se agregó {$quantity} × {$addonName} a tu taller. "
                    . "Como estás en periodo de prueba gratis con tarjeta registrada, no se realizó cobro hoy: {$formattedTotal} COP ({$cycleLabel}) se sumarán a tu renovación al terminar los 15 días.",
                'tenant' => $tenant->fresh(),
            ];
        }

        $email = $customerEmail ?: $this->resolveTenantEmail($tenant);
        $reference = 'GK-ADD-' . $tenant->id . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(4));

        $tx = BillingTransaction::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'reference' => $reference,
            'purpose' => 'addon',
            'plan_type' => $tenant->normalizedPlanType(),
            'billing_cycle' => $cycle,
            'addon_type' => $addonType,
            'addon_quantity' => $quantity,
            'amount' => $totalAmount,
            'amount_in_cents' => $totalAmount * 100,
            'currency' => 'COP',
            'status' => 'PENDING',
        ]);

        $wompiData = $this->wompiService->chargePaymentSource(
            (string) $tenant->wompi_payment_source_id,
            $totalAmount,
            $reference,
            $email,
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
            'APPROVED' => "¡Compra exitosa! Se procesó el cobro de {$formattedTotal} COP en Wompi y se habilitó {$quantity} × {$addonName} de inmediato.",
            'PENDING' => "Tu compra de {$quantity} × {$addonName} ({$formattedTotal} COP) está en verificación con Wompi. En unos segundos se habilitará el cupo.",
            default => 'El cobro del adicional fue rechazado por Wompi: ' . ($tx->status_message ?: $tx->status),
        };

        return [
            'success' => $tx->status === 'APPROVED' || $tx->status === 'PENDING',
            'charged_immediately' => true,
            'transaction_id' => $tx->id,
            'status' => $tx->status,
            'amount' => $totalAmount,
            'message' => $message,
            'tenant' => $tenant->fresh(),
        ];
    }

    protected function resolveTenantEmail(Tenant $tenant): string
    {
        if (!empty($tenant->email)) {
            return (string) $tenant->email;
        }

        $owner = $tenant->users()->wherePivot('role', 'owner')->first();

        return (string) ($owner?->email ?? 'facturacion@gekaem.com');
    }
}
