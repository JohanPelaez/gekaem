<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use App\Services\AuthLogService;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            $user = $event->user instanceof User ? $event->user : null;

            app(AuthLogService::class)->record(
                'login',
                $user,
                $user?->email,
                request(),
                ['guard' => $event->guard]
            );
        });

        Event::listen(Failed::class, function (Failed $event): void {
            $user = $event->user instanceof User ? $event->user : null;
            $email = isset($event->credentials['email']) && is_string($event->credentials['email'])
                ? $event->credentials['email']
                : $user?->email;

            app(AuthLogService::class)->record(
                'login_failed',
                $user,
                $email,
                request(),
                ['guard' => $event->guard]
            );
        });

        Event::listen(Logout::class, function (Logout $event): void {
            $req = request();
            if ($req->attributes->get('skip_logout_audit')) {
                return;
            }

            $user = $event->user instanceof User ? $event->user : null;

            app(AuthLogService::class)->record(
                'logout',
                $user,
                $user?->email,
                $req,
                ['guard' => $event->guard]
            );
        });

        Event::listen(Registered::class, function (Registered $event): void {
            $user = $event->user instanceof User ? $event->user : null;

            app(AuthLogService::class)->record(
                'registered',
                $user,
                $user?->email,
                request()
            );
        });
    }
}
