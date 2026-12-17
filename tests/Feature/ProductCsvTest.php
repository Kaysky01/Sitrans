<?php

use App\Models\Category;
use App\Models\Product;
use App\Modules\Catalog\Services\ProductCsv;
use App\Modules\Tenancy\Actions\RegisterTenantAction;
use App\Support\Export\CsvCell;
use App\Support\Tenant\TenantManager;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $result = app(RegisterTenantAction::class)->execute([
        'cafe_name' => 'Kopi Impor',
        'name' => 'Owner Impor',
        'email' => 'owner@impor.test',
        'password' => 'password123',
    ]);

    $this->tenant = $result['tenant'];

    app(TenantManager::class)->set($this->tenant);
});

function writeCsv(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'sitrans-csv-');
    file_put_contents($path, $contents);

    return $path;
}

it('imports products and creates missing categories', function () {
    $path = writeCsv("name,sku,category,price,cost,is_active,track_stock\nEspresso,ESP-1,Kopi,18000,6000,1,1\n");

    $stats = app(ProductCsv::class)->import($path);
    unlink($path);

    $product = Product::query()->where('sku', 'ESP-1')->firstOrFail();

    expect($stats['created'])->toBe(1)
        ->and($product->name)->toBe('Espresso')
        ->and($product->price)->toBe(18000.0)
        ->and($product->track_stock)->toBeTrue()
        ->and($product->category?->name)->toBe('Kopi');
});

it('updates an existing product matched by SKU', function () {
    Category::factory()->create(['tenant_id' => $this->tenant->getKey(), 'name' => 'Kopi']);
    Product::factory()->create([
        'tenant_id' => $this->tenant->getKey(),
        'name' => 'Espresso Lama',
        'sku' => 'ESP-1',
        'price' => 10000,
    ]);

    $path = writeCsv("name,sku,category,price,cost,is_active,track_stock\nEspresso Baru,ESP-1,Kopi,21000,7000,1,0\n");

    $stats = app(ProductCsv::class)->import($path);
    unlink($path);

    $product = Product::query()->where('sku', 'ESP-1')->firstOrFail();

    expect($stats['updated'])->toBe(1)
        ->and($stats['created'])->toBe(0)
        ->and($product->name)->toBe('Espresso Baru')
        ->and($product->price)->toBe(21000.0)
        ->and(Product::query()->count())->toBe(1);
});

it('skips rows without a name', function () {
    $path = writeCsv("name,sku,price\n,EMPTY,1000\nLatte,LAT-1,25000\n");

    $stats = app(ProductCsv::class)->import($path);
    unlink($path);

    expect($stats['skipped'])->toBe(1)
        ->and($stats['created'])->toBe(1);
});

it('exports the catalogue as rows', function () {
    Category::factory()->create(['tenant_id' => $this->tenant->getKey(), 'name' => 'Kopi']);
    $category = Category::query()->where('name', 'Kopi')->firstOrFail();

    Product::factory()->create([
        'tenant_id' => $this->tenant->getKey(),
        'category_id' => $category->getKey(),
        'name' => 'Latte',
        'sku' => 'LAT-1',
        'price' => 25000,
        'cost' => 9000,
    ]);

    $rows = app(ProductCsv::class)->rows();

    expect($rows[0])->toBe(['name', 'sku', 'category', 'price', 'cost', 'is_active', 'track_stock'])
        ->and($rows)->toHaveCount(2)
        ->and($rows[1][0])->toBe('Latte')
        ->and($rows[1][1])->toBe('LAT-1')
        ->and($rows[1][2])->toBe('Kopi');
});

it('neutralises spreadsheet formulas when exporting', function () {
    Product::factory()->create(['tenant_id' => $this->tenant->getKey(), 'name' => '=HYPERLINK("http://evil.test","Klik")']);

    $names = array_column(array_slice(app(ProductCsv::class)->rows(), 1), 0);
    $safe = array_map(CsvCell::row(...), [$names])[0];

    expect($safe)->toContain('\'=HYPERLINK("http://evil.test","Klik")')
        ->and(CsvCell::safe('-5000'))->toBe('-5000')
        ->and(CsvCell::safe('@SUM(A1)'))->toBe("'@SUM(A1)")
        ->and(CsvCell::unescape("'=1+1"))->toBe('=1+1');
});

it('skips rows with invalid prices or overly long names', function () {
    $long = str_repeat('a', 200);
    $path = writeCsv("name,sku,price,cost\nValid,V-1,15000,5000\nMinus,M-1,-100,0\nTeks,T-1,abc,0\n{$long},L-1,1000,0\n");

    $stats = app(ProductCsv::class)->import($path);
    unlink($path);

    expect($stats)->toBe(['created' => 1, 'updated' => 0, 'skipped' => 3]);
});

it('rejects files without a name column or with too many rows', function () {
    $noName = writeCsv("judul,harga\nEspresso,18000\n");
    expect(fn () => app(ProductCsv::class)->import($noName))->toThrow(ValidationException::class);
    unlink($noName);

    $big = writeCsv("name,price\n".str_repeat("Menu,1000\n", ProductCsv::MAX_ROWS + 1));
    expect(fn () => app(ProductCsv::class)->import($big))->toThrow(ValidationException::class);
    unlink($big);

    expect(Product::query()->count())->toBe(0);
});
