<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/** Akun Super Admin hanya dibuat dari server, tidak lewat menu aplikasi. */
class MakeSuperAdmin extends Command
{
    protected $signature = 'sapore:make-super-admin {email} {--name=Super Admin}';

    protected $description = 'Buat akun Super Admin (atau reset sandinya bila sudah ada)';

    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));
        $existing = User::where('email', $email)->first();
        if ($existing && $existing->role !== 'super_admin' && (string) ($existing->role?->value ?? $existing->role) !== 'super_admin') {
            $this->error('Email ini sudah dipakai akun lain.');

            return self::FAILURE;
        }

        $password = $this->secret('Sandi (minimal 12 karakter)');
        if (strlen((string) $password) < 12) {
            $this->error('Sandi terlalu pendek.');

            return self::FAILURE;
        }
        if ($password !== $this->secret('Ulangi sandi')) {
            $this->error('Sandi tidak sama.');

            return self::FAILURE;
        }

        $user = $existing ?? new User;
        $user->forceFill([
            'name' => $existing?->name ?? $this->option('name'), 'email' => $email, 'password' => Hash::make($password),
            'role' => 'super_admin', 'branch_id' => null, 'is_active' => true, 'must_change_password' => false,
        ])->save();
        $this->info($existing ? 'Sandi Super Admin diperbarui.' : "Super Admin {$email} dibuat.");

        return self::SUCCESS;
    }
}
