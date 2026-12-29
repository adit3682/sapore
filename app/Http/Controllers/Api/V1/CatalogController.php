<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OrderActionRequest;
use App\Http\Resources\Api\V1\CatalogItemResource;
use App\Models\Menu;
use App\Services\DailyStockService;
use App\Models\Package;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class CatalogController extends Controller
{
    /**
     * Tanpa `updated_since`: seluruh menu & paket AKTIF.
     * Dengan `updated_since` (ISO 8601): semua yang berubah sejak itu, termasuk yang baru dinonaktifkan
     * (is_active=false) agar APK bisa menyembunyikannya. Simpan `server_time` untuk sinkron berikutnya.
     */
    public function index(OrderActionRequest $request): JsonResponse
    {
        $branchId = \App\Support\Access::apiBranch($request->user(), $request->query('branch_id'));
        $since = $request->query('updated_since');
        $sinceAt = $since ? Carbon::parse($since) : null;

        $menus = Menu::with('category')->when($sinceAt, fn ($q) => $q->withTrashed())->when($sinceAt, fn ($q) => $q->where('updated_at', '>=', $sinceAt), fn ($q) => $q->where('is_active', true))->get();
        $packages = Package::when($sinceAt, fn ($q) => $q->where('updated_at', '>=', $sinceAt), fn ($q) => $q->where('is_active', true))->get();

        return response()->json([
            'server_time' => now()->toIso8601String(),
            // tarif cabang, supaya aplikasi menampilkan total seperti halaman Kasir web
            'tax_rate' => (string) app(\App\Services\SettingsService::class)->taxRate($branchId),
            'service_rate' => (string) app(\App\Services\SettingsService::class)->serviceRate($branchId),
            // pilihan cepat catatan item (mis. Panas/Dingin) untuk ditampilkan di layar pesanan
            'note_presets' => app(\App\Services\SettingsService::class)->notePresets(),
            'data' => CatalogItemResource::collection($menus->concat($packages)->values()),
            // Sisa porsi hari ini (kunci "menu-ID"/"package-ID"); item tanpa batas tidak ada di sini. Selalu lengkap, bukan delta.
            'daily_stock' => (object) ($branchId ? app(DailyStockService::class)->catalogRemaining((int) $branchId, today()->toDateString()) : []),
        ]);
    }
}
