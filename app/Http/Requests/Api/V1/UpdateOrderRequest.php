<?php

namespace App\Http\Requests\Api\V1;

use App\Services\OrderService;
use Illuminate\Foundation\Http\FormRequest;

/** Mengganti isi order yang masih Open (order tersimpan dilanjutkan/ditambah). Harga selalu dihitung ulang oleh server. */
class UpdateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(OrderService::class)->canSell($this->user());
    }

    public function rules(): array
    {
        return [
            'order_type' => ['nullable', 'in:dine_in,take_away'],
            'table_label' => ['nullable', 'string', 'max:30'],
            'customer_name' => ['nullable', 'string', 'max:80'],
            'dining_table_id' => ['nullable', 'integer'], // kunci boleh ada dengan nilai null = lepas meja
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.type' => ['required', 'in:menu,package'],
            'items.*.id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.notes' => ['nullable', 'string', 'max:120'], // catatan per item, mis. Panas / Dingin
            'mode' => ['nullable', 'in:waste,restock'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ];
    }

    /** @return array<string, mixed> */
    public function orderHeader(): array
    {
        return $this->safe()->only(['order_type', 'table_label', 'customer_name', 'dining_table_id']);
    }
}
