<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Menu;
use App\Services\DeletionService;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class MenuController extends Controller
{
    /** Hapus menu (masuk Sampah). Kasir/Waiters wajib mengirim `password` (password hapus); Owner/Manager tidak. */
    public function destroy(Request $request, int $id, DeletionService $deletion): JsonResponse
    {
        abort_unless(Access::can($request->user(), 'menus', 'delete'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300'], 'password' => ['nullable', 'string', 'max:100']]);
        $menu = Menu::findOrFail($id);

        try {
            $deletion->deleteMenu($menu, $data['reason'], $request->user(), $data['password'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Menu dihapus. Bisa dipulihkan dari Sampah di web.']);
    }
}
