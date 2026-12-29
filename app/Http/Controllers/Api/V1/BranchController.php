<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Daftar cabang aktif untuk akun pusat (Owner) di aplikasi. */
class BranchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(Access::isCentral($request->user()), 403);

        return response()->json(['data' => Branch::where('is_active', true)->orderBy('name')->get(['id', 'name'])]);
    }
}
