<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final class Impersonation
{
    public const OWNER_ID_KEY = 'impersonator_owner_id';
    public const OWNER_NAME_KEY = 'impersonator_owner_name';

    private static bool $transitioning = false;

    public static function isTransitioning(): bool
    {
        return self::$transitioning;
    }

    public static function isImpersonating(): bool
    {
        return session()->has(self::OWNER_ID_KEY);
    }

    public static function owner(): ?User
    {
        $id = session(self::OWNER_ID_KEY);
        if (! $id) {
            return null;
        }

        $owner = User::find($id);
        if (! $owner || ! $owner->is_active || Access::roleOf($owner) !== Role::Owner) {
            self::forget();

            return null;
        }

        return $owner;
    }

    public static function ownerName(): ?string
    {
        return session(self::OWNER_NAME_KEY);
    }

    public static function canSwitchTo(?User $actor, User $target): bool
    {
        if (! $actor || self::isImpersonating()) {
            return false;
        }

        if (Access::isSuperAdmin($target)) {
            return false;
        }

        // Super Admin boleh masuk sebagai siapa pun (termasuk Owner); Owner hanya sebagai non-Owner
        return Access::roleOf($actor) === Role::Owner
            && $actor->is_active !== false
            && $target->is_active !== false
            && $target->id !== $actor->id
            && (Access::isSuperAdmin($actor) || Access::roleOf($target) !== Role::Owner);
    }

    public static function start(User $owner, User $target): void
    {
        abort_unless(self::canSwitchTo($owner, $target), 403);

        self::$transitioning = true;
        try {
            session()->put(self::OWNER_ID_KEY, $owner->id);
            session()->put(self::OWNER_NAME_KEY, $owner->name);

            Auth::guard('web')->login($target);
            session()->put('password_hash_web', $target->getAuthPassword());

            LoginActivity::impersonated($owner, $target);
            \App\Models\AuditLog::record('impersonate', ['target_id' => $target->id, 'target' => $target->email], $owner->id);
        } finally {
            self::$transitioning = false;
        }
    }

    public static function leave(): ?User
    {
        $owner = self::owner();
        $current = Auth::guard('web')->user();

        self::forget();

        if (! $owner) {
            return null;
        }

        self::$transitioning = true;
        try {
            Auth::guard('web')->login($owner);
            session()->put('password_hash_web', $owner->getAuthPassword());

            if ($current instanceof User && $current->id !== $owner->id) {
                LoginActivity::returnedToOwner($owner, $current);
            }
        } finally {
            self::$transitioning = false;
        }

        return $owner;
    }

    public static function forget(): void
    {
        session()->forget([self::OWNER_ID_KEY, self::OWNER_NAME_KEY]);
    }
}