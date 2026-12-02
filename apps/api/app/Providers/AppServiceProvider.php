<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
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
        // Reset links open the SPA (which may live on another origin in dev). The token goes in the
        // fragment so it never reaches proxy access logs.
        ResetPassword::createUrlUsing(fn ($user, string $token) => config('app.frontend_url').'/reset-password#'.http_build_query(['token' => $token, 'email' => $user->getEmailForPasswordReset()]));
    }
}
