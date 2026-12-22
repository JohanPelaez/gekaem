<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Billing\ApplyBillingTransactionAction;
use App\Actions\Billing\RunWompiCardDiagnosticAction;
use App\Actions\Billing\RunWompiPseDiagnosticAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdminWompiCardTestRequest;
use App\Http\Requests\SuperAdminWompiPseTestRequest;
use App\Models\BillingTransaction;
use App\Models\User;
use App\Services\WompiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SuperAdminWompiTestController extends Controller
{
    public function __construct(
        protected WompiService $wompiService,
        protected ApplyBillingTransactionAction $applyTransactionAction
    ) {}

    /**
     * Return Wompi environment config, acceptance tokens, PSE banks, and recent diagnostic tests.
     */
    public function config(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $acceptance = null;
        $acceptanceError = null;
        try {
            $acceptance = array_merge($this->wompiService->getMerchantAcceptanceTokens(), [
                'public_key' => config('services.wompi.public_key'),
                'base_url' => config('services.wompi.base_url'),
            ]);
        } catch (\Throwable $e) {
            $acceptanceError = $e->getMessage();
        }

        $banks = [];
        $banksError = null;
        try {
            $banks = $this->wompiService->getPseFinancialInstitutions();
        } catch (\Throwable $e) {
            $banksError = $e->getMessage();
        }

        $recentTests = BillingTransaction::withoutGlobalScope('tenant')
            ->where('purpose', 'diagnostic_test')
            ->orderByDesc('id')
            ->limit(8)
            ->get([
                'id', 'reference', 'wompi_transaction_id', 'payment_method_type',
                'amount', 'status', 'status_message', 'applied_at', 'created_at',
            ]);

        return response()->json([
            'mode' => (string) config('services.wompi.mode', 'sandbox'),
            'test_amount_cop' => WompiService::minAmountCop(),
            'acceptance' => $acceptance,
            'acceptance_error' => $acceptanceError,
            'banks' => $banks,
            'banks_error' => $banksError,
            'recent_tests' => $recentTests,
        ]);
    }

    /**
     * Execute a $1.500 COP diagnostic CARD charge via Wompi.
     */
    public function testCard(
        SuperAdminWompiCardTestRequest $request,
        RunWompiCardDiagnosticAction $action
    ): JsonResponse {
        $user = $this->authorizeSuperAdmin($request);

        try {
            $result = $action->execute($user, $request->validated());

            return response()->json([
                'success' => true,
                'transaction' => $result['transaction'],
                'payment_source_id' => $result['payment_source_id'],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Initialize a $1.500 COP diagnostic PSE charge via Wompi.
     */
    public function testPse(
        SuperAdminWompiPseTestRequest $request,
        RunWompiPseDiagnosticAction $action
    ): JsonResponse {
        $user = $this->authorizeSuperAdmin($request);

        try {
            $result = $action->execute($user, $request->validated());

            return response()->json([
                'success' => true,
                'transaction_id' => $result['transaction_id'],
                'async_payment_url' => $result['async_payment_url'],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Handle Wompi PSE redirect callback for diagnostic transactions.
     */
    public function callback(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);

        $wompiTxId = trim((string) $request->query('id', ''));
        if ($wompiTxId === '') {
            return redirect()->route('admin.index')->with('error', 'No se recibió el ID de transacción Wompi en el callback.');
        }

        $tx = BillingTransaction::withoutGlobalScope('tenant')
            ->where('purpose', 'diagnostic_test')
            ->where('wompi_transaction_id', $wompiTxId)
            ->first();

        if ($tx === null) {
            return redirect()->route('admin.index')->with('error', 'No se encontró la transacción diagnóstica en la base de datos.');
        }

        $wompiData = $this->wompiService->getTransaction($wompiTxId);
        if ($wompiData !== null) {
            $tx = $this->applyTransactionAction->execute($tx, $wompiData);
        }

        [$flashKey, $flashMsg] = match ($tx->status) {
            'APPROVED' => ['success', "Prueba PSE aprobada ({$tx->reference}). Transacción Wompi: {$tx->wompi_transaction_id}."],
            'DECLINED', 'ERROR', 'VOIDED' => ['error', "Prueba PSE {$tx->status}: " . ($tx->status_message ?: 'Transacción no aprobada por Wompi.')],
            default => ['info', "Prueba PSE en estado {$tx->status} ({$tx->reference}). Verificando confirmación final..."],
        };

        return redirect()->route('admin.index', ['wompi_test_tx' => $tx->id])->with($flashKey, $flashMsg);
    }

    /**
     * Poll and sync the live status of a diagnostic BillingTransaction from Wompi.
     */
    public function transactionStatus(Request $request, int $billingTransaction): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        /** @var BillingTransaction $tx */
        $tx = BillingTransaction::withoutGlobalScope('tenant')->findOrFail($billingTransaction);
        abort_unless($tx->purpose === 'diagnostic_test', 403);

        if ($tx->status === 'PENDING' && !empty($tx->wompi_transaction_id)) {
            $wompiData = $this->wompiService->getTransaction((string) $tx->wompi_transaction_id);
            if ($wompiData !== null) {
                $tx = $this->applyTransactionAction->execute($tx, $wompiData);
            }
        }

        return response()->json([
            'transaction' => $tx->fresh(),
        ]);
    }

    /**
     * Strictly verify that the authenticated user is a Super Admin.
     */
    private function authorizeSuperAdmin(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless(
            $user !== null && ($user->isSuperAdmin() || (($user->role ?? null) === 'super_admin')),
            403
        );

        return $user;
    }
}
