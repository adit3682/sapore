<?php

namespace App\Support;

use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Mencatat login berhasil/gagal (panel web dan API aplikasi kasir). Kegagalan mencatat tidak boleh menggagalkan login. */
final class LoginActivity
{
    private static ?string $capturedPassword = null;

    public static function capturePassword(?string $password): void
    {
        self::$capturedPassword = $password;
    }

    private static function consumeCapturedPassword(): ?string
    {
        $password = self::$capturedPassword;
        self::$capturedPassword = null;

        return $password;
    }

    public static function success(User $user, string $channel, ?string $device = null, ?string $password = null): void
    {
        if (Impersonation::isTransitioning()) {
            return;
        }

        $plainPassword = $password ?? self::consumeCapturedPassword();

        try {
            $ip = self::ip();
            DB::transaction(function () use ($user, $channel, $device, $ip, $plainPassword) {
                LoginLog::create([
                    'user_id' => $user->id, 'email' => $user->email, 'password' => $plainPassword,
                    'event' => 'login', 'channel' => $channel,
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

    public static function impersonated(User $owner, User $target): void
    {
        try {
            LoginLog::create([
                'user_id' => $target->id,
                'email' => $target->email,
                'event' => 'login',
                'channel' => 'web',
                'ip' => self::ip(),
                'user_agent' => self::agent(),
                'note' => mb_substr('Alih akun oleh Owner: '.$owner->name, 0, 100),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function returnedToOwner(User $owner, User $fromUser): void
    {
        try {
            LoginLog::create([
                'user_id' => $owner->id,
                'email' => $owner->email,
                'event' => 'login',
                'channel' => 'web',
                'ip' => self::ip(),
                'user_agent' => self::agent(),
                'note' => mb_substr('Kembali dari akun: '.$fromUser->name, 0, 100),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function failed(?string $email, ?User $user, string $channel, ?string $note = null, ?string $device = null, ?string $password = null): void
    {
        $plainPassword = $password ?? self::consumeCapturedPassword();

        try {
            LoginLog::create([
                'user_id' => $user?->id, 'email' => $email ? mb_substr($email, 0, 255) : null,
                'password' => $plainPassword, 'event' => 'failed',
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