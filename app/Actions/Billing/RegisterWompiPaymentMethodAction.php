<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Models\BillingTransaction;
use App\Models\Tenant;
use App\Services\WompiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegisterWompiPaymentMethodAction
{
    public function __construct(
        protected WompiService $wompiService,
        protected ApplyBillingTransactionAction $applyTransactionAction
    ) {}

    /**
     * Register a Wompi CARD payment source for the tenant and charge immediately if disabled/past due.
     *
     * @param array{
     *     card_token: string,
     *     acceptance_token: string,
     *     accept_personal_auth: string,
     *     card_brand: string,
     *     card_last_four: string,
     *     card_exp_month: string,
     *     card_exp_year: string
     * } $data
     * @return array{
     *     success: bool,
     *     charged_now: bool,
     *     transaction_id: int|null,
     *     status: string|null,
     *     message: string,
     *     tenant: Tenant
     * }
     */
    public function execute(array $data, Tenant $tenant, string $customerEmail): array
    {
        $source = $this->wompiService->createPaymentSource(
            $data['card_token'],
            $customerEmail,
            $data['acceptance_token'],
            $data['accept_personal_auth']
        );

        $paymentSourceId = (string) $source['id'];
        $cardBrand = strtoupper(trim($data['card_brand']));
        $cardLastFour = substr(preg_replace('/\D/', '', $data['card_last_four']) ?: $data['card_last_four'], -4);
        $cardExpMonth = str_pad(preg_replace('/\D/', '', $data['card_exp_month']) ?: $data['card_exp_month'], 2, '0', STR_PAD_LEFT);
        $cardExpYear = preg_replace('/\D/', '', $data['card_exp_year']) ?: $data['card_exp_year'];

        DB::transaction(function () use ($tenant, $paymentSourceId, $cardBrand, $cardLastFour, $cardExpMonth, $cardExpYear): void {
            $tenant->update([
                'wompi_payment_source_id' => $paymentSourceId,
                'payment_method_token' => $paymentSourceId,
                'payment_gateway' => 'wompi',
                'card_brand' => $cardBrand,
                'card_last_four' => $cardLastFour,
                'card_exp_month' => $cardExpMonth,
                'card_exp_year' => $cardExpYear,
            ]);
        });

        $tenant->refresh();

        $isDisabled = in_array($tenant->subscription_status, ['past_due', 'expired', 'canceled', 'unpaid'], true)
            || ($tenant->subscription_status === 'trialing' && $tenant->trial_ends_at !== null && $tenant->trial_ends_at->isPast())
            || ($tenant->isTrialExpired() && $tenant->subscription_status !== 'active');

        if (!$isDisabled) {
            return [
                'success' => true,
                'charged_now' => false,
                'transaction_id' => null,
                'status' => null,
                'message' => 'Tarjeta registrada correctamente con Wompi. No se realizó ningún cobro hoy; tu suscripción se renovará automáticamente al vencer el periodo actual.',
                'tenant' => $tenant,
            ];
        }

        $amountCop = $tenant->calculateSubscriptionTotal();
        $reference = 'GK-REN-' . $tenant->id . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(4));
        $planType = $tenant->normalizedPlanType();
        $billingCycle = $tenant->isAnnual() ? 'annual' : 'monthly';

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

        $wompiData = $this->wompiService->chargePaymentSource(
            $paymentSourceId,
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
            'APPROVED' => '¡Tarjeta registrada y pago aprobado! Tu taller ha sido reactivado correctamente.',
            'PENDING' => 'Tarjeta registrada. Tu cobro de reactivación está en proceso de confirmación con Wompi.',
            default => 'Tarjeta registrada, pero el cobro de reactivación fue rechazado: ' . ($tx->status_message ?: $tx->status),
        };

        return [
            'success' => true,
            'charged_now' => true,
            'transaction_id' => $tx->id,
            'status' => $tx->status,
            'message' => $message,
            'tenant' => $tenant->fresh(),
        ];
    }
}
