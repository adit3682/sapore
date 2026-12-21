<?php

namespace App\Http\Requests\Api\V1;

/** Pembatalan order Open. mode & reason dibuat opsional (bawaan aman: waste) demi kompatibilitas APK lama. */
class VoidOrderRequest extends OrderActionRequest
{
    public function rules(): array
    {
        return [
            'mode' => ['nullable', 'in:waste,restock'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ];
    }
}