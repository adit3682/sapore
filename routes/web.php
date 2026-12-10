<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return redirect('/admin');
});

// Foto menu/paket tetap terbuka walau `php artisan storage:link` belum dijalankan atau gagal (mis. Windows tanpa hak admin,
// atau hosting yang melarang symlink). Bila symlink ada, server web melayani file langsung dan rute ini tidak terpakai.
// Hanya dua folder foto, dan nama file sederhana tanpa garis miring atau diawali titik (tidak bisa keluar folder).
Route::get('/storage/{path}', function (string $path) {
    abort_unless(preg_match('#^(menu-images|package-images)/[A-Za-z0-9_\-][A-Za-z0-9._\-]*$#', $path) === 1, 404);

    $disk = Storage::disk('public');
    abort_unless($disk->exists($path), 404);

    return $disk->response($path, null, ['Cache-Control' => 'public, max-age=86400']);
})->where('path', '.*')->name('media.fallback');
