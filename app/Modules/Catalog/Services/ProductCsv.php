<?php

namespace App\Modules\Catalog\Services;

use App\Models\Category;
use App\Models\Product;
use App\Support\Export\CsvCell;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Imports and exports the product catalogue as CSV.
 *
 * Import matches rows to existing products by SKU (when present) and creates
 * categories on the fly, so a spreadsheet can be round-tripped.
 */
final class ProductCsv
{
    /** Batas baris per impor agar satu berkas tidak membebani server. */
    public const MAX_ROWS = 2000;

    private const MAX_PRICE = 999_999_999;

    /**
     * @return array<int, string>
     */
    public function columns(): array
    {
        return ['name', 'sku', 'category', 'price', 'cost', 'is_active', 'track_stock'];
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function rows(): array
    {
        $rows = [$this->columns()];

        foreach (Product::query()->with('category')->orderBy('name')->get() as $product) {
            $rows[] = [
                (string) $product->name,
                (string) $product->sku,
                (string) ($product->category?->name ?? ''),
                (string) $product->price,
                (string) $product->cost,
                $product->is_active ? '1' : '0',
                $product->track_stock ? '1' : '0',
            ];
        }

        return $rows;
    }

    /**
     * @return array{created: int, updated: int, skipped: int}
     */
    public function import(string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            return ['created' => 0, 'updated' => 0, 'skipped' => 0];
        }

        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        $header = fgetcsv($handle);

        if ($header === false) {
            fclose($handle);

            return $stats;
        }

        $header = $this->normaliseHeader($header);

        if (! in_array('name', $header, true)) {
            fclose($handle);

            throw ValidationException::withMessages([
                'file' => 'Kolom "name" tidak ditemukan. Gunakan baris judul: '.implode(', ', $this->columns()).'.',
            ]);
        }

        $rows = [];

        while (($row = fgetcsv($handle)) !== false) {
            if (count($rows) >= self::MAX_ROWS) {
                fclose($handle);

                throw ValidationException::withMessages([
                    'file' => 'Berkas terlalu besar. Maksimal '.self::MAX_ROWS.' baris per impor; pecah menjadi beberapa berkas.',
                ]);
            }

            $rows[] = $row;
        }

        fclose($handle);

        // Satu transaksi: impor berhasil seluruhnya atau tidak sama sekali.
        DB::transaction(function () use ($rows, $header, &$stats): void {
            foreach ($rows as $row) {
                $this->importRow($this->combine($header, $row), $stats);
            }
        });

        return $stats;
    }

    /**
     * @param  array<string, string|null>  $data
     * @param  array{created: int, updated: int, skipped: int}  $stats
     */
    private function importRow(array $data, array &$stats): void
    {
        $name = $this->text($data['name'] ?? '');
        $price = $this->amount($data['price'] ?? '0');
        $cost = $this->amount($data['cost'] ?? '0');
        $sku = $this->text($data['sku'] ?? '') ?: null;

        // Baris tidak valid dilewati, bukan disimpan setengah benar.
        if ($name === '' || mb_strlen($name) > 150 || ($sku !== null && mb_strlen($sku) > 50)
            || $price === null || $cost === null) {
            $stats['skipped']++;

            return;
        }

        $product = $sku !== null
            ? Product::query()->where('sku', $sku)->first()
            : null;

        $attributes = [
            'name' => $name,
            'sku' => $sku,
            'price' => $price,
            'cost' => $cost,
            'is_active' => $this->toBool($data['is_active'] ?? '1'),
            'track_stock' => $this->toBool($data['track_stock'] ?? '0'),
        ];

        $categoryName = mb_substr($this->text($data['category'] ?? ''), 0, 100);

        if ($categoryName !== '') {
            $attributes['category_id'] = Category::query()
                ->firstOrCreate(['name' => $categoryName])
                ->getKey();
        }

        if ($product !== null) {
            $product->update($attributes);
            $stats['updated']++;
        } else {
            Product::create($attributes);
            $stats['created']++;
        }
    }

    private function text(?string $value): string
    {
        return CsvCell::unescape(trim((string) $value));
    }

    /**
     * Angka harga yang valid (0 s/d batas maksimal), atau null bila tidak valid.
     */
    private function amount(?string $value): ?float
    {
        $value = trim((string) $value);

        if ($value === '') {
            return 0.0;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $amount = (float) $value;

        return $amount >= 0 && $amount <= self::MAX_PRICE ? round($amount, 2) : null;
    }

    /**
     * @param  array<int, string|null>  $header
     * @return array<int, string>
     */
    private function normaliseHeader(array $header): array
    {
        return array_map(
            fn (?string $column): string => strtolower(trim((string) $column, " \t\n\r\0\x0B\xEF\xBB\xBF")),
            $header,
        );
    }

    /**
     * @param  array<int, string>  $header
     * @param  array<int, string|null>  $row
     * @return array<string, string|null>
     */
    private function combine(array $header, array $row): array
    {
        $row = array_slice($row, 0, count($header));

        return array_combine($header, array_pad($row, count($header), null));
    }

    private function toBool(?string $value): bool
    {
        return filter_var($value ?? '', FILTER_VALIDATE_BOOLEAN);
    }
}
