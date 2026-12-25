<?php

namespace App\Services;

use App\Enums\PurchaseRequestStatus;
use App\Enums\Role;
use App\Models\Ingredient;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Alur status Purchase Request. Persetujuan hanya untuk Owner / Manager. */
class PurchaseRequestService
{
    public function canApprove(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        $role = $user->role instanceof Role ? $user->role : Role::tryFrom((string) $user->role);

        return in_array($role, [Role::Owner, Role::Manager], true);
    }

    /**
     * Pengajuan manual oleh role mana pun: daftar bahan (satuan dasar) dan/atau catatan barang lain.
     * Persetujuan tetap Owner / Manager.
     *
     * @param  array{items?: array, notes?: ?string, branch_id?: ?int, submit_now?: bool}  $data
     */
    public function createManual(array $data, User $by): PurchaseRequest
    {
        $items = array_values(array_filter($data['items'] ?? [], fn ($i) => ! empty($i['ingredient_id']) && is_numeric($i['qty'] ?? null) && bccomp((string) $i['qty'], '0', 3) > 0));
        $notes = trim((string) ($data['notes'] ?? ''));
        if (! $items && $notes === '') {
            throw new RuntimeException('Isi minimal satu bahan atau tulis catatan barang yang dibutuhkan.');
        }
        $branchId = $by->branch_id ?? ($data['branch_id'] ?? null);
        if (! $branchId) {
            throw new RuntimeException('Pilih cabang untuk pengajuan ini.');
        }

        return DB::transaction(function () use ($items, $notes, $branchId, $by, $data) {
            $pr = PurchaseRequest::create([
                'branch_id' => $branchId, 'status' => PurchaseRequestStatus::Draft,
                'created_by' => $by->id, 'notes' => $notes !== '' ? mb_substr($notes, 0, 500) : null,
            ]);
            $pr->update(['number' => sprintf('PR-%s-%05d', now()->format('Ymd'), $pr->id)]);

            $total = '0';
            foreach ($items as $i) {
                $ingredient = Ingredient::findOrFail($i['ingredient_id']);
                $qty = bcadd((string) $i['qty'], '0', 3);
                $est = bcmul($qty, (string) $ingredient->avg_cost, 2);
                $pr->items()->create([
                    'ingredient_id' => $ingredient->id, 'qty' => $qty, 'unit_id' => $ingredient->base_unit_id, 'estimated_cost' => $est,
                ]);
                $total = bcadd($total, $est, 2);
            }
            $pr->update(['total_estimated' => $total]);

            return ($data['submit_now'] ?? true) ? $this->submit($pr) : $pr;
        });
    }

    public function submit(PurchaseRequest $pr): PurchaseRequest
    {
        $this->assertStatus($pr, PurchaseRequestStatus::Draft);

        return tap($pr)->update(['status' => PurchaseRequestStatus::Submitted]);
    }

    public function approve(PurchaseRequest $pr, User $by): PurchaseRequest
    {
        $this->assertCanApprove($by);
        $this->assertStatus($pr, PurchaseRequestStatus::Submitted);

        return tap($pr)->update([
            'status' => PurchaseRequestStatus::Approved, 'approved_by' => $by->id, 'approved_at' => now(),
        ]);
    }

    public function reject(PurchaseRequest $pr, User $by): PurchaseRequest
    {
        $this->assertCanApprove($by);
        $this->assertStatus($pr, PurchaseRequestStatus::Submitted);

        return tap($pr)->update([
            'status' => PurchaseRequestStatus::Rejected, 'approved_by' => $by->id, 'approved_at' => now(),
        ]);
    }

    private function assertCanApprove(User $user): void
    {
        if (! $this->canApprove($user)) {
            throw new AuthorizationException('Hanya Owner atau Manager yang boleh menyetujui/menolak Purchase Request.');
        }
    }

    private function assertStatus(PurchaseRequest $pr, PurchaseRequestStatus $expected): void
    {
        if ($pr->status !== $expected) {
            throw new RuntimeException("Status Purchase Request harus {$expected->value}.");
        }
    }
}
