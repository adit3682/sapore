<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\KitchenTicket;
use App\Models\User;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use RuntimeException;

/** Papan tiket Dapur/Bar: dipakai layar web dan API aplikasi. Role Dapur hanya makanan, Bar hanya minuman. */
class KitchenBoardService
{
    public const ACTIONS = ['start', 'ready', 'served', 'acknowledge', 'close'];

    public static function lockedStation(?User $user): ?string
    {
        return match (Access::roleOf($user)) {
            Role::Kitchen => 'food',
            Role::Bar => 'drink',
            default => null,
        };
    }

    /** Stasiun yang berlaku: terkunci untuk Dapur/Bar, selain itu sesuai permintaan (bawaan Dapur). */
    public function station(?User $user, ?string $requested): string
    {
        return self::lockedStation($user) ?? (isset(KitchenTicket::STATIONS[$requested]) ? $requested : 'food');
    }

    public function query(?User $user, string $station, ?int $branchId = null): Builder
    {
        $scope = Access::branchScope($user) ?? $branchId; // $branchId hanya berlaku untuk akun pusat

        return KitchenTicket::query()->where('station', $station)
            ->whereHas('order', fn ($q) => $q->whereNull('deleted_at')->when($scope !== null, fn ($q) => $q->where('branch_id', $scope)));
    }

    /** @return Collection<int, KitchenTicket> */
    public function active(?User $user, string $station, ?int $branchId = null): Collection
    {
        return $this->query($user, $station, $branchId)->with(['order.cashier', 'order.branch'])
            ->where('updated_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->whereIn('status', KitchenTicket::ACTIVE)
                ->orWhere(fn ($c) => $c->where('status', 'cancelled')->whereNull('closed_at')))
            ->orderBy('created_at')->get();
    }

    /**
     * Ubah status tiket. Mengembalikan tiket, atau null bila tidak ditemukan (di luar cabang/stasiun).
     *
     * @throws RuntimeException bila perpindahan status tidak berlaku
     */
    public function transition(?User $user, string $station, int $id, string $action): ?KitchenTicket
    {
        abort_unless(Access::can($user, 'kitchen_screen', 'update'), 403);
        if (! in_array($action, self::ACTIONS, true)) {
            throw new RuntimeException('Aksi tidak dikenal.');
        }
        $t = $this->query($user, $station)->find($id);
        if (! $t) {
            return null;
        }

        $ok = match ($action) {
            'start' => $t->status === 'new',
            'ready' => in_array($t->status, ['new', 'preparing'], true),
            'served' => $t->status === 'ready',
            'close' => $t->status === 'cancelled',
            'acknowledge' => true,
        };
        if (! $ok) {
            throw new RuntimeException("Tiket berstatus {$t->status}, aksi {$action} tidak berlaku.");
        }

        $t->update(match ($action) {
            'start' => ['status' => 'preparing', 'started_at' => now()],
            'ready' => ['status' => 'ready', 'started_at' => $t->started_at ?? now(), 'ready_at' => now()],
            'served' => ['status' => 'done', 'closed_at' => now()],
            'close' => ['closed_at' => now()],
            'acknowledge' => ['changes' => null, 'changed_at' => null],
        });

        return $t->fresh();
    }
}
