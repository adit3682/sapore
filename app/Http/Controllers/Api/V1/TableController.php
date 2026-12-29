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
        $branchId = \App\Support\Access::apiBranch($request->user(), $request->query('branch_id'));

        $tables = ($enabled && $branchId) ? app(TableService::class)->board((int) $branchId) : collect();

        return response()->json([
            'enabled' => $enabled,
            'required' => $settings->tableRequired(),
            'data' => $tables->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'area' => $t->area,
                'capacity' => $t->capacity,
                'occupied' => $t->heldOrder !== null,
                'state' => $t->occupancy(), // free | open (belum dibayar, tidak bisa dipilih) | seated (sudah dibayar, masih terisi)
                'selectable' => $t->occupancy() !== 'open',
                'order_uuid' => $t->heldOrder?->uuid,
                'order_number' => $t->heldOrder?->number,
                'customer_name' => $t->heldOrder?->customer_name,
                'total' => $t->heldOrder ? (string) $t->heldOrder->total : null,
                'since' => ($t->heldOrder?->paid_at ?? $t->heldOrder?->created_at)?->toIso8601String(),
            ])->values(),
        ]);
    }

    /** Kosongkan meja yang sudah dibayar (pelanggan pergi). 422 bila masih ada order belum dibayar. */
    public function release(OrderActionRequest $request, int $id): JsonResponse
    {
        abort_unless(\App\Support\Access::can($request->user(), 'table_status', 'update'), 403);
        $table = \App\Models\DiningTable::where('branch_id', \App\Support\Access::apiBranch($request->user(), $request->query('branch_id')))->findOrFail($id);

        try {
            $n = app(TableService::class)->release($table, $request->user());
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['released' => $n]);
    }
}
