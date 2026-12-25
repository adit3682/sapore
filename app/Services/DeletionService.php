<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PackageItem;
use App\Models\User;
use App\Support\Access;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * Hapus yang bisa dipulihkan (Sampah). Owner dan Manager menghapus langsung; role lain harus memasukkan
 * password hapus yang ditentukan Owner (disimpan sebagai hash, tidak bisa dibaca).
 */
class DeletionService
{
    public const SETTING = 'delete_password_hash';

    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function isConfigured(): bool
    {
        return $this->settings->get(self::SETTING) !== null;
    }

    public function setPassword(string $plain): void
    {
        $this->settings->set(self::SETTING, Hash::make($plain));
        Cache::forget(SettingsService::CACHE_KEY);
    }

    public function needsPassword(?User $user): bool
    {
        return ! in_array(Access::roleOf($user), [Role::Owner, Role::Manager], true);
    }

    /** @throws RuntimeException */
    public function authorize(User $actor, ?string $password): void
    {
        if (! $this->needsPassword($actor)) {
            return;
        }
        $hash = $this->settings->get(self::SETTING);
        if ($hash === null) {
            throw new RuntimeException('Password hapus belum diatur. Minta Owner mengaturnya di Pengaturan Usaha.');
        }

        $key = 'delete-password:'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new RuntimeException('Terlalu banyak percobaan. Coba lagi dalam '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' menit.');
        }
        if (! Hash::check((string) $password, $hash)) {
            RateLimiter::hit($key, 300);
            throw new RuntimeException('Password hapus salah.');
        }
        RateLimiter::clear($key);
    }

    /** Tampilkan tombol Hapus order? Yang sudah dibayar hanya untuk Owner/Manager. */
    public function canDeleteOrder(?User $user, Order $order): bool
    {
        if (! Access::can($user, 'orders', 'delete') || $order->returns()->exists()) {
            return false;
        }

        return in_array($order->status, [OrderStatus::Open, OrderStatus::Void], true) || ! $this->needsPassword($user);
    }

    public function deleteOrder(Order $order, string $reason, ?User $actor = null, ?string $password = null): void
    {
        $actor ??= auth()->user();
        $reason = trim($reason);
        if (! $actor || ! Access::can($actor, 'orders', 'delete')) {
            throw new RuntimeException('Akun ini tidak boleh menghapus order.');
        }
        if (mb_strlen($reason) < 3) {
            throw new RuntimeException('Alasan penghapusan wajib diisi.');
        }
        if ($order->returns()->exists()) {
            throw new RuntimeException('Order ini punya retur, jadi tidak bisa dihapus.');
        }
        if (! $this->canDeleteOrder($actor, $order)) {
            throw new RuntimeException('Order yang sudah dibayar hanya bisa dihapus Owner atau Manager.');
        }
        $this->authorize($actor, $password);

        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $reason, $actor) {
            if ($order->status === OrderStatus::Open) {
                // masih menahan stok: batalkan dulu (bahan kembali, atau waste bila sudah dikerjakan)
                app(OrderService::class)->void($order, "Dihapus: {$reason}", $actor);
            }
            $order->refresh();
            $order->forceFill(['deleted_by' => $actor->id, 'delete_reason' => mb_substr($reason, 0, 300)])->save();
            $order->delete();
        });
    }

    public function deleteMenu(Menu $menu, string $reason, ?User $actor = null, ?string $password = null): void
    {
        $actor ??= auth()->user();
        $reason = trim($reason);
        if (! $actor || ! Access::can($actor, 'menus', 'delete')) {
            throw new RuntimeException('Akun ini tidak boleh menghapus menu.');
        }
        if (mb_strlen($reason) < 3) {
            throw new RuntimeException('Alasan penghapusan wajib diisi.');
        }
        $this->authorize($actor, $password);

        $orders = OrderItem::where('item_type', 'menu')->where('item_id', $menu->id)
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Open->value))
            ->with('order')->get()->pluck('order.number')->unique()->values();
        if ($orders->isNotEmpty()) {
            throw new RuntimeException('Menu masih ada di order yang belum dibayar: '.$orders->take(5)->implode(', ').'. Selesaikan atau batalkan order itu dulu.');
        }
        $packages = PackageItem::where('menu_id', $menu->id)->with('package')->get()->pluck('package.name')->filter()->unique()->values();
        if ($packages->isNotEmpty()) {
            throw new RuntimeException('Menu masih dipakai paket: '.$packages->take(5)->implode(', ').'. Keluarkan dari paket dulu.');
        }

        $menu->forceFill(['deleted_by' => $actor->id, 'delete_reason' => mb_substr($reason, 0, 300)])->save();
        $menu->delete();
    }
}
