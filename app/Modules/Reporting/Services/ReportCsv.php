<?php

namespace App\Modules\Reporting\Services;

use App\Support\Export\CsvCell;
use Carbon\CarbonInterface;

/**
 * Renders reporting data as CSV. Values are pre-formatted as plain numbers so
 * the export can be opened in a spreadsheet; every file starts with a UTF-8
 * BOM so Excel reads the Indonesian characters correctly.
 */
final class ReportCsv
{
    private const BOM = "\xEF\xBB\xBF";

    public function __construct(private readonly SalesSummary $summary) {}

    public function sales(CarbonInterface $from, CarbonInterface $to, ?int $outletId = null): string
    {
        $totals = $this->summary->totals($from, $to, $outletId);

        $lines = [
            ['Laporan penjualan', $from->toDateString(), $to->toDateString()],
            [],
            ['Metrik', 'Nilai'],
            ['Transaksi', $totals['orders']],
            ['Subtotal menu', $totals['subtotal']],
            ['Diskon', $totals['discounts']],
            ['Penjualan bersih', $totals['revenue']],
            ['PB1', $totals['tax']],
            ['Service', $totals['service']],
            ['Total dibayar', $totals['gross']],
            ['HPP', $totals['cogs']],
            ['Laba kotor', $totals['gross_margin']],
            ['Selisih kas toko', $totals['cash_difference']],
            ['Laba bersih', $totals['net_profit']],
            ['Rata-rata / transaksi', $totals['avg_ticket']],
            ['Item terjual', $totals['items_sold']],
            [],
            ['Penghasilan per hari'],
            ['Tanggal', 'Penjualan bersih', 'HPP', 'Laba kotor', 'Selisih kas', 'Laba bersih'],
        ];

        foreach ($this->summary->dailyProfit($from, $to, $outletId) as $day => $row) {
            $lines[] = [$day, $row['revenue'], $row['cogs'], $row['gross_margin'], $row['cash_difference'], $row['net_profit']];
        }

        $cash = $this->summary->cashShifts($from, $to, $outletId);

        $lines[] = [];
        $lines[] = ['Rekap kas toko'];
        $lines[] = ['Buka', 'Tutup', 'Kasir', 'Modal awal', 'Tunai masuk', 'Uang seharusnya', 'Uang dihitung', 'Selisih'];

        foreach ($cash['rows'] as $row) {
            $lines[] = [
                $row['shift']->opened_at?->format('Y-m-d H:i'),
                $row['is_open'] ? 'Masih buka' : $row['shift']->closed_at?->format('Y-m-d H:i'),
                $row['shift']->cashier?->name,
                $row['opening_float'],
                $row['cash_in'],
                $row['expected_cash'],
                $row['counted_cash'] ?? '',
                $row['difference'] ?? '',
            ];
        }

        $lines[] = [];
        $lines[] = ['Menu terlaris'];
        $lines[] = ['Menu', 'Qty', 'Omzet'];

        foreach ($this->summary->topProducts($from, $to, outletId: $outletId) as $row) {
            $lines[] = [$row->name, (float) $row->qty, (float) $row->total];
        }

        $lines[] = [];
        $lines[] = ['Metode pembayaran'];
        $lines[] = ['Metode', 'Transaksi', 'Total'];

        foreach ($this->summary->paymentBreakdown($from, $to, $outletId) as $row) {
            $lines[] = [$row->method_name, (int) $row->payments, (float) $row->total];
        }

        return $this->encode($lines);
    }

    public function tax(CarbonInterface $from, CarbonInterface $to, ?int $outletId = null): string
    {
        $totals = $this->summary->totals($from, $to, $outletId);

        $lines = [
            ['Laporan PB1 & service', $from->toDateString(), $to->toDateString()],
            [],
            ['Total PB1', $totals['tax']],
            ['Total service', $totals['service']],
            ['Total titipan', round($totals['tax'] + $totals['service'], 2)],
            [],
            ['Tanggal', 'Transaksi', 'PB1', 'Service', 'Total bruto'],
        ];

        foreach ($this->summary->taxSeries($from, $to, $outletId) as $day => $row) {
            $lines[] = [$day, $row['orders'], $row['tax'], $row['service'], $row['gross']];
        }

        return $this->encode($lines);
    }

    /**
     * @param  array<int, array<int, int|float|string|null>>  $lines
     */
    private function encode(array $lines): string
    {
        $handle = fopen('php://temp', 'r+');

        foreach ($lines as $line) {
            fputcsv($handle, CsvCell::row($line));
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return self::BOM.$csv;
    }
}
