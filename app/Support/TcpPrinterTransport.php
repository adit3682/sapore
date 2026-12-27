<?php

namespace App\Support;

use RuntimeException;

/** Mengirim byte ke printer jaringan (port 9100). Di test diganti turunannya yang tidak membuka soket. */
class TcpPrinterTransport
{
    public function send(string $host, int $port, string $bytes, int $timeout = 3): void
    {
        $ip = PrinterAddressGuard::resolveAndAssertAllowed($host, $port);

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, $timeout);
        if (! $fp) {
            throw new RuntimeException("Tidak bisa terhubung ke printer {$host}:{$port} ({$errstr}).");
        }
        stream_set_timeout($fp, $timeout);
        try {
            $len = strlen($bytes);
            for ($sent = 0; $sent < $len;) {
                $n = @fwrite($fp, substr($bytes, $sent));
                if ($n === false || $n === 0) {
                    throw new RuntimeException("Gagal mengirim data ke printer {$host}:{$port}.");
                }
                $sent += $n;
            }
            fflush($fp);
        } finally {
            fclose($fp);
        }
    }
}