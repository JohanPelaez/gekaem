<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\MaterialRequest;
use App\Models\Order;
use App\Models\RawMaterial;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();
        $tenant = $user?->currentTenant();
        $isImpersonating = $request->hasSession() && $request->session()->has('impersonator_id');

        if ($tenant !== null && $request->hasSession()) {
            if ($request->session()->get('tenant_id') !== $tenant->id) {
                $request->session()->put('tenant_id', $tenant->id);
            }
        }

        $activeOrdersCount = 0;
        $materialAlertsCount = 0;
        $pendingMaterialRequestsCount = 0;

        if ($tenant !== null) {
            $activeOrdersCount = Order::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->activeOnBoard()
                ->where('derived_status', '!=', 'delivered')
                ->count();
            $materialAlertsCount = RawMaterial::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->whereColumn('current_stock', '<=', 'min_stock_alert')
                ->count();
            $pendingMaterialRequestsCount = MaterialRequest::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->where('status', 'pending')
                ->count();
        }

        return [
            ...parent::share($request),
            'impersonating' => $isImpersonating,
            'auth' => [
                'impersonating' => $isImpersonating,
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_super_admin' => $user->isSuperAdmin(),
                    'role' => $user->currentRole(),
                    'current_tenant_id' => $tenant?->id ?? $user->current_tenant_id,
                ] : null,
                'tenant' => $tenant ? [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'logo_url' => $tenant->logo_url,
                    'has_logo' => !empty($tenant->logo_path) && $tenant->logo_url !== null,
                    'phone' => $tenant->phone,
                    'daily_productive_minutes' => (int) $tenant->daily_productive_minutes,
                    'daily_hours' => round(((int) $tenant->daily_productive_minutes) / 60, 1),
                    'default_buffer_percent' => (int) $tenant->default_buffer_percent,
                    'settings' => $tenant->settings ?? [],
                    'subscription_status' => $tenant->subscription_status,
                    'plan_type' => $tenant->normalizedPlanType(),
                    'billing_cycle' => $tenant->billing_cycle ?? 'monthly',
                    'trial_ends_at' => $tenant->trial_ends_at?->format('d/m/Y'),
                    'trial_days_remaining' => $tenant->trialDaysRemaining(),
                    'is_trial_expired' => $tenant->isTrialExpired(),
                    'has_payment_method' => $tenant->hasValidPaymentMethod(),
                    'card_brand' => $tenant->card_brand,
                    'card_last_four' => $tenant->card_last_four,
                    'paid_seats' => $tenant->maxCeoSeats() + $tenant->maxWorkerSeats(),
                    'active_users_count' => $tenant->activeUsersCount(),
                ] : null,
                'all_tenants' => ($user !== null && $user->isSuperAdmin())
                    ? Tenant::orderBy('name')->get(['id', 'name', 'slug'])
                    : [],
            ],
            'planQuotas' => $tenant?->getQuotaSummary(),
            'plansCatalog' => config('plans'),
            'senderProfile' => $tenant?->senderProfile(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'info' => fn () => $request->session()->get('info'),
                'trashed' => fn () => (bool) $request->session()->get('trashed', false),
                'limit_reached_addon' => fn () => $request->session()->get('limit_reached_addon'),
            ],
            'counts' => [
                'active_orders' => $activeOrdersCount,
                'raw_material_alerts' => $materialAlertsCount,
                'pending_material_requests' => $pendingMaterialRequestsCount,
            ],
        ];
    }
}
