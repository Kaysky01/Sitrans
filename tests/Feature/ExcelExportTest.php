<?php

use App\Filament\App\Pages\SalesReport;
use App\Filament\App\Pages\TaxReport;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SubscriptionPayment;
use App\Modules\Reporting\Services\ReportXlsx;
use App\Modules\Tenancy\Actions\RegisterTenantAction;
use App\Support\Tenant\TenantManager;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    $result = app(RegisterTenantAction::class)->execute([
        'cafe_name' => 'Kopi Excel',
        'name' => 'Owner Excel',
        'email' => 'owner@excel.test',
        'password' => 'password123',
    ]);

    $this->owner = $result['owner'];
    $this->tenant = $result['tenant'];
    $this->outlet = $result['outlet'];

    app(TenantManager::class)->set($this->tenant);

    $order = Order::factory()->forOutlet($this->outlet)->paid()->create([
        'subtotal' => 50000,
        'discount_total' => 0,
        'tax_amount' => 5000,
        'service_amount' => 0,
        'grand_total' => 55000,
        'paid_at' => now(),
    ]);

    OrderItem::factory()->forOrder($order)->create([
        'name' => 'Kopi Susu Excel', 'unit_price' => 25000, 'quantity' => 2, 'cogs' => 8000, 'line_total' => 50000,
    ]);
});

/**
 * @return array<string, array<int, array<int, mixed>>> nama sheet => baris
 */
function readWorkbook(string $path): array
{
    $reader = new Reader;
    $reader->open($path);

    $sheets = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        $rows = [];

        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }

        $sheets[$sheet->getName()] = $rows;
    }

    $reader->close();
    @unlink($path);

    return $sheets;
}

/**
 * @param  array<int, array<int, mixed>>  $rows
 */
function findRow(array $rows, string $label): ?array
{
    foreach ($rows as $row) {
        if (($row[0] ?? null) === $label) {
            return $row;
        }
    }

    return null;
}

it('builds a designed multi-sheet sales workbook with the same numbers as the report', function () {
    $path = app(ReportXlsx::class)
        ->sales(now()->startOfDay(), now()->endOfDay(), null, 'Kopi Excel')
        ->save();

    $sheets = readWorkbook($path);

    expect(array_keys($sheets))->toBe(['Ringkasan', 'Harian', 'Menu Terlaris', 'Metode Bayar', 'Kas Toko']);

    $summary = $sheets['Ringkasan'];

    expect($summary[0][0])->toBe('Laporan Penjualan')
        ->and($summary[1][0])->toContain('Kopi Excel')
        ->and((float) findRow($summary, 'Penjualan bersih')[1])->toBe(50000.0)
        ->and((float) findRow($summary, 'HPP (modal bahan)')[1])->toBe(-16000.0)
        ->and((float) findRow($summary, 'Laba bersih')[1])->toBe(34000.0);

    $top = $sheets['Menu Terlaris'];
    $kopi = collect($top)->first(fn (array $row): bool => ($row[1] ?? null) === 'Kopi Susu Excel');

    expect($kopi)->not->toBeNull()
        ->and((float) $kopi[3])->toBe(50000.0);
});

it('builds a tax workbook with PB1 totals', function () {
    $path = app(ReportXlsx::class)
        ->tax(now()->startOfDay(), now()->endOfDay(), null, 'Kopi Excel')
        ->save();

    $rows = readWorkbook($path)['Pajak'];

    expect((float) findRow($rows, 'Pajak PB1 terkumpul')[1])->toBe(5000.0)
        ->and((float) findRow($rows, 'Total')[2])->toBe(5000.0);
});

it('builds the platform revenue workbook for the super admin', function () {
    SubscriptionPayment::factory()->create(['tenant_id' => $this->tenant->getKey(), 'amount' => 399000, 'months' => 3, 'days' => 90]);
    SubscriptionPayment::factory()->pending()->create(['tenant_id' => $this->tenant->getKey(), 'amount' => 149000]);

    $path = app(ReportXlsx::class)->subscriptions(now()->startOfMonth(), now()->endOfDay())->save();
    $rows = readWorkbook($path)['Pendapatan'];

    expect((float) findRow($rows, 'Total pendapatan')[1])->toBe(399000.0)
        ->and(collect($rows)->contains(fn (array $row): bool => ($row[1] ?? null) === 'Kopi Excel' && ($row[2] ?? null) === '3 bulan'))->toBeTrue();
});

it('downloads the sales and tax reports as xlsx from the report pages', function () {
    Livewire::actingAs($this->owner)
        ->test(SalesReport::class)
        ->callAction('exportExcel')
        ->assertFileDownloaded('laporan-penjualan-'.now()->startOfMonth()->toDateString().'-'.now()->toDateString().'.xlsx');

    Livewire::actingAs($this->owner)
        ->test(TaxReport::class)
        ->callAction('exportExcel')
        ->assertFileDownloaded('laporan-pajak-'.now()->startOfMonth()->toDateString().'-'.now()->toDateString().'.xlsx');
});
