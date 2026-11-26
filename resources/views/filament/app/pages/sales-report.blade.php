<x-filament-panels::page>
    @php
        $summary = $this->summary;
        $cash = $this->cashShifts;
    @endphp

    <x-filament::section>
        <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end sm:gap-4">
            <label class="flex w-full flex-col gap-1 text-xs font-bold uppercase tracking-wider text-slate-700 sm:w-auto">
                <span>Dari</span>
                <input type="date" wire:model.live="from"
                    class="block w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 shadow-sm focus:border-navy-500 focus:outline-none focus:ring-2 focus:ring-navy-500/20 sm:w-auto">
            </label>
            <label class="flex w-full flex-col gap-1 text-xs font-bold uppercase tracking-wider text-slate-700 sm:w-auto">
                <span>Sampai</span>
                <input type="date" wire:model.live="to"
                    class="block w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 shadow-sm focus:border-navy-500 focus:outline-none focus:ring-2 focus:ring-navy-500/20 sm:w-auto">
            </label>
            @if ($rangeError)
                <p class="w-full text-xs font-semibold text-amber-600" x-data="{ show: true }" x-init="setTimeout(() => show = false, 6000)" x-show="show">{{ $rangeError }}</p>
            @endif
            @if ($this->outlets->count() > 1)
                <label class="flex w-full flex-col gap-1 text-xs font-bold uppercase tracking-wider text-slate-700 sm:w-auto">
                    <span>Outlet</span>
                    <select wire:model.live="outletId"
                        class="block w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 shadow-sm focus:border-navy-500 focus:outline-none focus:ring-2 focus:ring-navy-500/20 sm:w-auto">
                        <option value="">Semua Outlet</option>
                        @foreach ($this->outlets as $outlet)
                            <option value="{{ $outlet->getKey() }}">{{ $outlet->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <div class="grid grid-cols-3 gap-2 sm:flex sm:flex-wrap">
                <button type="button" wire:click="setRangeToday" class="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-slate-700 shadow-sm transition hover:bg-slate-50 hover:border-navy-500">Hari ini</button>
                <button type="button" wire:click="setRangeLastSevenDays" class="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-slate-700 shadow-sm transition hover:bg-slate-50 hover:border-navy-500">7 Hari</button>
                <button type="button" wire:click="setRangeThisMonth" class="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-slate-700 shadow-sm transition hover:bg-slate-50 hover:border-navy-500">Bulan ini</button>
            </div>
        </div>
    </x-filament::section>

    <!-- Key Metrics Grid -->
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="relative overflow-hidden rounded-2xl border border-navy-500/20 bg-gradient-to-br from-navy-500/10 to-orange-500/5 p-4 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-navy-900">Total Penjualan</p>
            <p class="mt-2 break-words font-display text-xl font-black text-slate-900 sm:text-2xl">{{ \App\Support\Format::rupiah($summary['revenue']) }}</p>
            <p class="mt-1 text-xs font-semibold text-navy-500">{{ $summary['orders'] }} transaksi sukses</p>
        </div>
        <div @class([
            'relative overflow-hidden rounded-2xl border p-4 shadow-sm',
            'border-emerald-500/25 bg-gradient-to-br from-emerald-500/10 to-emerald-500/5' => $summary['net_profit'] >= 0,
            'border-rose-500/25 bg-gradient-to-br from-rose-500/10 to-rose-500/5' => $summary['net_profit'] < 0,
        ])>
            <p @class(['text-xs font-bold uppercase tracking-wider', 'text-emerald-800' => $summary['net_profit'] >= 0, 'text-rose-800' => $summary['net_profit'] < 0])>Laba Bersih</p>
            <p @class(['mt-2 break-words font-display text-xl font-black sm:text-2xl', 'text-emerald-700' => $summary['net_profit'] >= 0, 'text-rose-700' => $summary['net_profit'] < 0])>{{ \App\Support\Format::rupiah($summary['net_profit']) }}</p>
            <p class="mt-1 text-xs text-slate-500">Laba kotor ± selisih kas toko</p>
        </div>
        <div class="relative overflow-hidden rounded-2xl border border-orange-500/20 bg-gradient-to-br from-orange-500/10 to-orange-500/5 p-4 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-orange-800">Laba Kotor</p>
            <p class="mt-2 break-words font-display text-xl font-black text-slate-900 sm:text-2xl">{{ \App\Support\Format::rupiah($summary['gross_margin']) }}</p>
            <p class="mt-1 text-xs font-semibold text-orange-700">HPP {{ \App\Support\Format::rupiah($summary['cogs']) }}</p>
        </div>
        <div class="relative overflow-hidden rounded-2xl border border-amber-500/20 bg-gradient-to-br from-amber-500/10 to-orange-500/5 p-4 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-amber-800">Pajak PB1 & Service</p>
            <p class="mt-2 break-words font-display text-xl font-black text-amber-700 sm:text-2xl">{{ \App\Support\Format::rupiah($summary['tax'] + $summary['service']) }}</p>
            <p class="mt-1 text-xs font-semibold text-amber-600">Titipan daerah</p>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <div class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-sm">
            <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Subtotal Menu</p>
            <p class="mt-1 text-base font-extrabold text-slate-900">{{ \App\Support\Format::rupiah($summary['subtotal']) }}</p>
            <p class="mt-0.5 text-[11px] text-slate-500">Sebelum diskon, pajak, dan service.</p>
        </div>
        @foreach ([
            ['Diskon Diberikan', \App\Support\Format::rupiah($summary['discounts']), 'Potongan yang diberikan ke pelanggan.'],
            ['Pajak (PB1/PPN)', \App\Support\Format::rupiah($summary['tax']), 'Pajak daerah yang dipungut dari pelanggan.'],
            ['Service Charge', \App\Support\Format::rupiah($summary['service']), 'Biaya layanan, dicatat terpisah sebagai titipan.'],
            ['Total Dibayar', \App\Support\Format::rupiah($summary['gross']), 'Jumlah yang dibayar pelanggan.'],
            ['Rata-rata / Transaksi', \App\Support\Format::rupiah($summary['avg_ticket']), $summary['items_sold'].' item terjual.'],
        ] as [$label, $value, $hint])
            <div class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-sm">
                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">{{ $label }}</p>
                <p class="mt-1 text-base font-extrabold text-slate-900">{{ $value }}</p>
                <p class="mt-0.5 text-[11px] text-slate-500">{{ $hint }}</p>
            </div>
        @endforeach
    </div>

    <!-- Ringkasan laba: dari uang yang dibayar pelanggan sampai laba bersih -->
    <x-filament::section heading="Ringkasan Laba" description="Alur perhitungan dari uang yang dibayar pelanggan sampai laba bersih usaha.">
        @php
            $roundingAdjustment = round($summary['gross'] - $summary['tax'] - $summary['service'] - $summary['revenue'], 2);
            $profitRows = [
                ['Total dibayar pelanggan', $summary['gross'], 'base', null],
                ['Pajak PB1 (disetor ke daerah)', -$summary['tax'], 'minus', 'Bukan milik usaha — titipan pajak.'],
                ['Service charge (titipan)', -$summary['service'], 'minus', 'Dicatat terpisah, bukan pendapatan menu.'],
            ];
            if (abs($roundingAdjustment) >= 0.01) {
                $profitRows[] = ['Pembulatan', -$roundingAdjustment, 'minus', 'Selisih pembulatan total tagihan.'];
            }
            $profitRows[] = ['Penjualan bersih', $summary['revenue'], 'subtotal', 'Subtotal menu setelah diskon.'];
            $profitRows[] = ['HPP (modal bahan)', -$summary['cogs'], 'minus', 'Harga pokok menu yang terjual.'];
            $profitRows[] = ['Laba kotor', $summary['gross_margin'], 'subtotal', null];
            $profitRows[] = [
                $summary['cash_difference'] < 0 ? 'Kekurangan kas saat tutup toko' : 'Kelebihan / selisih kas saat tutup toko',
                $summary['cash_difference'],
                'adjust',
                'Uang dihitung dikurangi uang seharusnya di laci kasir.',
            ];
            $profitRows[] = ['Laba bersih', $summary['net_profit'], 'total', null];
        @endphp

        <dl class="divide-y divide-slate-100 text-sm">
            @foreach ($profitRows as [$label, $amount, $kind, $hint])
                <div @class([
                    'flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 py-2.5',
                    'rounded-xl bg-slate-50 px-3' => $kind === 'subtotal',
                    'mt-1 rounded-xl px-3 py-3' => $kind === 'total',
                    'bg-emerald-50' => $kind === 'total' && $amount >= 0,
                    'bg-rose-50' => $kind === 'total' && $amount < 0,
                ])>
                    <dt class="min-w-0">
                        <span @class([
                            'block',
                            'font-semibold text-slate-700' => in_array($kind, ['base', 'minus', 'adjust'], true),
                            'font-extrabold text-slate-900' => $kind === 'subtotal',
                            'font-display text-base font-black text-slate-900' => $kind === 'total',
                            'pl-4' => in_array($kind, ['minus', 'adjust'], true),
                        ])>{{ $label }}</span>
                        @if ($hint)
                            <span @class(['block text-[11px] text-slate-400', 'pl-4' => in_array($kind, ['minus', 'adjust'], true)])>{{ $hint }}</span>
                        @endif
                    </dt>
                    <dd @class([
                        'shrink-0 tabular',
                        'font-semibold text-slate-900' => $kind === 'base',
                        'font-semibold text-rose-600' => in_array($kind, ['minus', 'adjust'], true) && $amount < 0,
                        'font-semibold text-emerald-600' => $kind === 'adjust' && $amount > 0,
                        'font-semibold text-slate-400' => in_array($kind, ['minus', 'adjust'], true) && $amount == 0,
                        'font-extrabold text-slate-900' => $kind === 'subtotal',
                        'font-display text-lg font-black' => $kind === 'total',
                        'text-emerald-700' => $kind === 'total' && $amount >= 0,
                        'text-rose-700' => $kind === 'total' && $amount < 0,
                    ])>
                        @if (in_array($kind, ['minus', 'adjust'], true) && $amount != 0)
                            {{ $amount < 0 ? '−' : '+' }} {{ \App\Support\Format::rupiah(abs($amount)) }}
                        @else
                            {{ \App\Support\Format::rupiah($amount) }}
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-3 text-[11px] text-slate-400">
            Biaya operasional di luar kasir (sewa, gaji, listrik) belum tercatat di sistem, jadi belum ikut mengurangi laba bersih.
        </p>
    </x-filament::section>

    <!-- Rekap kas toko: modal awal saat buka toko sampai uang dihitung saat tutup -->
    <x-filament::section heading="Rekap Kas Toko" description="Modal awal saat buka toko, uang tunai masuk, dan uang yang dihitung saat tutup toko.">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ([
                ['Modal awal', $cash['totals']['opening_float'], 'text-slate-900'],
                ['Tunai masuk (bersih kembalian)', $cash['totals']['cash_in'], 'text-slate-900'],
                ['Uang seharusnya', $cash['totals']['expected_cash'], 'text-navy-600'],
                ['Selisih kas', $cash['totals']['difference'], $cash['totals']['difference'] < 0 ? 'text-rose-600' : ($cash['totals']['difference'] > 0 ? 'text-emerald-600' : 'text-slate-900')],
            ] as [$label, $value, $color])
                <div class="rounded-xl border border-slate-200 bg-white p-3">
                    <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">{{ $label }}</p>
                    <p class="mt-1 break-words text-base font-extrabold tabular {{ $color }}">{{ \App\Support\Format::rupiah($value) }}</p>
                </div>
            @endforeach
        </div>

        @if ($cash['totals']['open_count'] > 0)
            <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800">
                {{ $cash['totals']['open_count'] }} toko masih buka. Uang dihitung dan selisihnya baru tercatat setelah toko ditutup dari layar kasir.
            </p>
        @endif

        <div class="mt-4 overflow-x-auto">
            <table class="w-full min-w-[48rem] text-sm">
                <thead>
                    <tr class="border-b border-slate-100 text-left text-xs font-bold uppercase tracking-wider text-slate-400">
                        <th class="pb-3">Buka / Tutup</th>
                        <th class="pb-3">Kasir</th>
                        <th class="pb-3 text-right">Modal Awal</th>
                        <th class="pb-3 text-right">Tunai Masuk</th>
                        <th class="pb-3 text-right">Seharusnya</th>
                        <th class="pb-3 text-right">Dihitung</th>
                        <th class="pb-3 text-right">Selisih</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($cash['rows'] as $row)
                        <tr class="align-top transition hover:bg-slate-50/60">
                            <td class="py-2.5">
                                <span class="block font-medium text-slate-800">{{ $row['shift']->opened_at?->translatedFormat('d M Y, H:i') }}</span>
                                @if ($row['is_open'])
                                    <span class="mt-0.5 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800">Masih buka</span>
                                @else
                                    <span class="block text-[11px] text-slate-400">Tutup {{ $row['shift']->closed_at?->translatedFormat('d M, H:i') }}</span>
                                @endif
                            </td>
                            <td class="py-2.5">
                                <span class="block font-semibold text-slate-800">{{ $row['shift']->cashier?->name ?? '—' }}</span>
                                @if ($this->outlets->count() > 1)
                                    <span class="block text-[11px] text-slate-400">{{ $row['shift']->outlet?->name }}</span>
                                @endif
                            </td>
                            <td class="py-2.5 text-right tabular text-slate-700">{{ \App\Support\Format::rupiah($row['opening_float']) }}</td>
                            <td class="py-2.5 text-right tabular text-slate-700">{{ \App\Support\Format::rupiah($row['cash_in']) }}</td>
                            <td class="py-2.5 text-right tabular font-bold text-navy-600">{{ \App\Support\Format::rupiah($row['expected_cash']) }}</td>
                            <td class="py-2.5 text-right tabular font-bold text-slate-900">{{ $row['counted_cash'] === null ? '—' : \App\Support\Format::rupiah($row['counted_cash']) }}</td>
                            <td @class([
                                'py-2.5 text-right tabular font-extrabold',
                                'text-slate-400' => $row['difference'] === null || $row['difference'] == 0,
                                'text-rose-600' => $row['difference'] !== null && $row['difference'] < 0,
                                'text-emerald-600' => $row['difference'] !== null && $row['difference'] > 0,
                            ])>
                                @if ($row['difference'] === null)
                                    —
                                @else
                                    {{ $row['difference'] > 0 ? '+' : ($row['difference'] < 0 ? '−' : '') }}{{ \App\Support\Format::rupiah(abs($row['difference'])) }}
                                @endif
                            </td>
                        </tr>
                        @if (filled($row['shift']->notes))
                            <tr>
                                <td colspan="7" class="pb-2.5 text-[11px] text-slate-500">Catatan: {{ $row['shift']->notes }}</td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="7" class="py-8 text-center text-xs text-slate-400">Belum ada toko yang dibuka pada periode ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>

    <div class="grid gap-6 xl:grid-cols-2">
        <x-filament::section heading="Menu Terlaris (Top Products)">
            <div class="overflow-x-auto">
            <table class="min-w-[20rem] w-full text-sm">
                <thead>
                    <tr class="border-b border-slate-100 text-left text-xs font-bold uppercase tracking-wider text-slate-400">
                        <th class="pb-3">Menu</th>
                        <th class="pb-3 text-right">Terjual</th>
                        <th class="pb-3 text-right">Omzet</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($this->topProducts as $row)
                        <tr class="hover:bg-slate-50/60 transition">
                            <td class="py-2.5 font-semibold text-slate-900">{{ $row->name }}</td>
                            <td class="py-2.5 text-right tabular font-bold text-slate-700">{{ (float) $row->qty }}x</td>
                            <td class="py-2.5 text-right tabular font-extrabold text-navy-500">{{ \App\Support\Format::rupiah($row->total) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="py-8 text-center text-xs text-slate-400">Belum ada penjualan pada periode ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        </x-filament::section>

        <x-filament::section heading="Pecahan Metode Pembayaran">
            <div class="overflow-x-auto">
            <table class="min-w-[20rem] w-full text-sm">
                <thead>
                    <tr class="border-b border-slate-100 text-left text-xs font-bold uppercase tracking-wider text-slate-400">
                        <th class="pb-3">Metode Bayar</th>
                        <th class="pb-3 text-right">Transaksi</th>
                        <th class="pb-3 text-right">Total Diterima</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($this->payments as $row)
                        <tr class="hover:bg-slate-50/60 transition">
                            <td class="py-2.5 font-semibold text-slate-900">
                                <span class="rounded-lg bg-navy-50 px-2 py-0.5 text-xs font-bold text-navy-900">
                                    {{ $row->method_name }}
                                </span>
                            </td>
                            <td class="py-2.5 text-right tabular font-bold text-slate-700">{{ (int) $row->payments }}x</td>
                            <td class="py-2.5 text-right tabular font-extrabold text-slate-900">{{ \App\Support\Format::rupiah($row->total) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="py-8 text-center text-xs text-slate-400">Belum ada pembayaran pada periode ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        </x-filament::section>
    </div>

    <x-filament::section heading="Rincian Penghasilan Harian" description="Penjualan, modal bahan, selisih kas toko, dan laba bersih per hari.">
        <div class="max-h-96 overflow-x-auto overflow-y-auto">
            <table class="min-w-[40rem] w-full text-sm">
                <thead>
                    <tr class="border-b border-slate-100 text-left text-xs font-bold uppercase tracking-wider text-slate-400">
                        <th class="pb-3">Hari & Tanggal</th>
                        <th class="pb-3 text-right">Penjualan Bersih</th>
                        <th class="pb-3 text-right">HPP</th>
                        <th class="pb-3 text-right">Laba Kotor</th>
                        <th class="pb-3 text-right">Selisih Kas</th>
                        <th class="pb-3 text-right">Laba Bersih</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($this->dailyProfit as $day => $row)
                        <tr class="hover:bg-slate-50/60 transition">
                            <td class="py-2.5 font-medium text-slate-800">{{ \Carbon\CarbonImmutable::parse($day)->translatedFormat('l, d F Y') }}</td>
                            <td class="py-2.5 text-right tabular font-bold text-navy-500">{{ \App\Support\Format::rupiah($row['revenue']) }}</td>
                            <td class="py-2.5 text-right tabular text-slate-500">{{ \App\Support\Format::rupiah($row['cogs']) }}</td>
                            <td class="py-2.5 text-right tabular font-semibold text-slate-800">{{ \App\Support\Format::rupiah($row['gross_margin']) }}</td>
                            <td @class([
                                'py-2.5 text-right tabular font-semibold',
                                'text-slate-400' => $row['cash_difference'] == 0,
                                'text-rose-600' => $row['cash_difference'] < 0,
                                'text-emerald-600' => $row['cash_difference'] > 0,
                            ])>{{ $row['cash_difference'] > 0 ? '+' : ($row['cash_difference'] < 0 ? '−' : '') }}{{ \App\Support\Format::rupiah(abs($row['cash_difference'])) }}</td>
                            <td @class([
                                'py-2.5 text-right tabular font-extrabold',
                                'text-emerald-700' => $row['net_profit'] >= 0,
                                'text-rose-700' => $row['net_profit'] < 0,
                            ])>{{ \App\Support\Format::rupiah($row['net_profit']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
