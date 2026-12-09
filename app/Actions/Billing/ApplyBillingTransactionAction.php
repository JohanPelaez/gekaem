<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Models\BillingTransaction;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class ApplyBillingTransactionAction
{
    /**
     * Idempotently apply a Wompi transaction result to the BillingTransaction and its Tenant.
     *
     * @param array<string, mixed> $wompiTxData
     */
    public function execute(BillingTransaction $tx, array $wompiTxData): BillingTransaction
    {
        return DB::transaction(function () use ($tx, $wompiTxData): BillingTransaction {
            /** @var BillingTransaction|null $lockedTx */
            $lockedTx = BillingTransaction::withoutGlobalScope('tenant')
                ->whereKey($tx->id)
                ->lockForUpdate()
                ->first();

            if ($lockedTx === null) {
                return $tx;
            }

            $status = strtoupper((string) ($wompiTxData['status'] ?? $lockedTx->status ?? 'PENDING'));
            $statusMessage = isset($wompiTxData['status_message']) && is_string($wompiTxData['status_message'])
                ? $wompiTxData['status_message']
                : $lockedTx->status_message;

            if (!empty($wompiTxData['id']) && empty($lockedTx->wompi_transaction_id)) {
                $lockedTx->wompi_transaction_id = (string) $wompiTxData['id'];
            }

            $lockedTx->status = $status;
            $lockedTx->status_message = $statusMessage;
            $lockedTx->raw_payload = $wompiTxData;

            if ($lockedTx->purpose === 'diagnostic_test') {
                if ($status === 'APPROVED' && $lockedTx->applied_at === null) {
                    $lockedTx->applied_at = now();
                }

                $lockedTx->save();

                return $lockedTx;
            }

            /** @var Tenant|null $tenant */
            $tenant = $lockedTx->tenant_id !== null
                ? Tenant::whereKey($lockedTx->tenant_id)->lockForUpdate()->first()
                : null;

            if ($status === 'APPROVED' && $lockedTx->applied_at === null && $tenant !== null) {
                if (in_array($lockedTx->purpose, ['subscription', 'renewal', 'upgrade'], true)) {
                    $planType = ($lockedTx->plan_type ?: $tenant->normalizedPlanType()) === 'pro' ? 'pro' : 'basic';
                    $billingCycle = ($lockedTx->billing_cycle ?: ($tenant->billing_cycle ?: 'monthly')) === 'annual'
                        ? 'annual'
                        : 'monthly';

                    $baseDate = ($tenant->current_period_ends_at !== null && $tenant->current_period_ends_at->isFuture())
                        ? $tenant->current_period_ends_at->copy()
                        : now();

                    $newPeriodEndsAt = $billingCycle === 'annual'
                        ? $baseDate->addYear()
                        : $baseDate->addMonth();

                    $planConfig = config("plans.plans.{$planType}", config('plans.plans.basic', []));
                    $planName = (string) ($planConfig['name'] ?? ($planType === 'pro' ? 'Plan Profesional' : 'Plan Básico'));
                    $baseLimits = $planConfig['limits'] ?? ['ceo' => 1, 'worker' => 0];
                    $baseSeats = (int) ($baseLimits['ceo'] ?? 1) + (int) ($baseLimits['worker'] ?? 0);
                    $extraSeats = (int) ($tenant->extra_ceo_seats ?? 0) + (int) ($tenant->extra_worker_seats ?? 0);

                    $settings = $tenant->settings ?? [];
                    $settings['plan'] = $planType;
                    $settings['plan_name'] = $planName;
                    $settings['billing_cycle'] = $billingCycle;

                    $tenant->plan_type = $planType;
                    $tenant->billing_cycle = $billingCycle;
                    $tenant->subscription_status = 'active';
                    $tenant->current_period_ends_at = $newPeriodEndsAt;
                    $tenant->payment_retry_count = 0;
                    $tenant->past_due_since = null;
                    $tenant->paid_seats = max($baseSeats + $extraSeats, (int) ($tenant->paid_seats ?? 1));
                    $tenant->settings = $settings;
                    $tenant->save();
                } elseif ($lockedTx->purpose === 'addon' && !empty($lockedTx->addon_type)) {
                    $quantity = max(1, (int) ($lockedTx->addon_quantity ?? 1));
                    $column = match ($lockedTx->addon_type) {
                        'ceo' => 'extra_ceo_seats',
                        'worker' => 'extra_worker_seats',
                        'workflow' => 'extra_workflows',
                        default => null,
                    };

                    if ($column !== null) {
                        $tenant->increment($column, $quantity);
                        if (in_array($lockedTx->addon_type, ['ceo', 'worker'], true)) {
                            $tenant->increment('paid_seats', $quantity);
                        }
                    }
                }

                $lockedTx->applied_at = now();
            } elseif (
                in_array($status, ['DECLINED', 'ERROR', 'VOIDED'], true)
                && in_array($lockedTx->purpose, ['subscription', 'renewal'], true)
                && ($lockedTx->payment_method_type ?? 'CARD') !== 'PSE'
                && $lockedTx->applied_at === null
                && $tenant !== null
            ) {
                $retryCount = (int) ($tenant->payment_retry_count ?? 0) + 1;
                $tenant->payment_retry_count = $retryCount;
                $tenant->past_due_since = $tenant->past_due_since ?? now();
                $tenant->subscription_status = $retryCount >= 3 ? 'expired' : 'past_due';
                $tenant->save();

                $lockedTx->applied_at = now();
            }

            $lockedTx->save();

            return $lockedTx;
        });
    }
}
