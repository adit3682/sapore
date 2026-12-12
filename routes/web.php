<?php

use App\Models\User;
use App\Support\Impersonation;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return redirect('/admin');
});

Route::middleware(['web', 'auth'])->group(function () {
    Route::post('/admin/impersonate/{user}', function (User $user) {
        $owner = auth()->user();
        abort_unless($owner instanceof User && Impersonation::canSwitchTo($owner, $user), 403);

        Impersonation::start($owner, $user);

        Notification::make()
            ->info()
            ->title("Masuk sebagai {$user->name}")
            ->body("Sesi tetap terdeteksi sebagai Owner ({$owner->name}).")
            ->send();

        return redirect('/admin');
    })->name('impersonate.start');

    Route::post('/admin/impersonate-leave', function () {
        $owner = Impersonation::leave();
        abort_unless($owner !== null, 403);

        Notification::make()
            ->success()
            ->title('Kembali ke akun Owner')
            ->send();

        return redirect('/admin');
    })->name('impersonate.leave');
});

// Foto menu/paket tetap terbuka walau `php artisan storage:link` belum dijalankan atau gagal (mis. Windows tanpa hak admin,
// atau hosting yang melarang symlink). Bila symlink ada, server web melayani file langsung dan rute ini tidak terpakai.
// Hanya folder gambar aplikasi, dan nama file sederhana tanpa garis miring atau diawali titik (tidak bisa keluar folder).
Route::get('/storage/{path}', function (string $path) {
    abort_unless(preg_match('#^(menu-images|package-images|payment-images)/[A-Za-z0-9_\-][A-Za-z0-9._\-]*$#', $path) === 1, 404);

    $disk = Storage::disk('public');
    abort_unless($disk->exists($path), 404);

    return $disk->response($path, null, ['Cache-Control' => 'public, max-age=86400']);
})->where('path', '.*')->name('media.fallback');