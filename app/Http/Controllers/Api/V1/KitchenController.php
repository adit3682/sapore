<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\KitchenTicketResource;
use App\Services\KitchenBoardService;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Layar Dapur/Bar untuk aplikasi: daftar tiket stasiun dan perubahan statusnya. */
class KitchenController extends Controller
{
    public function __construct(private readonly KitchenBoardService $board)
    {
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless(Access::can($request->user(), 'kitchen_screen', 'view'), 403);
        $request->validate(['station' => ['nullable', 'in:food,drink']]);
        $station = $this->board->station($request->user(), $request->query('station'));

        return response()->json([
            'station' => $station,
            'locked' => KitchenBoardService::lockedStation($request->user()) !== null,
            'server_time' => now()->toIso8601String(),
            'tickets' => KitchenTicketResource::collection($this->board->active($request->user(), $station, (int) $request->query('branch_id') ?: null)),
        ]);
    }

    /** POST kitchen/tickets/{id}/{start|ready|served|acknowledge|close} */
    public function transition(Request $request, int $id, string $action): JsonResponse
    {
        abort_unless(Access::can($request->user(), 'kitchen_screen', 'view'), 403);
        $request->validate(['station' => ['nullable', 'in:food,drink']]);
        $station = $this->board->station($request->user(), $request->input('station'));

        try {
            $ticket = $this->board->transition($request->user(), $station, $id, $action);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_if($ticket === null, 404, 'Tiket tidak ditemukan.');

        return response()->json(['ticket' => new KitchenTicketResource($ticket->load(['order.cashier', 'order.branch']))]);
    }
}
