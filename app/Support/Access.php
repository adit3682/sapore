<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Satu-satunya sumber kebenaran hak akses (matriks Langkah 10) dan penguncian cabang.
 *
 * Kemampuan: view, create, update, delete, ditambah kemampuan khusus modul
 * (approve, submit, void, waste, adjust, confirm, generate_pr).
 * Resource, halaman, dan aksi memanggil Access::can(); jangan menulis cek peran sendiri-sendiri.
 */
final class Access
{
    /** @return array<string, array<string, string[]>> */
    public static function matrix(): array
    {
        $r = ['view'];
        $cr = ['view', 'create'];
        $crud = ['view', 'create', 'update', 'delete'];

        return [
            'branches' => ['owner' => $crud],
            'settings' => ['owner' => ['view', 'update']], // Pengaturan Usaha: tarif umum, target food cost, struk
        'operating_hours' => ['manager' => ['view', 'update']], // Jam Operasional per cabang (hanya Manager)
            'login_logs' => ['owner' => ['view']], // Log Login: login terakhir dan percobaan gagal semua user
            'users' => ['owner' => $crud, 'manager' => $crud], // manager dibatasi lagi oleh UserAdminService
            'master_data' => ['owner' => $crud, 'manager' => $crud, 'chef' => $r, 'inventory' => $crud],
            'recipes' => ['owner' => $crud, 'manager' => $crud, 'chef' => $crud],
            'menus' => ['owner' => $crud, 'manager' => $crud, 'chef' => $r, 'cashier' => ['view', 'delete'], 'waiter' => ['view', 'delete']], // kasir & waiters: hanya hapus (dengan password hapus)
            'production_plans' => [
                'owner' => [...$crud, 'generate_pr'], 'manager' => [...$crud, 'generate_pr'],
                'chef' => [...$crud, 'generate_pr'], 'inventory' => ['view', 'generate_pr'],
            ],
            'stock' => [
                'owner' => ['view', 'waste'], 'manager' => ['view', 'waste'],
                'chef' => $r, 'inventory' => ['view', 'waste', 'adjust'],
            ],
            'stock_movements' => ['owner' => $r, 'manager' => $r, 'chef' => $r, 'inventory' => $r],
            'goods_receipts' => ['owner' => $cr, 'manager' => $cr, 'inventory' => $cr],
            // PR dibuat dari Rencana Produksi (generate_pr). "submit" = mengajukan PR draft supaya bisa diputuskan.
            'purchase_requests' => [
                'owner' => ['view', 'create', 'submit', 'approve'], 'manager' => ['view', 'create', 'submit', 'approve'],
                'chef' => ['view', 'create', 'submit'], 'inventory' => ['view', 'create', 'submit'],
                // semua role boleh mengajukan kebutuhan; mereka hanya melihat pengajuannya sendiri
                'cashier' => ['view', 'create', 'submit'], 'waiter' => ['view', 'create', 'submit'],
                'kitchen' => ['view', 'create', 'submit'], 'bar' => ['view', 'create', 'submit'],
            ],
            'stock_opnames' => [
                'owner' => [...$crud, 'confirm'], 'manager' => [...$crud, 'confirm'], 'inventory' => [...$crud, 'confirm'],
            ],
            'printers' => ['owner' => $crud, 'manager' => ['view', 'create', 'update']], // Printer jaringan (kasir/dapur)
            'print_jobs' => [ // Antrean Cetak: lihat dan kirim ulang yang gagal
                'owner' => ['view', 'update'], 'manager' => ['view', 'update'], 'cashier' => ['view', 'update'], 'chef' => ['view'],
            ],
            'recap' => ['owner' => ['view'], 'manager' => ['view'], 'cashier' => ['view'], 'waiter' => ['view']], // Rekap Harian
            'payment_accounts' => ['owner' => $crud, 'manager' => ['view', 'create', 'update'], 'cashier' => $r], // Rekening & QRIS
            'table_status' => [ // mengosongkan meja yang sudah dibayar
                'owner' => ['view', 'update'], 'manager' => ['view', 'update'], 'cashier' => ['view', 'update'], 'chef' => ['view'], 'waiter' => ['view', 'update'],
            ],
            'tables' => ['owner' => $crud, 'manager' => $crud, 'chef' => $r, 'cashier' => $r, 'waiter' => $r], // Manajemen Meja
            'daily_stock' => [ // Stok Menu Harian: kuota porsi per hari
                'owner' => $crud, 'manager' => $crud, 'chef' => ['view', 'create', 'update'], 'cashier' => $r, 'waiter' => $r,
            ],
            'pos' => ['owner' => $cr, 'manager' => $cr, 'cashier' => $cr, 'waiter' => $cr],
            // Layar Dapur / Bar: melihat tiket stasiunnya dan mengubah statusnya
            'kitchen_screen' => ['owner' => ['view', 'update'], 'manager' => ['view', 'update'], 'kitchen' => ['view', 'update'], 'bar' => ['view', 'update']],
            'orders' => [
                'owner' => ['view', 'void', 'refund', 'delete'], 'manager' => ['view', 'void', 'refund', 'delete'], 'cashier' => ['view', 'void', 'delete'], 'waiter' => ['view', 'void', 'delete'],
            ],
            // Sampah: order dan menu yang dihapus. Memulihkan: Owner & Manager. Membuang permanen: Owner.
            'trash' => ['owner' => ['view', 'restore', 'purge'], 'manager' => ['view', 'restore']],
        ];
    }

    public static function roleOf(?User $user): ?Role
    {
        if (! $user) {
            return null;
        }

        $role = $user->role instanceof Role ? $user->role : Role::tryFrom((string) $user->role);

        // Super Admin memegang semua hak Owner (cek peran lain di seluruh aplikasi tetap berlaku)
        return $role === Role::SuperAdmin ? Role::Owner : $role;
    }

    public static function can(?User $user, string $module, string $ability): bool
    {
        $role = self::roleOf($user);
        if (! $role || $user->is_active === false) {
            return false;
        }

        return in_array($ability, self::matrix()[$module][$role->value] ?? [], true);
    }

    /** @param array<int, Role> $roles */
    public static function hasRole(?User $user, array $roles): bool
    {
        return $user && $user->is_active !== false && in_array(self::roleOf($user), $roles, true);
    }

    /**
     * Penguncian cabang.
     *  null  = akun pusat (Owner tanpa cabang): melihat semua cabang.
     *  int   = hanya cabang itu.
     *  -1    = akun non-Owner yang tidak punya cabang: tidak melihat apa pun (gagal aman, bukan "semua").
     */
    public static function branchScope(?User $user): ?int
    {
        if (! $user) {
            return -1;
        }
        if (self::roleOf($user) === Role::Owner) {
            return null;
        }
        if ($user->branch_id) {
            return (int) $user->branch_id;
        }

        return -1;
    }

    /** Super Admin sungguhan (bukan Owner): satu-satunya yang boleh membuka pemantauan, backup, dan perbaikan. */
    public static function isSuperAdmin(?User $user): bool
    {
        if (! $user || $user->is_active === false) {
            return false;
        }
        $role = $user->role instanceof Role ? $user->role : Role::tryFrom((string) $user->role);

        return $role === Role::SuperAdmin;
    }

    public static function isCentral(?User $user): bool
    {
        return self::branchScope($user) === null;
    }

    /** Cabang yang berlaku untuk permintaan API: akun cabang terkunci; akun pusat boleh memilih lewat ?branch_id. */
    public static function apiBranch(?User $user, mixed $requested): ?int
    {
        $scope = self::branchScope($user);
        if ($scope !== null) {
            return $scope > 0 ? $scope : null;
        }
        $id = (int) ($requested ?: $user?->branch_id);

        return $id > 0 ? $id : null;
    }

    /** @return Collection<int, string> id => nama cabang yang boleh dipilih pengguna */
    public static function branchOptions(?User $user): Collection
    {
        $scope = self::branchScope($user);

        return Branch::query()
            ->when($scope !== null, fn ($q) => $q->whereKey($scope))
            ->orderBy('name')->pluck('name', 'id');
    }
}
