<?php

namespace App\Support\Export;

/**
 * Mencegah CSV/formula injection: teks dari pengguna (nama menu, kategori,
 * metode bayar) yang diawali =, +, -, @, tab atau CR akan dijalankan sebagai
 * rumus oleh Excel/Google Sheets. Teks seperti itu diberi awalan apostrof
 * agar dibaca sebagai teks biasa. Angka tidak diubah.
 */
final class CsvCell
{
    private const DANGEROUS_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public static function safe(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return in_array($value[0], self::DANGEROUS_PREFIXES, true) ? "'".$value : $value;
    }

    /**
     * @param  array<int, mixed>  $row
     * @return array<int, mixed>
     */
    public static function row(array $row): array
    {
        return array_map(self::safe(...), $row);
    }

    /**
     * Kebalikan dari {@see safe()} saat file hasil ekspor diimpor ulang.
     */
    public static function unescape(string $value): string
    {
        if (strlen($value) > 1 && $value[0] === "'" && in_array($value[1], self::DANGEROUS_PREFIXES, true)) {
            return substr($value, 1);
        }

        return $value;
    }
}
