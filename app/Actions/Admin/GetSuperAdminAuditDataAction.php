<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Models\AuthLog;
use App\Models\BillingTransaction;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class GetSuperAdminAuditDataAction
{
    /**
     * Gather KPIs, tab counts, tenants list, filters, and paginated records for the Super Admin audit panel.
     *
     * @return array<string, mixed>
     */
    public function execute(Request $request): array
    {
        $tab = (string) $request->query('tab', 'auth');
        if (!in_array($tab, ['auth', 'payments', 'failures'], true)) {
            $tab = 'auth';
        }

        $tenantIdRaw = $request->query('tenant_id');
        $tenantId = is_numeric($tenantIdRaw) && (int) $tenantIdRaw > 0 ? (int) $tenantIdRaw : null;

        $hasDateParams = $request->query->has('date_from') || $request->query->has('date_to');
        $dateFrom = $hasDateParams
            ? trim((string) $request->query('date_from', ''))
            : now()->subDays(30)->toDateString();
        $dateTo = $hasDateParams
            ? trim((string) $request->query('date_to', ''))
            : now()->toDateString();

        $fromCarbon = $this->parseDate($dateFrom, false);
        $toCarbon = $this->parseDate($dateTo, true);

        $search = trim((string) $request->query('search', ''));
        $event = trim((string) $request->query('event', ''));
        $paymentMethodType = strtoupper(trim((string) $request->query('payment_method_type', '')));
        $paymentStatus = strtoupper(trim((string) $request->query('payment_status', '')));
        $includeTests = (string) $request->query('include_tests', '0') === '1';

        // Base queries for KPIs (scoped by tenant and date range)
        $kpiAuthQuery = AuthLog::query();
        $this->applyDateAndTenant($kpiAuthQuery, $tenantId, $fromCarbon, $toCarbon);

        $kpiBillingQuery = BillingTransaction::withoutGlobalScope('tenant')
            ->where(function (Builder $q): void {
                $q->whereNull('purpose')->orWhere('purpose', '!=', 'diagnostic_test');
            });
        $this->applyDateAndTenant($kpiBillingQuery, $tenantId, $fromCarbon, $toCarbon);

        $tenantsAtRiskQuery = Tenant::query()->whereIn('subscription_status', ['past_due', 'expired']);
        if ($tenantId !== null) {
            $tenantsAtRiskQuery->whereKey($tenantId);
        }

        $kpis = [
            'approved_total_cop' => (int) (clone $kpiBillingQuery)->where('status', 'APPROVED')->sum('amount'),
            'approved_count' => (clone $kpiBillingQuery)->where('status', 'APPROVED')->count(),
            'pending_count' => (clone $kpiBillingQuery)->where('status', 'PENDING')->count(),
            'failures_count' => (clone $kpiBillingQuery)->whereIn('status', ['DECLINED', 'ERROR', 'VOIDED'])->count(),
            'tenants_at_risk_count' => $tenantsAtRiskQuery->count(),
            'logins_count' => (clone $kpiAuthQuery)->where('event', 'login')->count(),
            'registered_count' => (clone $kpiAuthQuery)->where('event', 'registered')->count(),
            'failed_logins_count' => (clone $kpiAuthQuery)->where('event', 'login_failed')->count(),
            'session_replaced_count' => (clone $kpiAuthQuery)->where('event', 'session_replaced')->count(),
        ];

        // Filtered queries for each tab
        $authQuery = $this->buildAuthQuery($tenantId, $fromCarbon, $toCarbon, $search, $event);
        $paymentsQuery = $this->buildBillingQuery(
            ['APPROVED', 'PENDING'],
            $tenantId,
            $fromCarbon,
            $toCarbon,
            $search,
            $paymentMethodType,
            $tab === 'payments' ? $paymentStatus : '',
            $includeTests
        );
        $failuresQuery = $this->buildBillingQuery(
            ['DECLINED', 'ERROR', 'VOIDED'],
            $tenantId,
            $fromCarbon,
            $toCarbon,
            $search,
            $paymentMethodType,
            $tab === 'failures' ? $paymentStatus : '',
            $includeTests
        );

        $tabCounts = [
            'auth' => (clone $authQuery)->count(),
            'payments' => (clone $paymentsQuery)->count(),
            'failures' => (clone $failuresQuery)->count(),
        ];

        $records = match ($tab) {
            'payments' => $paymentsQuery
                ->with(['tenant:id,name,subscription_status,plan_type,billing_cycle'])
                ->latest('created_at')
                ->paginate(25)
                ->withQueryString(),
            'failures' => $failuresQuery
                ->with(['tenant:id,name,subscription_status,payment_retry_count,past_due_since'])
                ->latest('created_at')
                ->paginate(25)
                ->withQueryString(),
            default => $authQuery
                ->with(['tenant:id,name', 'user:id,name,email,is_super_admin'])
                ->latest('created_at')
                ->paginate(25)
                ->withQueryString(),
        };

        return [
            'tab' => $tab,
            'filters' => [
                'tenant_id' => $tenantId !== null ? (string) $tenantId : '',
                'date_from' => $fromCarbon ? $dateFrom : '',
                'date_to' => $toCarbon ? $dateTo : '',
                'search' => $search,
                'event' => $event,
                'payment_method_type' => $paymentMethodType,
                'payment_status' => $paymentStatus,
                'include_tests' => $includeTests ? '1' : '0',
            ],
            'kpis' => $kpis,
            'tabCounts' => $tabCounts,
            'tenants' => Tenant::orderBy('name')->get(['id', 'name']),
            'records' => $records,
        ];
    }

    /**
     * Build filtered AuthLog query.
     */
    private function buildAuthQuery(
        ?int $tenantId,
        ?Carbon $fromCarbon,
        ?Carbon $toCarbon,
        string $search,
        string $event
    ): Builder {
        $query = AuthLog::query();
        $this->applyDateAndTenant($query, $tenantId, $fromCarbon, $toCarbon);

        if ($event !== '' && in_array($event, ['login', 'logout', 'login_failed', 'session_replaced', 'registered'], true)) {
            $query->where('event', $event);
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('email', 'like', $like)
                    ->orWhere('ip_address', 'like', $like)
                    ->orWhereHas('user', fn (Builder $u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like))
                    ->orWhereHas('tenant', fn (Builder $t) => $t->where('name', 'like', $like));
            });
        }

        return $query;
    }

    /**
     * Build filtered BillingTransaction query for payments or failures tab.
     *
     * @param  list<string>  $allowedStatuses
     */
    private function buildBillingQuery(
        array $allowedStatuses,
        ?int $tenantId,
        ?Carbon $fromCarbon,
        ?Carbon $toCarbon,
        string $search,
        string $paymentMethodType,
        string $paymentStatus,
        bool $includeTests
    ): Builder {
        $query = BillingTransaction::withoutGlobalScope('tenant')
            ->whereIn('status', $allowedStatuses);

        $this->applyDateAndTenant($query, $tenantId, $fromCarbon, $toCarbon);

        if (!$includeTests) {
            $query->where(function (Builder $q): void {
                $q->whereNull('purpose')->orWhere('purpose', '!=', 'diagnostic_test');
            });
        }

        if (in_array($paymentMethodType, ['CARD', 'PSE'], true)) {
            $query->where('payment_method_type', $paymentMethodType);
        }

        if ($paymentStatus !== '' && in_array($paymentStatus, $allowedStatuses, true)) {
            $query->where('status', $paymentStatus);
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('reference', 'like', $like)
                    ->orWhere('wompi_transaction_id', 'like', $like)
                    ->orWhere('status_message', 'like', $like)
                    ->orWhereHas('tenant', fn (Builder $t) => $t->where('name', 'like', $like)->orWhere('email', 'like', $like));
            });
        }

        return $query;
    }

    /**
     * Apply tenant and date range filters to a query.
     */
    private function applyDateAndTenant(
        Builder $query,
        ?int $tenantId,
        ?Carbon $fromCarbon,
        ?Carbon $toCarbon
    ): void {
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        if ($fromCarbon !== null) {
            $query->where('created_at', '>=', $fromCarbon);
        }

        if ($toCarbon !== null) {
            $query->where('created_at', '<=', $toCarbon);
        }
    }

    /**
     * Safely parse YYYY-MM-DD into startOfDay / endOfDay Carbon instance.
     */
    private function parseDate(string $value, bool $endOfDay): ?Carbon
    {
        if ($value === '') {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('Y-m-d', $value);
            if ($date === false) {
                return null;
            }

            return $endOfDay ? $date->endOfDay() : $date->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
