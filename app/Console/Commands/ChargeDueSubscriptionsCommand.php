<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Billing\ApplyBillingTransactionAction;
use App\Models\BillingTransaction;
use App\Models\Tenant;
use App\Services\WompiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChargeDueSubscriptionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'subscriptions:charge-due';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Cobra automáticamente las suscripciones vencidas vía Wompi y expira talleres sin tarjeta registrada.';

    /**
     * Execute the console command.
     */
    public function handle(
        WompiService $wompiService,
        ApplyBillingTransactionAction $applyTransactionAction
    ): int {
        $now = now();

        // 1. Marcar como expirados los talleres vencidos SIN wompi_payment_source_id
        $expiredCount = Tenant::query()
            ->where(function ($q): void {
                $q->whereNull('wompi_payment_source_id')
                    ->orWhere('wompi_payment_source_id', '');
            })
            ->where(function ($q) use ($now): void {
                $q->where(function ($sub) use ($now): void {
                    $sub->where('subscription_status', 'trialing')
                        ->whereNotNull('trial_ends_at')
                        ->where('trial_ends_at', '<=', $now);
                })->orWhere(function ($sub) use ($now): void {
                    $sub->where('subscription_status', 'active')
                        ->whereNotNull('current_period_ends_at')
                        ->where('current_period_ends_at', '<=', $now);
                });
            })
            ->update(['subscription_status' => 'expired']);

        $this->info("Talleres vencidos sin método de pago marcados como expired: {$expiredCount}");

        // 2. Cobrar talleres vencidos CON wompi_payment_source_id
        $dueTenants = Tenant::query()
            ->whereNotNull('wompi_payment_source_id')
            ->where('wompi_payment_source_id', '!=', '')
            ->where(function ($q) use ($now): void {
                $q->where(function ($sub) use ($now): void {
                    $sub->where('subscription_status', 'trialing')
                        ->whereNotNull('trial_ends_at')
                        ->where('trial_ends_at', '<=', $now);
                })->orWhere(function ($sub) use ($now): void {
                    $sub->where('subscription_status', 'active')
                        ->whereNotNull('current_period_ends_at')
                        ->where('current_period_ends_at', '<=', $now);
                });
            })
            ->get();

        $chargedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        foreach ($dueTenants as $tenant) {
            $hasRecentTransaction = BillingTransaction::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', ['PENDING', 'APPROVED'])
                ->where('created_at', '>=', now()->subHours(24))
                ->exists();

            if ($hasRecentTransaction) {
                $skippedCount++;
                continue;
            }

            $amountCop = $tenant->calculateSubscriptionTotal();
            $planType = $tenant->normalizedPlanType();
            $billingCycle = $tenant->isAnnual() ? 'annual' : 'monthly';
            $reference = 'GK-AUTO-' . $tenant->id . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(4));
            $customerEmail = $tenant->email
                ?: (string) ($tenant->users()->wherePivot('role', 'owner')->value('email') ?? 'facturacion@gekaem.com');

            $tx = BillingTransaction::withoutGlobalScope('tenant')->create([
                'tenant_id' => $tenant->id,
                'reference' => $reference,
                'purpose' => 'renewal',
                'plan_type' => $planType,
                'billing_cycle' => $billingCycle,
                'amount' => $amountCop,
                'amount_in_cents' => $amountCop * 100,
                'currency' => 'COP',
                'status' => 'PENDING',
            ]);

            try {
                $wompiData = $wompiService->chargePaymentSource(
                    (string) $tenant->wompi_payment_source_id,
                    $amountCop,
                    $reference,
                    $customerEmail,
                    true
                );

                $applyTransactionAction->execute($tx, $wompiData);
                $chargedCount++;
            } catch (\Throwable $e) {
                $tx->update([
                    'status' => 'ERROR',
                    'status_message' => Str::limit($e->getMessage(), 240),
                ]);

                Log::error('Error en cobro recurrente Wompi', [
                    'tenant_id' => $tenant->id,
                    'transaction_id' => $tx->id,
                    'error' => $e->getMessage(),
                ]);

                $failedCount++;
            }
        }

        $this->info("Cobros iniciados: {$chargedCount} | Omitidos (reciente <24h): {$skippedCount} | Fallidos: {$failedCount}");

        return self::SUCCESS;
    }
}
