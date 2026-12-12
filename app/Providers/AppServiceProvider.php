<?php

namespace App\Providers;

use App\Models\Menu;
use App\Models\Package;
use App\Models\User;
use App\Support\LoginActivity;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Resources\Json\JsonResource;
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
        if ($this->app->environment('production')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }
        JsonResource::withoutWrapping();

        // Log login panel web (guard web). Login aplikasi kasir (API) dicatat di AuthController.
        Event::listen(Attempting::class, function (Attempting $e) {
            if ($e->guard === 'web') {
                LoginActivity::capturePassword($e->credentials['password'] ?? null);
            }
        });
        Event::listen(Login::class, function (Login $e) {
            if ($e->guard === 'web' && $e->user instanceof User) {
                LoginActivity::success($e->user, 'web');
            }
        });
        Event::listen(Failed::class, function (Failed $e) {
            if ($e->guard === 'web') {
                LoginActivity::failed(
                    $e->credentials['email'] ?? null,
                    $e->user instanceof User ? $e->user : null,
                    'web',
                    null,
                    null,
                    $e->credentials['password'] ?? null,
                );
            }
        });

        Relation::enforceMorphMap([
            'menu' => Menu::class,
            'package' => Package::class,
            'user' => User::class,
        ]);
    }
}