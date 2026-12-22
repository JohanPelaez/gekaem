<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Dashboard\GetDashboardStatsAction;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * Display the main gipPyme dashboard with KPIs and recent orders.
     */
    public function index(Request $request, GetDashboardStatsAction $action): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $tenant = $user?->currentTenant();

        if ($tenant === null) {
            return Inertia::render('Dashboard', $action->emptyPayload());
        }

        if ($request->hasSession() && $request->session()->get('tenant_id') !== $tenant->id) {
            $request->session()->put('tenant_id', $tenant->id);
        }

        Tenant::ensureDefaultData($tenant->id);

        return Inertia::render('Dashboard', $action->execute($tenant));
    }
}
