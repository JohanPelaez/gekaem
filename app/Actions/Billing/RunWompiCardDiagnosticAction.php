<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Models\BillingTransaction;
use App\Models\User;
use App\Services\WompiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RunWompiCardDiagnosticAction
{
    public function __construct(
        protected WompiService $wompiService,
        protected ApplyBillingTransactionAction $applyTransactionAction
    ) {}

    /**
     * Execute a $1.500 COP diagnostic CARD charge via Wompi without modifying any Tenant.
     *
     * @param array<string, mixed> $validated
     * @return array{transaction: BillingTransaction, payment_source_id: int|string}
     */
    public function execute(User $user, array $validated): array
    {
        $email = (string) ($user->email ?: 'admin@gekaem.com');
        $testAmountCop = WompiService::minAmountCop();

        $paymentSource = $this->wompiService->createPaymentSource(
            (string) $validated['card_token'],
            $email,
            (string) $validated['acceptance_token'],
            (string) $validated['accept_personal_auth']
        );

        $tenantId = $user->current_tenant_id ?? ($user->tenant_id ?? null);

        /** @var BillingTransaction $tx */
        $tx = DB::transaction(function () use ($tenantId, $testAmountCop): BillingTransaction {
            return BillingTransaction::create([
                'tenant_id' => $tenantId,
                'purpose' => 'diagnostic_test',
                'payment_method_type' => 'CARD',
                'amount' => $testAmountCop,
                'amount_in_cents' => $testAmountCop * 100,
                'currency' => 'COP',
                'status' => 'PENDING',
                'reference' => 'GIP-TEST-CARD-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(4)),
            ]);
        });

        try {
            $chargeData = $this->wompiService->chargePaymentSource(
                $paymentSource['id'],
                $testAmountCop,
                $tx->reference,
                $email,
                false
            );
        } catch (\Throwable $e) {
            $tx->status = 'ERROR';
            $tx->status_message = $e->getMessage();
            $tx->save();

            throw $e;
        }

        $wompiTxId = (string) ($chargeData['id'] ?? '');
        if ($wompiTxId !== '') {
            $tx->wompi_transaction_id = $wompiTxId;
            $tx->save();
        }

        sleep(1);

        $latestData = $wompiTxId !== ''
            ? ($this->wompiService->getTransaction($wompiTxId) ?? $chargeData)
            : $chargeData;

        $tx = $this->applyTransactionAction->execute($tx, $latestData);

        return [
            'transaction' => $tx->fresh(),
            'payment_source_id' => $paymentSource['id'],
        ];
    }
}
