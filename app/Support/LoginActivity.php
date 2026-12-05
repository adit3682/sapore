<?php

namespace App\Support;

use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Mencatat login berhasil/gagal (panel web dan API aplikasi kasir). Kegagalan mencatat tidak boleh menggagalkan login. */
final class LoginActivity
{
    public static function success(User $user, string $channel, ?string $device = null): void
    {
        try {
            $ip = self::ip();
            DB::transaction(function () use ($user, $channel, $device, $ip) {
                LoginLog::create([
                    'user_id' => $user->id, 'email' => $user->email, 'event' => 'login', 'channel' => $channel,
                    'ip' => $ip, 'user_agent' => self::agent(), 'device_name' => $device, 'created_at' => now(),
                ]);
                // Tanpa events/timestamps: ini hanya penanda, bukan perubahan data akun.
                User::whereKey($user->id)->toBase()->update([
                    'last_login_at' => now(), 'last_login_ip' => $ip, 'last_login_channel' => $channel,
                ]);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function failed(?string $email, ?User $user, string $channel, ?string $note = null, ?string $device = null): void
    {
        try {
            LoginLog::create([
                'user_id' => $user?->id, 'email' => $email ? mb_substr($email, 0, 255) : null, 'event' => 'failed',
                'channel' => $channel, 'ip' => self::ip(), 'user_agent' => self::agent(),
                'device_name' => $device, 'note' => $note, 'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function ip(): ?string
    {
        return request()?->ip();
    }

    private static function agent(): ?string
    {
        $ua = request()?->userAgent();

        return $ua ? mb_substr($ua, 0, 255) : null;
    }
}
