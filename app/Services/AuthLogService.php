<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuthLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthLogService
{
    /**
     * Safely record an authentication event without ever blocking the auth flow.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $event,
        ?User $user,
        ?string $email,
        ?Request $request = null,
        array $metadata = []
    ): void {
        try {
            $tenantId = $this->resolveTenantId($user);

            $safeMetadata = array_diff_key($metadata, array_flip([
                'password',
                'password_confirmation',
                'token',
                'remember_token',
                'active_session_token',
            ]));

            $userAgent = $request?->userAgent();

            AuthLog::create([
                'tenant_id' => $tenantId,
                'user_id' => $user?->id,
                'email' => $email !== null ? Str::limit(trim($email), 191, '') : null,
                'event' => Str::limit($event, 40, ''),
                'ip_address' => $request?->ip(),
                'user_agent' => $userAgent !== null ? Str::limit($userAgent, 250, '') : null,
                'metadata' => $safeMetadata !== [] ? $safeMetadata : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('AuthLogService: no se pudo registrar el evento de autenticación.', [
                'event' => $event,
                'user_id' => $user?->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Resolve the tenant ID for the given user without throwing.
     */
    private function resolveTenantId(?User $user): ?int
    {
        if ($user === null) {
            return null;
        }

        if (!empty($user->current_tenant_id)) {
            return (int) $user->current_tenant_id;
        }

        $attrTenantId = $user->getAttribute('tenant_id');
        if (!empty($attrTenantId) && is_numeric($attrTenantId)) {
            return (int) $attrTenantId;
        }

        if (!$user->isSuperAdmin()) {
            $firstTenantId = $user->tenants()->value('tenants.id');
            if ($firstTenantId !== null) {
                return (int) $firstTenantId;
            }
        }

        return null;
    }
}
