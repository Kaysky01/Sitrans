<?php

namespace App\Modules\Reporting\Services;

use App\Models\CashShift;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Modules\Pos\Services\CashShiftService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Read model for sales reporting. All queries run inside the tenant global
 * scope, so a report only ever spans the active cafe. An optional outlet id
 * narrows the report to a single outlet.
 *
 * Revenue follows the accounting rule used across Sitrans: `subtotal -
 * discount_total`. PB1 and service charge are liabilities (titipan) and are
 * reported separately, never as revenue.
 */
final class SalesSummary
{
    /**
     * @param  CarbonInterface  $from  inclusive lower bound
     * @param  CarbonInterface  $to  inclusive upper bound
     * @return array{
     *     orders: int,
     *     subtotal: float,
     *     revenue: float,
     *     discounts: float,
     *     tax: float,
     *     service: float,
     *     gross: float,
     *     cogs: float,
     *     gross_margin: float,
     *     cash_difference: float,
     *     net_profit: float,
     *     avg_ticket: float,
     *     items_sold: float
     * }
     */
    public function totals(CarbonInterface $from, CarbonInterface $to, ?int $outletId = null): array
    {
        $row = $this->orderQuery($from, $to, $outletId)
            ->selectRaw('COUNT(*) as orders')
            ->selectRaw('COALESCE(SUM(subtotal), 0) as subtotal')
            ->selectRaw('COALESCE(SUM(subtotal - discount_total), 0) as revenue')
            ->selectRaw('COALESCE(SUM(discount_total), 0) as discounts')
            ->selectRaw('COALESCE(SUM(tax_amount), 0) as tax')
            ->selectRaw('COALESCE(SUM(service_amount), 0) as service')
            ->selectRaw('COALESCE(SUM(grand_total), 0) as gross')
            ->first();

        $orders = (int) ($row->orders ?? 0);
        $revenue = (float) ($row->revenue ?? 0);
        $cogs = (float) $this->itemQuery($from, $to, $outletId)
            ->selectRaw('COALESCE(SUM(cogs * quantity), 0) as total')
            ->value('total');

        $itemsSold = (float) $this->itemQuery($from, $to, $outletId)->sum('quantity');

        // Selisih kas saat tutup toko: kurang (negatif) mengurangi laba,
        // lebih (positif) menambah laba.
        $cashDifference = round((float) $this->closedShiftQuery($from, $to, $outletId)->sum('difference'), 2);
        $grossMargin = round($revenue - $cogs, 2);

        return [
            'orders' => $orders,
            'subtotal' => round((float) ($row->subtotal ?? 0), 2),
            'revenue' => round($revenue, 2),
            'discounts' => (float) ($row->discounts ?? 0),
            'tax' => (float) ($row->tax ?? 0),
            'service' => (float) ($row->service ?? 0),
            'gross' => (float) ($row->gross ?? 0),
            'cogs' => round($cogs, 2),
            'gross_margin' => $grossMargin,
            'cash_difference' => $cashDifference,
            'net_profit' => round($grossMargin + $cashDifference, 2),
            'avg_ticket' => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
            'items_sold' => $itemsSold,
        ];
    }

    /**
     * Daily revenue series, with zero-filled days, keyed by Y-m-d.
     *
     * @return array<string, float>
     */
    public function dailySeries(CarbonInterface $from, CarbonInterface $to, ?int $outletId = null): array
    {
        $revenueByDay = $this->orderQuery($from, $to, $outletId)
            ->selectRaw('DATE(paid_at) as day')
            ->selectRaw('COALESCE(SUM(subtotal - discount_total), 0) as revenue')
            ->groupBy('day')
            ->pluck('revenue', 'day');

        $series = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        while ($cursor->lte($end)) {
            $key = $cursor->toDateString();
            $series[$key] = round((float) ($revenueByDay[$key] ?? 0), 2);
            $cursor = $cursor->addDay();
        }

        return $series;
    }

    /**
     * Daily PB1 (tax) and service charge collected per day, zero-filled,
     * keyed by Y-m-d. Both are liabilities (titipan), reported separately
     * from revenue.
     *
     * @return array<string, array{orders: int, tax: float, service: float, gross: float}>
     */
    public function taxSeries(CarbonInterface $from, CarbonInterface $to, ?int $outletId = null): array
    {
        $rows = $this->orderQuery($from, $to, $outletId)
            ->selectRaw('DATE(paid_at) as day')
            ->selectRaw('COUNT(*) as orders')
            ->selectRaw('COALESCE(SUM(tax_amount), 0) as tax')
            ->selectRaw('COALESCE(SUM(service_amount), 0) as service')
            ->selectRaw('COALESCE(SUM(grand_total), 0) as gross')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $series = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        while ($cursor->lte($end)) {
            $key = $cursor->toDateString();
            $row = $rows->get($key);

            $series[$key] = [
                'orders' => (int) ($row->orders ?? 0),
                'tax' => round((float) ($row->tax ?? 0), 2),
                'service' => round((float) ($row->service ?? 0), 2),
                'gross' => round((float) ($row->gross ?? 0), 2),
            ];

            $cursor = $cursor->addDay();
        }

        return $series;
    }

    /**
     * Laba harian per tanggal (zero-filled): penjualan bersih, HPP, laba
     * kotor, selisih kas dari toko yang dibuka hari itu, dan laba bersih.
     *
     * @return array<string, array{revenue: float, cogs: float, gross_margin: float, cash_difference: float, net_profit: float}>
     */
    public function dailyProfit(CarbonInterface $from, CarbonInterface $to, ?int $outletId = null): array
    {
        $revenueByDay = $this->dailySeries($from, $to, $outletId);

        $cogsByDay = $this->itemQuery($from, $to, $outletId)
            ->join('orders as paid_orders', 'paid_orders.id', '=', 'order_items.order_id')
            ->selectRaw('DATE(paid_orders.paid_at) as day')
            ->selectRaw('COALESCE(SUM(order_items.cogs * order_items.quantity), 0) as cogs')
            ->groupBy('day')
            ->pluck('cogs', 'day');

        $differenceByDay = $this->closedShiftQuery($from, $to, $outletId)
            ->selectRaw('DATE(opened_at) as day')
            ->selectRaw('COALESCE(SUM(difference), 0) as difference')
            ->groupBy('day')
            ->pluck('difference', 'day');

        $series = [];

        foreach ($revenueByDay as $day => $revenue) {
            $cogs = round((float) ($cogsByDay[$day] ?? 0), 2);
            $difference = round((float) ($differenceByDay[$day] ?? 0), 2);
            $grossMargin = round($revenue - $cogs, 2);

            $series[$day] = [
                'revenue' => $revenue,
                'cogs' => $cogs,
                'gross_margin' => $grossMargin,
                'cash_difference' => $difference,
                'net_profit' => round($grossMargin + $difference, 2),
            ];
        }

        return $series;
    }

    /**
     * Rekap kas toko (buka-tutup toko) yang dibuka dalam rentang tanggal.
     * Toko yang masih buka dihitung langsung dari transaksinya; uang
     * dihitung & selisih baru terisi setelah toko ditutup.
     *
     * @return array{
     *     rows: Collection<int, array{shift: CashShift, is_open: bool, opening_float: float, cash_in: float, expected_cash: float, counted_cash: ?float, difference: ?float}>,
     *     totals: array{opening_float: float, cash_in: float, expected_cash: float, counted_cash: float, difference: float, open_count: int}
     * }
     */
    public function cashShifts(CarbonInterface $from, CarbonInterface $to, ?int $outletId = null): array
    {
        $service = app(CashShiftService::class);

        $rows = $this->shiftQuery($from, $to, $outletId)
            ->with(['cashier:id,name', 'outlet:id,name'])
            ->orderByDesc('opened_at')
            ->get()
            ->map(function (CashShift $shift) use ($service): array {
                $opening = round((float) $shift->opening_float, 2);

                if ($shift->isOpen()) {
                    $expected = $service->summary($shift)['expected_cash'];

                    return [
                        'shift' => $shift,
                        'is_open' => true,
                        'opening_float' => $opening,
                        'cash_in' => round($expected - $opening, 2),
                        'expected_cash' => $expected,
                        'counted_cash' => null,
                        'difference' => null,
                    ];
                }

                $expected = round((float) $shift->expected_cash, 2);

                return [
                    'shift' => $shift,
                    'is_open' => false,
                    'opening_float' => $opening,
                    'cash_in' => round($expected - $opening, 2),
                    'expected_cash' => $expected,
                    'counted_cash' => $shift->counted_cash === null ? null : round((float) $shift->counted_cash, 2),
                    'difference' => round((float) $shift->difference, 2),
                ];
            });

        return [
            'rows' => $rows,
            'totals' => [
                'opening_float' => round($rows->sum('opening_float'), 2),
                'cash_in' => round($rows->sum('cash_in'), 2),
                'expected_cash' => round($rows->sum('expected_cash'), 2),
                'counted_cash' => round((float) $rows->sum(fn (array $row): float => (float) ($row['counted_cash'] ?? 0)), 2),
                'difference' => round((float) $rows->sum(fn (array $row): float => (float) ($row['difference'] ?? 0)), 2),
                'open_count' => $rows->where('is_open', true)->count(),
            ],
        ];
    }

    /**
     * @return Collection<int, object{name: string, qty: float, total: float}>
     */
    public function topProducts(CarbonInterface $from, CarbonInterface $to, int $limit = 10, ?int $outletId = null): Collection
    {
        return $this->itemQuery($from, $to, $outletId)
            ->selectRaw('name')
            ->selectRaw('SUM(quantity) as qty')
            ->selectRaw('SUM(line_total) as total')
            ->groupBy('name')
            ->orderByDesc('qty')
            ->limit($limit)
            ->get();
    }

    /**
     * @return Collection<int, object{method_name: string, payments: int, total: float}>
     */
    public function paymentBreakdown(CarbonInterface $from, CarbonInterface $to, ?int $outletId = null): Collection
    {
        return Payment::query()
            ->whereHas('order', fn (Builder $query) => $this->constrainOrder($query, $from, $to, $outletId))
            ->selectRaw('method_name')
            ->selectRaw('COUNT(*) as payments')
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->groupBy('method_name')
            ->orderByDesc('total')
            ->get();
    }

    /**
     * @return Builder<Order>
     */
    private function orderQuery(CarbonInterface $from, CarbonInterface $to, ?int $outletId): Builder
    {
        return $this->constrainOrder(Order::query(), $from, $to, $outletId);
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function constrainOrder(Builder $query, CarbonInterface $from, CarbonInterface $to, ?int $outletId): Builder
    {
        $query->paidBetween($from, $to);

        if ($outletId !== null) {
            $query->where('outlet_id', $outletId);
        }

        return $query;
    }

    /**
     * Toko (shift kas) yang dibuka dalam rentang tanggal.
     *
     * @return Builder<CashShift>
     */
    private function shiftQuery(CarbonInterface $from, CarbonInterface $to, ?int $outletId): Builder
    {
        return CashShift::query()
            ->whereBetween('opened_at', [$from, $to])
            ->when($outletId !== null, fn (Builder $query) => $query->where('outlet_id', $outletId));
    }

    /**
     * @return Builder<CashShift>
     */
    private function closedShiftQuery(CarbonInterface $from, CarbonInterface $to, ?int $outletId): Builder
    {
        return $this->shiftQuery($from, $to, $outletId)
            ->where('status', CashShift::STATUS_CLOSED)
            ->whereNotNull('counted_cash');
    }

    /**
     * @return Builder<OrderItem>
     */
    private function itemQuery(CarbonInterface $from, CarbonInterface $to, ?int $outletId)
    {
        return OrderItem::query()
            ->whereHas('order', fn (Builder $query) => $this->constrainOrder($query, $from, $to, $outletId));
    }
}
