<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Models\BillingTransaction;
use App\Models\User;
use App\Services\WompiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RunWompiPseDiagnosticAction
{
    public function __construct(
        protected WompiService $wompiService,
        protected ApplyBillingTransactionAction $applyTransactionAction
    ) {}

    /**
     * Initialize a $1.500 COP diagnostic PSE transaction via Wompi without modifying any Tenant.
     *
     * @param array<string, mixed> $validated
     * @return array{transaction_id: int, wompi_transaction_id: string, async_payment_url: string}
     */
    public function execute(User $user, array $validated): array
    {
        $email = (string) ($user->email ?: 'admin@gekaem.com');
        $tenantId = $user->current_tenant_id ?? ($user->tenant_id ?? null);
        $testAmountCop = WompiService::minAmountCop();

        /** @var BillingTransaction $tx */
        $tx = DB::transaction(function () use ($tenantId, $testAmountCop): BillingTransaction {
            return BillingTransaction::create([
                'tenant_id' => $tenantId,
                'purpose' => 'diagnostic_test',
                'payment_method_type' => 'PSE',
                'amount' => $testAmountCop,
                'amount_in_cents' => $testAmountCop * 100,
                'currency' => 'COP',
                'status' => 'PENDING',
                'reference' => 'GIP-TEST-PSE-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(4)),
            ]);
        });

        try {
            $wompiData = $this->wompiService->createPseTransaction([
                'acceptance_token' => (string) $validated['acceptance_token'],
                'accept_personal_auth' => (string) $validated['accept_personal_auth'],
                'amount_cop' => $testAmountCop,
                'customer_email' => $email,
                'reference' => $tx->reference,
                'redirect_url' => route('super-admin.wompi-test.callback'),
                'user_type' => (int) $validated['user_type'],
                'user_legal_id_type' => (string) $validated['user_legal_id_type'],
                'user_legal_id' => (string) $validated['user_legal_id'],
                'financial_institution_code' => (string) $validated['financial_institution_code'],
                'payment_description' => "Prueba diagnostica Wompi gipPyme {$testAmountCop} COP",
                'phone_number' => (string) $validated['phone_number'],
                'full_name' => (string) $validated['full_name'],
            ]);
        } catch (\Throwable $e) {
            $tx->status = 'ERROR';
            $tx->status_message = $e->getMessage();
            $tx->save();

            throw $e;
        }

        $wompiTxId = (string) ($wompiData['id'] ?? '');
        $tx->wompi_transaction_id = $wompiTxId;
        $tx->raw_payload = $wompiData;
        $tx->save();

        $asyncUrl = $this->wompiService->resolvePseAsyncPaymentUrl($wompiTxId, $wompiData);

        if ($asyncUrl === null) {
            $latestData = $this->wompiService->getTransaction($wompiTxId) ?? $wompiData;
            $this->applyTransactionAction->execute($tx, $latestData);

            $statusMessage = (string) ($latestData['status_message'] ?? 'Wompi no entregó la URL de redirección bancaria PSE.');
            throw new RuntimeException($statusMessage);
        }

        return [
            'transaction_id' => $tx->id,
            'wompi_transaction_id' => $wompiTxId,
            'async_payment_url' => $asyncUrl,
        ];
    }
}
