<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\RecapService;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rekap Harian untuk aplikasi: angka yang sama dengan halaman web, plus teks siap cetak. */
class RecapController extends Controller
{
    public function index(Request $request, RecapService $recap): JsonResponse
    {
        abort_unless(Access::can($request->user(), 'recap', 'view'), 403);
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'paper' => ['nullable', 'in:58,80']]);
        $branchId = Access::apiBranch($request->user(), $request->query('branch_id'));
        abort_if($branchId === null, 422, 'Pilih cabang dulu.');

        $data = $recap->daily($branchId, $request->query('date') ?: today()->toDateString());

        return response()->json(['data' => $data, 'text' => $recap->text($data, $request->query('paper') === '80' ? 48 : 32)]);
    }
}
