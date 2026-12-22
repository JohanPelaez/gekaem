<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Admin\GetSuperAdminAuditDataAction;
use App\Actions\Billing\ApplyBillingTransactionAction;
use App\Models\BillingTransaction;
use App\Models\User;
use App\Services\WompiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SuperAdminAuditController extends Controller
{
    public function __construct(
        protected WompiService $wompiService,
        protected ApplyBillingTransactionAction $applyTransactionAction
    ) {}

    /**
     * Display the Super Admin movements and audit panel.
     */
    public function index(Request $request, GetSuperAdminAuditDataAction $action): Response
    {
        $this->authorizeSuperAdmin($request);

        return Inertia::render('SuperAdmin/Audit', $action->execute($request));
    }

    /**
     * Manually query Wompi for the real status of a transaction and apply the result.
     */
    public function syncTransaction(Request $request, int $billingTransaction): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        /** @var BillingTransaction $tx */
        $tx = BillingTransaction::withoutGlobalScope('tenant')->findOrFail($billingTransaction);

        if (empty($tx->wompi_transaction_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Esta transacción no tiene un ID de Wompi asociado para consultar.',
            ], 422);
        }

        $wompiData = $this->wompiService->getTransaction((string) $tx->wompi_transaction_id);
        if ($wompiData === null) {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo obtener respuesta de Wompi para esta transacción.',
            ], 502);
        }

        $tx = $this->applyTransactionAction->execute($tx, $wompiData);

        return response()->json([
            'success' => true,
            'transaction' => $tx->fresh('tenant'),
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
