<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OrderActionRequest;
use App\Services\SettingsService;
use App\Services\TableService;
use Illuminate\Http\JsonResponse;

class TableController extends Controller
{
    /**
     * Daftar meja cabang kasir beserta status terisi. `enabled`=false berarti fitur meja mati (aplikasi memakai teks bebas).
     * `required`=true berarti Dine In wajib memilih meja.
     */
    public function index(OrderActionRequest $request): JsonResponse
    {
        $settings = app(SettingsService::class);
        $enabled = $settings->tablesEnabled();
        $branchId = $request->user()->branch_id;

        $tables = ($enabled && $branchId) ? app(TableService::class)->board((int) $branchId) : collect();

        return response()->json([
            'enabled' => $enabled,
            'required' => $settings->tableRequired(),
            'data' => $tables->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'area' => $t->area,
                'capacity' => $t->capacity,
                'occupied' => $t->openOrder !== null,
                'order_uuid' => $t->openOrder?->uuid,
                'order_number' => $t->openOrder?->number,
            ])->values(),
        ]);
    }
}
