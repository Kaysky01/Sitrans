<?php

namespace App\Modules\Reporting\Services;

use App\Models\SubscriptionPayment;
use App\Support\Export\XlsxReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Laporan Excel berdesain. Angka diambil dari {@see SalesSummary} yang sama
 * dengan tampilan di layar, jadi isi Excel selalu cocok dengan laporan web.
 */
final class ReportXlsx
{
    public function __construct(private readonly SalesSummary $summary) {}

    public function sales(CarbonInterface $from, CarbonInterface $to, ?int $outletId, string $cafeName, ?string $outletName = null): XlsxReport
    {
        $totals = $this->summary->totals($from, $to, $outletId);
        $subtitle = $this->subtitle($cafeName, $outletName, $from, $to);

        $xlsx = new XlsxReport('Laporan Penjualan', $subtitle);

        // 1) Ringkasan
        $xlsx->sheet('Ringkasan', [40, 24]);
        $xlsx->section('Penjualan');
        $xlsx->keyValues([
            ['Jumlah transaksi', $totals['orders'], 'number'],
            ['Item terjual', $totals['items_sold'], 'decimal'],
            ['Subtotal menu', $totals['subtotal']],
            ['Diskon diberikan', -$totals['discounts']],
            ['Penjualan bersih', $totals['revenue'], 'money', true],
            ['Pajak PB1 (titipan, disetor ke daerah)', $totals['tax']],
            ['Service charge (titipan)', $totals['service']],
            ['Total dibayar pelanggan', $totals['gross'], 'money', true],
            ['Rata-rata per transaksi', $totals['avg_ticket']],
        ]);

        $margin = $totals['revenue'] > 0 ? $totals['net_profit'] / $totals['revenue'] : 0;

        $xlsx->section('Laba');
        $xlsx->keyValues([
            ['Penjualan bersih', $totals['revenue']],
            ['HPP (modal bahan)', -$totals['cogs']],
            ['Laba kotor', $totals['gross_margin'], 'money', true],
            ['Selisih kas saat tutup toko', $totals['cash_difference']],
            ['Laba bersih', $totals['net_profit'], 'money', true],
            ['Margin laba bersih', $margin, 'percent'],
        ]);
        $xlsx->note('Pajak PB1 dan service charge bukan pendapatan usaha. Biaya operasional di luar kasir (sewa, gaji, listrik) belum tercatat di sistem.');

        // 2) Penghasilan harian
        $daily = $this->summary->dailyProfit($from, $to, $outletId);
        $xlsx->sheet('Harian', [30, 20, 18, 18, 18, 20]);
        $xlsx->section('Rincian Penghasilan Harian');
        $xlsx->table(
            ['Tanggal', 'Penjualan Bersih', 'HPP', 'Laba Kotor', 'Selisih Kas', 'Laba Bersih'],
            array_map(fn (string $day, array $row): array => [
                CarbonImmutable::parse($day)->translatedFormat('l, d M Y'),
                $row['revenue'], $row['cogs'], $row['gross_margin'], $row['cash_difference'], $row['net_profit'],
            ], array_keys($daily), $daily),
            ['text', 'money', 'money', 'money', 'money', 'money'],
            [
                'Total',
                array_sum(array_column($daily, 'revenue')),
                array_sum(array_column($daily, 'cogs')),
                array_sum(array_column($daily, 'gross_margin')),
                array_sum(array_column($daily, 'cash_difference')),
                array_sum(array_column($daily, 'net_profit')),
            ],
            freezeHeader: true,
        );

        // 3) Menu terlaris
        $top = $this->summary->topProducts($from, $to, 50, $outletId);
        $xlsx->sheet('Menu Terlaris', [6, 38, 14, 20]);
        $xlsx->section('Menu Terlaris', 'Diurutkan dari jumlah terjual terbanyak.');
        $xlsx->table(
            ['No', 'Menu', 'Terjual', 'Omzet'],
            $top->values()->map(fn (object $row, int $index): array => [$index + 1, $row->name, (float) $row->qty, (float) $row->total])->all(),
            ['number', 'text', 'decimal', 'money'],
            ['', 'Total', (float) $top->sum('qty'), (float) $top->sum('total')],
        );

        // 4) Metode pembayaran
        $payments = $this->summary->paymentBreakdown($from, $to, $outletId);
        $xlsx->sheet('Metode Bayar', [30, 14, 22]);
        $xlsx->section('Pecahan Metode Pembayaran');
        $xlsx->table(
            ['Metode', 'Transaksi', 'Total Diterima'],
            $payments->map(fn (object $row): array => [$row->method_name, (int) $row->payments, (float) $row->total])->all(),
            ['text', 'number', 'money'],
            ['Total', (int) $payments->sum('payments'), (float) $payments->sum('total')],
        );

        // 5) Kas toko
        $cash = $this->summary->cashShifts($from, $to, $outletId);
        $xlsx->sheet('Kas Toko', [20, 20, 22, 20, 18, 18, 18, 18, 16]);
        $xlsx->section('Rekap Kas Toko', 'Modal awal saat buka toko, uang tunai masuk, dan uang yang dihitung saat tutup toko.');
        $xlsx->table(
            ['Buka', 'Tutup', 'Kasir', 'Outlet', 'Modal Awal', 'Tunai Masuk', 'Seharusnya', 'Dihitung', 'Selisih'],
            $cash['rows']->map(fn (array $row): array => [
                $row['shift']->opened_at?->translatedFormat('d M Y H:i') ?? '',
                $row['is_open'] ? 'Masih buka' : ($row['shift']->closed_at?->translatedFormat('d M Y H:i') ?? ''),
                $row['shift']->cashier?->name ?? '—',
                $row['shift']->outlet?->name ?? '—',
                $row['opening_float'],
                $row['cash_in'],
                $row['expected_cash'],
                $row['counted_cash'],
                $row['difference'],
            ])->all(),
            ['text', 'text', 'text', 'text', 'money', 'money', 'money', 'money', 'money'],
            [
                'Total', '', '', '',
                $cash['totals']['opening_float'],
                $cash['totals']['cash_in'],
                $cash['totals']['expected_cash'],
                $cash['totals']['counted_cash'],
                $cash['totals']['difference'],
            ],
        );

        return $xlsx;
    }

    public function tax(CarbonInterface $from, CarbonInterface $to, ?int $outletId, string $cafeName, ?string $outletName = null): XlsxReport
    {
        $totals = $this->summary->totals($from, $to, $outletId);
        $series = $this->summary->taxSeries($from, $to, $outletId);

        $xlsx = new XlsxReport('Laporan Pajak PB1 & Service', $this->subtitle($cafeName, $outletName, $from, $to));

        $xlsx->sheet('Pajak', [30, 14, 20, 20, 22]);
        $xlsx->section('Ringkasan');
        $xlsx->keyValues([
            ['Jumlah transaksi', $totals['orders'], 'number'],
            ['Penjualan bersih', $totals['revenue']],
            ['Pajak PB1 terkumpul', $totals['tax'], 'money', true],
            ['Service charge', $totals['service']],
            ['Total titipan (PB1 + service)', round($totals['tax'] + $totals['service'], 2), 'money', true],
            ['Total bruto dibayar pelanggan', $totals['gross']],
        ]);

        $xlsx->section('Rincian Pajak Harian');
        $xlsx->table(
            ['Tanggal', 'Transaksi', 'Pajak PB1', 'Service', 'Total Bruto'],
            array_map(fn (string $day, array $row): array => [
                CarbonImmutable::parse($day)->translatedFormat('l, d M Y'),
                $row['orders'], $row['tax'], $row['service'], $row['gross'],
            ], array_keys($series), $series),
            ['text', 'number', 'money', 'money', 'money'],
            [
                'Total',
                array_sum(array_column($series, 'orders')),
                array_sum(array_column($series, 'tax')),
                array_sum(array_column($series, 'service')),
                array_sum(array_column($series, 'gross')),
            ],
        );
        $xlsx->note('PB1 adalah pajak daerah yang dipungut dari pelanggan dan wajib disetor; bukan pendapatan usaha.');

        return $xlsx;
    }

    /**
     * Pendapatan langganan platform untuk super admin.
     */
    public function subscriptions(CarbonInterface $from, CarbonInterface $to): XlsxReport
    {
        $payments = SubscriptionPayment::query()
            ->paid()
            ->whereBetween('paid_at', [$from, $to])
            ->with(['tenant' => fn ($query) => $query->withTrashed(), 'confirmer:id,name'])
            ->orderBy('paid_at')
            ->get();

        $xlsx = new XlsxReport(
            'Pendapatan Langganan Sitrans',
            'Periode '.$from->translatedFormat('d M Y').' – '.$to->translatedFormat('d M Y'),
        );

        $xlsx->sheet('Pendapatan', [20, 30, 14, 22, 22, 20, 18, 22]);
        $xlsx->section('Ringkasan');
        $xlsx->keyValues([
            ['Jumlah perpanjangan', $payments->count(), 'number'],
            ['Kafe yang membayar', $payments->pluck('tenant_id')->unique()->count(), 'number'],
            ['Total pendapatan', (float) $payments->sum('amount'), 'money', true],
        ]);

        $xlsx->section('Rincian Pembayaran');
        $xlsx->table(
            ['Tanggal Bayar', 'Kafe', 'Durasi', 'Aktif Dari', 'Aktif Sampai', 'Metode', 'Dikonfirmasi', 'Nominal'],
            $payments->map(fn (SubscriptionPayment $payment): array => [
                $payment->paid_at?->translatedFormat('d M Y H:i') ?? '',
                $payment->tenant?->name ?? '—',
                $payment->durationLabel(),
                $payment->period_start?->translatedFormat('d M Y') ?? '',
                $payment->period_end?->translatedFormat('d M Y') ?? '',
                $payment->method ?? '—',
                $payment->confirmer?->name ?? '—',
                $payment->amount,
            ])->all(),
            ['text', 'text', 'text', 'text', 'text', 'text', 'text', 'money'],
            ['Total', '', '', '', '', '', '', (float) $payments->sum('amount')],
            freezeHeader: true,
        );

        return $xlsx;
    }

    private function subtitle(string $cafeName, ?string $outletName, CarbonInterface $from, CarbonInterface $to): string
    {
        return $cafeName
            .' · '.($outletName ?? 'Semua outlet')
            .' · Periode '.$from->translatedFormat('d M Y').' – '.$to->translatedFormat('d M Y');
    }
}
