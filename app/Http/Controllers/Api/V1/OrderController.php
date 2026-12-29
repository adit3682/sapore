<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OrderActionRequest;
use App\Http\Requests\Api\V1\PayOrderRequest;
use App\Http\Requests\Api\V1\ReturnOrderRequest;
use App\Http\Requests\Api\V1\StoreOrderRequest;
use App\Http\Requests\Api\V1\VoidOrderRequest;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Order;
use App\Services\OrderReturnService;
use App\Services\OrderService;
use App\Services\ReceiptService;
use App\Support\Access;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders, private readonly OrderReturnService $returns)
    {
    }

    public function index(OrderActionRequest $request): AnonymousResourceCollection
    {
        $orders = Order::with(['items', 'returns.items', 'tickets', 'cashier'])
            ->when($request->query('kitchen_status'), fn ($q, $st) => $q->whereHas('tickets', fn ($t) => $t->where('status', $st)))
            ->when(Access::branchScope($request->user()) !== null, fn ($q) => $q->where('branch_id', Access::branchScope($request->user())))
            ->when(Access::branchScope($request->user()) === null && $request->query('branch_id'), fn ($q) => $q->where('branch_id', (int) $request->query('branch_id')))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('date'), fn ($q, $d) => $q->whereDate('created_at', $d))
            ->latest('id')->limit(100)->get();

        return OrderResource::collection($orders);
    }

    public function show(OrderActionRequest $request, string $uuid): OrderResource
    {
        return new OrderResource($this->find($request, $uuid));
    }

    /**
     * Buat order (idempoten per uuid). Bila `pay` diisi, order langsung dibayar.
     * Bila pembayaran gagal, order tetap tersimpan Open dan responsnya 422 berisi order itu,
     * sehingga klien cukup memanggil /pay lagi tanpa membuat order baru.
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        try {
            $order = $this->orders->create($request->orderHeader(), $request->validated('items'), $request->user());
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
        $created = $order->wasRecentlyCreated;

        if ($pay = $request->validated('pay')) {
            if (! $this->orders->canPay($request->user())) {
                return $this->fail(new \RuntimeException('Akun ini tidak boleh menerima pembayaran.'), $order);
            }
            try {
                $order = $this->orders->pay($order, $pay['method'], $pay['amount_paid'] ?? null, $request->user()->id);
            } catch (\Throwable $e) {
                return $this->fail($e, $order);
            }
        }

        return (new OrderResource($order->load('items')))->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * Ganti isi order yang masih Open (tambah/ubah/kurangi pesanan, pindah atau lepas meja). Order yang sudah dibayar atau
     * di-void ditolak (422). Dapur menerima item tambahan sesuai pengaturan Cetak Dapur "saat order dibuat".
     */
    public function update(\App\Http\Requests\Api\V1\UpdateOrderRequest $request, string $uuid): JsonResponse
    {
        $order = $this->find($request, $uuid);
        try {
            $order = $this->orders->replaceItems(
                $order,
                $request->validated('items'),
                $request->orderHeader(),
                $request->user(),
                $request->validated('mode'),
                $request->validated('reason'),
            );
        } catch (\Throwable $e) {
            return $this->fail($e, $order);
        }

        return (new OrderResource($order->load('items')))->response();
    }

    public function pay(PayOrderRequest $request, string $uuid): JsonResponse
    {
        $order = $this->find($request, $uuid);

        try {
            $order = $this->orders->pay($order, $request->validated('method'), $request->validated('amount_paid'), $request->user()->id);
        } catch (\Throwable $e) {
            return $this->fail($e, $order);
        }

        return (new OrderResource($order))->response();
    }

    public function void(VoidOrderRequest $request, string $uuid): JsonResponse
    {
        $order = $this->find($request, $uuid);

        try {
            $order = $this->orders->void(
                $order,
                $request->validated('reason'),
                $request->user(),
                $request->validated('mode') ?? 'waste',
            );
        } catch (\Throwable $e) {
            return $this->fail($e, $order);
        }

        return (new OrderResource($order->load('items')))->response();
    }

    /**
     * Retur order yang sudah dibayar (Owner/Manager). Idempoten per uuid retur: 201 = baru, 200 = sudah pernah.
     * mode: waste (bawaan, makanan dibuang) | restock (bahan kembali ke stok).
     */
    public function refund(ReturnOrderRequest $request, string $uuid): JsonResponse
    {
        $order = $this->find($request, $uuid);

        try {
            $return = $this->returns->create($order, $request->payload(), $request->user());
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\Throwable $e) {
            return $this->fail($e, $order);
        }

        return (new OrderResource($this->find($request, $uuid)))->response()->setStatusCode($return->wasRecentlyCreated ? 201 : 200);
    }

    /** Data struk untuk dicetak (kertas thermal). Hanya order yang sudah dibayar. */
    public function receipt(OrderActionRequest $request, string $uuid, ReceiptService $receipts): JsonResponse
    {
        try {
            return response()->json(['data' => $receipts->build($this->find($request, $uuid))]);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    /** Data struk retur (kertas thermal). */
    public function returnReceipt(OrderActionRequest $request, string $uuid, string $returnUuid, ReceiptService $receipts): JsonResponse
    {
        $return = $this->find($request, $uuid)->returns->firstWhere('uuid', $returnUuid);
        abort_if($return === null, 404);

        return response()->json(['data' => $receipts->buildReturn($return)]);
    }

    /**
     * Cetak struk dapur untuk order ini. ?trigger=receipt dipanggil aplikasi kasir setelah mencetak struk (hanya mencetak bila
     * pengaturan "ikut tercetak saat struk dicetak" aktif dan order belum pernah ke dapur); tanpa parameter = tombol manual.
     */
    public function printKitchen(OrderActionRequest $request, string $uuid, \App\Services\PrintService $print): JsonResponse
    {
        if (! Access::can($request->user(), 'pos', 'create')) {
            return response()->json(['message' => 'Akun ini tidak boleh mencetak ke dapur.'], 403);
        }
        $order = $this->find($request, $uuid);
        $jobs = $print->kitchen($order, $request->query('trigger') === 'receipt' ? 'receipt' : 'manual', $request->user());

        return response()->json([
            'printed' => $jobs->isNotEmpty(),
            'jobs' => $jobs->map(fn ($j) => ['id' => $j->id, 'title' => $j->title, 'status' => $j->status])->values(),
        ]);
    }

    /** Hapus order (masuk Sampah). `reason` wajib; `password` (password hapus) wajib untuk kasir/waiters. */
    public function destroy(OrderActionRequest $request, string $uuid, \App\Services\DeletionService $deletion): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300'], 'password' => ['nullable', 'string', 'max:100']]);

        try {
            $deletion->deleteOrder($this->find($request, $uuid), $data['reason'], $request->user(), $data['password'] ?? null);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Order dihapus. Bisa dipulihkan dari Sampah di web.']);
    }

    private function find(Request $request, string $uuid): Order
    {
        return Order::with(['items', 'returns.items', 'tickets'])->where('uuid', $uuid)
            ->when(Access::branchScope($request->user()) !== null, fn ($q) => $q->where('branch_id', Access::branchScope($request->user())))->firstOrFail();
    }

    private function fail(\Throwable $e, ?Order $order = null): JsonResponse
    {
        if (! ($e instanceof \RuntimeException || $e instanceof \InvalidArgumentException)) {
            throw $e; // kesalahan sistem: biarkan ditangani handler (500)
        }

        return response()->json(array_filter([
            'message' => $e->getMessage(),
            'order' => $order ? new OrderResource($order->load('items')) : null,
        ]), 422);
    }
}