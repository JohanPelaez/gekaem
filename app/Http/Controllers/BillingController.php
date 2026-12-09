<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Billing\ApplyBillingTransactionAction;
use App\Actions\Billing\ChargeSubscriptionNowAction;
use App\Actions\Billing\PurchaseAddonAction;
use App\Actions\Billing\RegisterWompiPaymentMethodAction;
use App\Http\Requests\StoreWompiPaymentMethodRequest;
use App\Models\BillingTransaction;
use App\Models\Tenant;
use App\Services\WompiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingController extends Controller
{
    public function __construct(
        protected ApplyBillingTransactionAction $applyTransactionAction
    ) {}

    /**
     * Idempotently apply a Wompi transaction payload to a BillingTransaction and its Tenant.
     *
     * @param array<string, mixed> $wompiTxData
     */
    public function applyTransactionResult(BillingTransaction $tx, array $wompiTxData): BillingTransaction
    {
        return $this->applyTransactionAction->execute($tx, $wompiTxData);
    }

    /**
     * Public Wompi acceptance endpoint for registration (no auth required, throttled).
     */
    public function publicWompiAcceptance(WompiService $wompiService): JsonResponse
    {
        try {
            $tokens = $wompiService->getMerchantAcceptanceTokens();

            return response()->json([
                'public_key' => config('services.wompi.public_key'),
                'base_url' => config('services.wompi.base_url'),
                'acceptance_token' => $tokens['acceptance_token'],
                'acceptance_permalink' => $tokens['acceptance_permalink'],
                'personal_auth_token' => $tokens['personal_auth_token'],
                'personal_auth_permalink' => $tokens['personal_auth_permalink'],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 502);
        }
    }

    /**
     * Return Wompi acceptance tokens, PDF permalinks, public key, and API base URL.
     */
    public function wompiAcceptance(Request $request, WompiService $wompiService): JsonResponse
    {
        $this->authorizeBillingOwner($request);

        try {
            $tokens = $wompiService->getMerchantAcceptanceTokens();

            return response()->json([
                'acceptance_token' => $tokens['acceptance_token'],
                'acceptance_permalink' => $tokens['acceptance_permalink'],
                'personal_auth_token' => $tokens['personal_auth_token'],
                'personal_auth_permalink' => $tokens['personal_auth_permalink'],
                'public_key' => config('services.wompi.public_key'),
                'base_url' => config('services.wompi.base_url'),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 502);
        }
    }

    /**
     * Register a Wompi CARD payment source from a browser-tokenized card and charge if disabled.
     */
    public function storePaymentMethod(
        StoreWompiPaymentMethodRequest $request,
        RegisterWompiPaymentMethodAction $action
    ): JsonResponse {
        $tenant = $this->resolveCurrentTenant($request);
        $email = (string) ($request->user()?->email ?: $tenant->email ?: 'facturacion@gekaem.com');

        try {
            $result = $action->execute($request->validated(), $tenant, $email);

            return response()->json([
                'success' => $result['success'],
                'charged_now' => $result['charged_now'],
                'transaction_id' => $result['transaction_id'],
                'status' => $result['status'],
                'message' => $result['message'],
                'planQuotas' => $result['tenant']->getQuotaSummary(),
                'subscription_status' => $result['tenant']->subscription_status,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Purchase an extra addon (ceo, worker, workflow) via Wompi.
     */
    public function purchaseAddon(Request $request, PurchaseAddonAction $action): JsonResponse
    {
        $this->authorizeBillingOwner($request);
        $tenant = $this->resolveCurrentTenant($request);

        $validated = $request->validate([
            'addon_type' => ['required', 'string', 'in:ceo,worker,workflow'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:20'],
            'billing_cycle' => ['nullable', 'string', 'in:monthly,annual'],
        ]);

        if (empty($tenant->wompi_payment_source_id)) {
            return response()->json([
                'requires_payment_method' => true,
                'redirect_url' => '/settings/billing?buy_addon=' . $validated['addon_type'],
                'message' => 'Para comprar este adicional primero debes registrar una tarjeta en Facturación.',
            ], 422);
        }

        try {
            $result = $action->execute(
                $tenant,
                (string) $validated['addon_type'],
                (int) ($validated['quantity'] ?? 1),
                $validated['billing_cycle'] ?? null,
                (string) ($request->user()?->email ?: $tenant->email)
            );

            return response()->json([
                'success' => $result['success'],
                'charged_immediately' => $result['charged_immediately'],
                'transaction_id' => $result['transaction_id'],
                'status' => $result['status'],
                'amount' => $result['amount'],
                'message' => $result['message'],
                'planQuotas' => $result['tenant']->getQuotaSummary(),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Activate, renew, or change subscription plan immediately using the saved Wompi payment source.
     */
    public function chargeNow(Request $request, ChargeSubscriptionNowAction $action): JsonResponse
    {
        $this->authorizeBillingOwner($request);
        $tenant = $this->resolveCurrentTenant($request);

        $validated = $request->validate([
            'plan_type' => ['required', 'string', 'in:basic,pro'],
            'billing_cycle' => ['required', 'string', 'in:monthly,annual'],
        ]);

        if (empty($tenant->wompi_payment_source_id)) {
            return response()->json([
                'requires_payment_method' => true,
                'redirect_url' => '/settings/billing',
                'message' => 'Debes registrar una tarjeta en Wompi antes de realizar el cobro.',
            ], 422);
        }

        try {
            $email = (string) ($request->user()?->email ?: $tenant->email ?: 'facturacion@gekaem.com');
            $result = $action->execute($tenant, $validated['plan_type'], $validated['billing_cycle'], $email);

            return response()->json([
                'success' => $result['success'],
                'transaction_id' => $result['transaction_id'],
                'status' => $result['status'],
                'amount' => $result['amount'],
                'message' => $result['message'],
                'planQuotas' => $result['tenant']->getQuotaSummary(),
                'subscription_status' => $result['tenant']->subscription_status,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Poll and sync the status of a BillingTransaction from Wompi.
     */
    public function transactionStatus(
        Request $request,
        BillingTransaction $billingTransaction,
        WompiService $wompiService
    ): JsonResponse {
        $this->authorizeBillingOwner($request);
        $tenant = $this->resolveCurrentTenant($request);
        abort_unless((int) $billingTransaction->tenant_id === (int) $tenant->id, 403);

        if ($billingTransaction->status === 'PENDING' && !empty($billingTransaction->wompi_transaction_id)) {
            $wompiData = $wompiService->getTransaction($billingTransaction->wompi_transaction_id);
            if ($wompiData !== null) {
                $billingTransaction = $this->applyTransactionResult($billingTransaction, $wompiData);
            }
        }

        $tenant->refresh();

        $message = match ($billingTransaction->status) {
            'APPROVED' => 'Pago aprobado y aplicado correctamente.',
            'PENDING' => 'Pago aún en verificación por Wompi.',
            default => $billingTransaction->status_message ?: 'La transacción fue rechazada o cancelada.',
        };

        return response()->json([
            'transaction_id' => $billingTransaction->id,
            'status' => $billingTransaction->status,
            'message' => $message,
            'planQuotas' => $tenant->getQuotaSummary(),
            'subscription_status' => $tenant->subscription_status,
        ]);
    }

    /**
     * Public Wompi webhook endpoint (POST /webhooks/wompi).
     */
    public function webhook(Request $request, WompiService $wompiService): JsonResponse
    {
        $payload = $request->all();
        $headerChecksum = $request->header('X-Event-Checksum');

        if (!$wompiService->validateWebhookEvent($payload, is_string($headerChecksum) ? $headerChecksum : null)) {
            return response()->json(['error' => 'Invalid event checksum'], 401);
        }

        if (($payload['event'] ?? null) === 'transaction.updated') {
            $txData = data_get($payload, 'data.transaction', []);
            if (is_array($txData) && $txData !== []) {
                $reference = isset($txData['reference']) ? (string) $txData['reference'] : null;
                $wompiTxId = isset($txData['id']) ? (string) $txData['id'] : null;

                $tx = BillingTransaction::withoutGlobalScope('tenant')
                    ->when($reference, fn ($q) => $q->where('reference', $reference))
                    ->when($wompiTxId, fn ($q) => $q->orWhere('wompi_transaction_id', $wompiTxId))
                    ->first();

                if ($tx !== null) {
                    $this->applyTransactionResult($tx, $txData);
                }
            }
        }

        return response()->json(['received' => true], 200);
    }

    protected function authorizeBillingOwner(Request $request): void
    {
        $user = $request->user();
        abort_unless($user !== null && ($user->isSuperAdmin() || $user->currentRole() === 'owner'), 403);
    }

    protected function resolveCurrentTenant(Request $request): Tenant
    {
        /** @var Tenant|null $tenant */
        $tenant = $request->user()?->currentTenant();
        abort_if($tenant === null, 404, 'No se encontró un taller activo.');

        return $tenant;
    }
}
