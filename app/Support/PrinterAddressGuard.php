<?php

namespace App\Support;

use RuntimeException;

/**
 * Penjaga alamat printer jaringan (anti-SSRF & anti-DNS rebinding):
 * - Hanya mengizinkan port raw printing dalam daftar (default 9100-9109).
 * - Hanya mengizinkan IPv4 jaringan privat (RFC 1918), plus CGNAT (100.64.0.0/10) jika diaktifkan di .env.
 * - Menolak loopback, link-local/metadata VPS, IP publik, localhost, dan format IP non-kanonik.
 */
final class PrinterAddressGuard
{
    /** @var string[] */
    private const PRIVATE_CIDRS = [
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
    ];

    private const CGNAT_CIDR = '100.64.0.0/10';

    /** @return int[] */
    public static function allowedPorts(): array
    {
        $ports = config('sapore.printer.allowed_ports', []);
        if (! is_array($ports)) {
            $ports = [];
        }
        $ports = array_values(array_unique(array_filter(
            array_map('intval', $ports),
            fn (int $p) => $p >= 1 && $p <= 65535
        )));
        sort($ports);

        return $ports ?: [9100];
    }

    public static function isAllowedPort(int $port): bool
    {
        return in_array($port, self::allowedPorts(), true);
    }

    public static function allowedPortsLabel(): string
    {
        $ports = self::allowedPorts();
        if (count($ports) === 1) {
            return (string) $ports[0];
        }
        $isContiguous = $ports === range($ports[0], $ports[count($ports) - 1]);

        return $isContiguous
            ? $ports[0].'-'.$ports[count($ports) - 1]
            : implode(', ', $ports);
    }

    public static function allowCgnat(): bool
    {
        return (bool) config('sapore.printer.allow_cgnat', false);
    }

    public static function isAllowedIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        foreach (self::PRIVATE_CIDRS as $cidr) {
            if (self::ipv4InCidr($ip, $cidr)) {
                return true;
            }
        }

        return self::allowCgnat() && self::ipv4InCidr($ip, self::CGNAT_CIDR);
    }

    /**
     * Validasi input form. Mengembalikan pesan error atau null jika valid.
     * Hostname yang belum dapat di-resolve saat disimpan tetap diizinkan (tetapi tetap wajib lolos saat kirim).
     *
     * @param  null|callable(string): string[]  $resolver
     */
    public static function validateHostInput(string $host, ?callable $resolver = null): ?string
    {
        $host = trim($host);
        if ($host === '' || strlen($host) > 100 || ! preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
            return 'Alamat IP / host hanya boleh berisi huruf, angka, titik, atau tanda hubung (maks. 100 karakter).';
        }
        if (str_starts_with($host, '.') || str_ends_with($host, '.') || str_contains($host, '..')) {
            return 'Format alamat IP / host tidak valid.';
        }

        $lower = strtolower($host);
        if ($lower === 'localhost' || str_ends_with($lower, '.localhost')) {
            return 'Alamat localhost tidak diizinkan untuk printer jaringan.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return self::isAllowedIp($host)
                ? null
                : self::privateIpMessage();
        }

        if (self::looksLikeNonCanonicalIp($host)) {
            return 'Gunakan format IPv4 standar (contoh: 192.168.1.50).';
        }

        $ips = self::resolveIpv4($host, $resolver);
        foreach ($ips as $ip) {
            if (! self::isAllowedIp($ip)) {
                return "Host {$host} mengarah ke alamat non-lokal ({$ip}) dan ditolak.";
            }
        }

        return null;
    }

    /**
     * Validasi saat kirim lalu kembalikan satu IPv4 kanonik yang sudah terverifikasi untuk dibuka soketnya.
     *
     * @param  null|callable(string): string[]  $resolver
     */
    public static function resolveAndAssertAllowed(string $host, int $port, ?callable $resolver = null): string
    {
        if (! self::isAllowedPort($port)) {
            throw new RuntimeException('Port printer '.$port.' tidak diizinkan (gunakan: '.self::allowedPortsLabel().').');
        }

        $host = trim($host);
        if ($host === '' || strlen($host) > 100 || ! preg_match('/^[A-Za-z0-9.\-]+$/', $host)
            || str_starts_with($host, '.') || str_ends_with($host, '.') || str_contains($host, '..')) {
            throw new RuntimeException("Alamat printer {$host} tidak valid.");
        }

        $lower = strtolower($host);
        if ($lower === 'localhost' || str_ends_with($lower, '.localhost')) {
            throw new RuntimeException('Alamat localhost tidak diizinkan untuk printer jaringan.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if (! self::isAllowedIp($host)) {
                throw new RuntimeException("Alamat printer {$host} ditolak: ".self::privateIpMessage());
            }

            return $host;
        }

        if (self::looksLikeNonCanonicalIp($host)) {
            throw new RuntimeException("Alamat printer {$host} harus menggunakan format IPv4 standar.");
        }

        $ips = self::resolveIpv4($host, $resolver);
        if ($ips === []) {
            throw new RuntimeException("Alamat printer {$host} tidak dapat di-resolve ke IPv4 jaringan lokal.");
        }
        foreach ($ips as $ip) {
            if (! self::isAllowedIp($ip)) {
                throw new RuntimeException("Alamat printer {$host} mengarah ke IP non-lokal ({$ip}) dan ditolak.");
            }
        }

        return $ips[0];
    }

    /** @return string[] */
    private static function resolveIpv4(string $host, ?callable $resolver = null): array
    {
        $raw = $resolver ? $resolver($host) : (@gethostbynamel($host) ?: []);
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            $raw,
            fn ($ip) => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        )));
    }

    private static function looksLikeNonCanonicalIp(string $host): bool
    {
        if (preg_match('/^[0-9.]+$/', $host) === 1) {
            return true;
        }

        return preg_match('/^(?:(?:0x[0-9a-f]+|\d+)\.)*(?:0x[0-9a-f]+|\d+)$/i', $host) === 1;
    }

    private static function ipv4InCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr, 2);
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        if ($ipLong === false || $subnetLong === false) {
            return false;
        }
        $bits = (int) $bits;
        $mask = $bits === 0 ? 0 : ((~0 << (32 - $bits)) & 0xFFFFFFFF);

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }

    private static function privateIpMessage(): string
    {
        return 'Alamat IP printer harus berada di jaringan lokal (10.x.x.x, 172.16-31.x.x, atau 192.168.x.x)'
            .(self::allowCgnat() ? ' atau VPN 100.64-127.x.x.' : '.');
    }
}