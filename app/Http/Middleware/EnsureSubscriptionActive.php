<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubscriptionActive
{
    /**
     * Handle an incoming request and ensure tenant subscription or trial is valid.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        // Superadmins de la plataforma no se bloquean por suscripción de taller
        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        // Rutas excluidas de bloqueo (Facturación, Wompi, cierre de sesión, verificación de sesión y salida de impersonación)
        if (
            $request->routeIs('settings.billing*') ||
            $request->routeIs('billing.*') ||
            $request->routeIs('logout') ||
            $request->routeIs('session.verify') ||
            $request->routeIs('admin.stop-impersonating') ||
            $request->routeIs('super-admin.stop-impersonating') ||
            $request->is('settings/billing*') ||
            $request->is('billing/*') ||
            $request->is('logout') ||
            $request->is('session/verify') ||
            $request->is('admin/stop-impersonating') ||
            $request->is('super-admin/stop-impersonating')
        ) {
            return $next($request);
        }

        /** @var Tenant|null $tenant */
        $tenant = $user->currentTenant();

        if ($tenant === null) {
            return $next($request);
        }

        $status = (string) ($tenant->subscription_status ?? 'trialing');

        $isBlockedByStatus = in_array($status, ['past_due', 'expired', 'canceled', 'unpaid'], true);

        $isBlockedTrial = $status === 'trialing'
            && $tenant->trial_ends_at !== null
            && $tenant->trial_ends_at->copy()->addHours(2)->isPast();

        $isBlockedActivePeriod = $status === 'active'
            && $tenant->current_period_ends_at !== null
            && $tenant->current_period_ends_at->copy()->addHours(2)->isPast();

        if ($isBlockedByStatus || $isBlockedTrial || $isBlockedActivePeriod) {
            if (($request->expectsJson() || $request->ajax()) && !$request->header('X-Inertia')) {
                return response()->json([
                    'subscription_blocked' => true,
                    'subscription_status' => $status,
                    'redirect' => '/settings/billing',
                ], 402);
            }

            $message = $status === 'past_due'
                ? 'Tu último cobro automático fue rechazado por tu entidad bancaria. Reintenta el cobro o actualiza tu tarjeta para reactivar tu taller.'
                : 'Tu periodo de prueba o suscripción ha finalizado. Para continuar gestionando tu taller y acceder a tus pedidos, por favor regulariza tu método de pago.';

            return redirect()->route('settings.billing')->with('error', $message);
        }

        return $next($request);
    }
}
