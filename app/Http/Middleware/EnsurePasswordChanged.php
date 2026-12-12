<?php

namespace App\Http\Middleware;

use App\Filament\Pages\ChangePassword;
use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Panel web: selama must_change_password = true, semua halaman dialihkan ke Ganti Password
 * (kecuali halaman itu sendiri, keluar/logout, permintaan Livewire, atau saat Owner sedang alih akun).
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->must_change_password && ! Impersonation::isImpersonating()) {
            if ($request->is('livewire*') || $request->routeIs('filament.*.pages.ganti-password', 'filament.*.auth.logout', 'impersonate.leave')) {
                return $next($request);
            }

            return redirect(ChangePassword::getUrl());
        }

        return $next($request);
    }
}