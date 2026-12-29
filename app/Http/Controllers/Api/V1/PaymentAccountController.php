<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OrderActionRequest;
use App\Models\PaymentAccount;
use Illuminate\Http\JsonResponse;

class PaymentAccountController extends Controller
{
    /** Tujuan pembayaran non-tunai untuk cabang kasir: QRIS (gambar), rekening bank, catatan kartu. */
    public function index(OrderActionRequest $request): JsonResponse
    {
        $accounts = PaymentAccount::forBranch(\App\Support\Access::apiBranch($request->user(), $request->query('branch_id')))->get();

        return response()->json([
            'data' => $accounts->map(fn ($a) => [
                'id' => $a->id,
                'method' => $a->method,
                'label' => $a->label,
                'account_number' => $a->account_number,
                'account_name' => $a->account_name,
                'image_url' => $a->imageUrl(),
                'note' => $a->note,
            ])->values(),
        ]);
    }
}
