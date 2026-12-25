<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Dump dan pulihkan database tanpa bergantung pada program luar (mysqldump). Mendukung MySQL/MariaDB dan SQLite.
 * Format: rangkaian perintah SQL dipisah penanda, jadi tidak perlu mengurai SQL saat memulihkan.
 */
class DatabaseDumper
{
    private const SEP = "\n-- <<SAPORE-STMT>>\n";

    /** Tabel sementara yang tidak perlu dicadangkan. */
    private const SKIP = ['sessions', 'cache', 'cache_locks'];

    public function dumpTo(string $path, ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $driver = $db->getDriverName();
        $h = fopen($path, 'wb');
        if (! $h) {
            throw new RuntimeException('Tidak bisa menulis file dump.');
        }

        try {
            fwrite($h, "-- SAPORE dump {$driver} ".now()->toIso8601String().self::SEP);
            foreach ($this->tables($db, $driver) as $table) {
                fwrite($h, 'DROP TABLE IF EXISTS '.$this->q($table, $driver).';'.self::SEP);
                foreach ($this->createStatements($db, $driver, $table) as $sql) {
                    fwrite($h, $sql.';'.self::SEP);
                }
                $this->dumpRows($db, $driver, $table, $h);
            }
        } finally {
            fclose($h);
        }
    }

    public function restoreFrom(string $path, ?string $connection = null): void
    {
        $db = DB::connection($connection);
        $driver = $db->getDriverName();
        $content = file_get_contents($path);
        if ($content === false || ! str_starts_with($content, '-- SAPORE dump')) {
            throw new RuntimeException('File dump tidak dikenali.');
        }

        $db->unprepared($driver === 'sqlite' ? 'PRAGMA foreign_keys = OFF' : 'SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (explode(self::SEP, $content) as $stmt) {
                $stmt = trim($stmt);
                if ($stmt !== '' && ! str_starts_with($stmt, '-- SAPORE dump')) {
                    $db->unprepared($stmt);
                }
            }
        } finally {
            $db->unprepared($driver === 'sqlite' ? 'PRAGMA foreign_keys = ON' : 'SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** @return string[] */
    private function tables(Connection $db, string $driver): array
    {
        $names = $driver === 'sqlite'
            ? array_map(fn ($r) => $r->name, $db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"))
            : array_map(fn ($r) => array_values((array) $r)[0], $db->select('SHOW TABLES'));

        return array_values(array_diff($names, self::SKIP));
    }

    /** @return string[] */
    private function createStatements(Connection $db, string $driver, string $table): array
    {
        if ($driver === 'sqlite') {
            $out = [];
            foreach ($db->select("SELECT sql FROM sqlite_master WHERE tbl_name = ? AND sql IS NOT NULL ORDER BY CASE type WHEN 'table' THEN 0 ELSE 1 END", [$table]) as $r) {
                $out[] = $r->sql;
            }

            return $out;
        }

        $row = (array) $db->selectOne('SHOW CREATE TABLE '.$this->q($table, $driver));

        return [array_values($row)[1]];
    }

    private function dumpRows(Connection $db, string $driver, string $table, $h): void
    {
        $pdo = $db->getPdo();
        $batch = [];
        $cols = null;
        $flush = function () use (&$batch, &$cols, $h, $table, $driver) {
            if ($batch) {
                fwrite($h, 'INSERT INTO '.$this->q($table, $driver).' ('.$cols.') VALUES '.implode(',', $batch).';'.self::SEP);
                $batch = [];
            }
        };

        foreach ($db->table($table)->cursor() as $row) {
            $row = (array) $row;
            $cols ??= implode(', ', array_map(fn ($c) => $this->q($c, $driver), array_keys($row)));
            $batch[] = '('.implode(', ', array_map(fn ($v) => match (true) {
                $v === null => 'NULL',
                is_bool($v) => $v ? '1' : '0',
                is_int($v) => (string) $v,
                is_float($v) => rtrim(rtrim(sprintf('%.12F', $v), '0'), '.') ?: '0',
                default => $pdo->quote((string) $v),
            }, $row)).')';
            if (count($batch) >= 100) {
                $flush();
            }
        }
        $flush();
    }

    private function q(string $name, string $driver): string
    {
        return $driver === 'sqlite' ? '"'.str_replace('"', '""', $name).'"' : '`'.str_replace('`', '``', $name).'`';
    }
}
