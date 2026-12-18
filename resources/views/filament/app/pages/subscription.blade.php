<x-filament-panels::page>
    @php
        $tenant = $this->tenant;
        $pending = $this->pendingRequest;
        $isOwner = $this->isOwner();
        $whatsappUrl = $this->whatsappUrl();
        $emailUrl = $this->emailUrl();
        $endsAt = $tenant?->accessEndsAt();
        $daysLeft = $this->daysLeft();
        $monthlyBase = $this->monthlyBasePrice();
    @endphp

    @if ($tenant === null)
        <x-filament::section>
            <p class="text-sm text-slate-500">Tidak ada kafe aktif pada sesi ini.</p>
        </x-filament::section>
    @else
        {{-- Status langganan --}}
        <div class="relative overflow-hidden rounded-3xl border border-navy-500/20 bg-gradient-to-r from-navy-500/10 via-orange-500/10 to-navy-500/10 p-4 shadow-sm sm:p-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="min-w-0">
                    <span class="rounded-full bg-navy-500/10 px-3 py-1 text-xs font-bold text-navy-900">Akun Kafe Terdaftar</span>
                    <h2 class="mt-2 break-words font-display text-xl font-black text-slate-900 sm:text-2xl">{{ $tenant->name }}</h2>
                    <p class="mt-1 text-xs text-slate-500">Paket Langganan Kafe & Multi-Outlet Sitrans</p>
                </div>
                <x-filament::badge :color="$this->statusColor()" size="lg">
                    {{ $this->statusLabel() }}
                </x-filament::badge>
            </div>

            <dl class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-sm">
                    <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                        {{ $tenant->status === \App\Models\Tenant::STATUS_ACTIVE ? 'Langganan Berakhir' : 'Uji Coba Berakhir' }}
                    </dt>
                    <dd class="mt-1 text-lg font-extrabold text-slate-900">
                        {{ $endsAt?->translatedFormat('d F Y') ?? 'Tanpa batas' }}
                    </dd>
                </div>
                <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-sm">
                    <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Sisa Masa Aktif</dt>
                    <dd @class([
                        'mt-1 text-lg font-extrabold',
                        'text-navy-500' => $daysLeft === null || $daysLeft > 7,
                        'text-amber-600' => $daysLeft !== null && $daysLeft > 0 && $daysLeft <= 7,
                        'text-rose-600' => $daysLeft === 0,
                    ])>
                        {{ $daysLeft !== null ? $daysLeft.' hari' : '—' }}
                    </dd>
                </div>
                <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-sm">
                    <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Pengajuan Perpanjangan</dt>
                    <dd class="mt-1 text-lg font-extrabold {{ $pending ? 'text-amber-600' : 'text-slate-400' }}">
                        {{ $pending ? 'Menunggu konfirmasi' : 'Tidak ada' }}
                    </dd>
                </div>
            </dl>
        </div>

        @if (! $tenant->isActive())
            <div class="rounded-3xl border border-rose-300 bg-rose-50/80 p-4 shadow-sm sm:p-6">
                <div class="flex items-start gap-3 sm:gap-4">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-2xl bg-rose-600 text-white shadow-sm">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-5 w-5" />
                    </div>
                    <div>
                        <p class="font-display font-bold text-slate-900">Masa Langganan Telah Berakhir</p>
                        <p class="mt-1 text-xs leading-relaxed text-slate-600">
                            Akses ke menu dan kasir dinonaktifkan sementara.
                            @if ($isOwner)
                                Pilih paket di bawah untuk memperpanjang, lalu hubungi admin untuk konfirmasi pembayaran.
                            @else
                                Minta pemilik kafe memperpanjang langganan, atau hubungi admin Sitrans.
                            @endif
                        </p>
                    </div>
                </div>
            </div>
        @endif

        {{-- Perpanjang langganan (khusus owner) --}}
        @if ($isOwner)
            <x-filament::section>
                <x-slot name="heading">Perpanjang Langganan</x-slot>
                <x-slot name="description">
                    Masa aktif baru disambung dari tanggal berakhir saat ini, jadi sisa hari tidak hangus.
                </x-slot>

                @if ($pending)
                    <div class="rounded-2xl border border-amber-300 bg-amber-50 p-4">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-xs font-bold uppercase tracking-wider text-amber-700">Pengajuan #{{ $pending->getKey() }} · Menunggu konfirmasi admin</p>
                                <p class="mt-1 font-display text-lg font-black text-slate-900">
                                    Paket {{ $pending->durationLabel() }} · {{ \App\Support\Format::rupiah($pending->amount) }}
                                </p>
                                <p class="mt-1 text-xs text-slate-600">Diajukan {{ $pending->updated_at?->translatedFormat('d F Y, H:i') }}. {{ $this->paymentInstructions() }}</p>
                            </div>
                            <button type="button" wire:click="cancelRequest" wire:confirm="Batalkan pengajuan perpanjangan ini?"
                                class="shrink-0 rounded-xl border border-amber-300 bg-white px-3.5 py-2 text-xs font-bold text-amber-800 transition hover:bg-amber-100">
                                Batalkan Pengajuan
                            </button>
                        </div>
                    </div>
                @endif

                <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach ($this->plans as $months => $price)
                        @php
                            $normal = $monthlyBase * $months;
                            $saving = $normal > 0 && $months > 1 ? (int) round((1 - $price / $normal) * 100) : 0;
                        @endphp
                        <button type="button" wire:key="plan-{{ $months }}" wire:click="selectPlan({{ $months }})"
                            @class([
                                'relative flex flex-col rounded-2xl border p-4 text-left transition',
                                'border-navy-500 bg-navy-50 ring-2 ring-navy-500/25' => $selectedMonths === $months,
                                'border-slate-200 bg-white hover:border-navy-300 hover:bg-slate-50' => $selectedMonths !== $months,
                            ])>
                            @if ($saving > 0)
                                <span class="absolute right-3 top-3 rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-black text-emerald-700">Hemat {{ $saving }}%</span>
                            @endif
                            <span class="text-xs font-bold uppercase tracking-wider text-slate-500">{{ $months }} Bulan</span>
                            <span class="mt-2 font-display text-xl font-black text-slate-900">{{ \App\Support\Format::rupiah($price) }}</span>
                            <span class="mt-1 text-[11px] text-slate-500">≈ {{ \App\Support\Format::rupiah($price / $months) }} / bulan</span>
                        </button>
                    @endforeach
                </div>

                <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-xs text-slate-500">
                        Paket dipilih: <strong class="text-slate-800">{{ $selectedMonths }} bulan · {{ \App\Support\Format::rupiah($this->plans[$selectedMonths] ?? 0) }}</strong>
                    </p>
                    <x-filament::button wire:click="requestRenewal" wire:target="requestRenewal" icon="heroicon-o-arrow-path">
                        {{ $pending ? 'Ubah Pengajuan' : 'Ajukan Perpanjangan' }}
                    </x-filament::button>
                </div>
            </x-filament::section>
        @endif

        {{-- Hubungi admin (semua staf) --}}
        <x-filament::section>
            <x-slot name="heading">Hubungi Admin Sitrans</x-slot>
            <x-slot name="description">
                Untuk konfirmasi pembayaran, kirim bukti transfer, atau pertanyaan seputar langganan.
            </x-slot>

            <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                @if ($whatsappUrl)
                    <a href="{{ $whatsappUrl }}" target="_blank" rel="noopener"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-bold text-white shadow-sm transition hover:bg-emerald-700">
                        <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="h-5 w-5" />
                        Hubungi via WhatsApp
                    </a>
                @endif
                @if ($emailUrl)
                    <a href="{{ $emailUrl }}"
                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold text-slate-700 shadow-sm transition hover:bg-slate-50">
                        <x-filament::icon icon="heroicon-o-envelope" class="h-5 w-5" />
                        Email {{ $this->adminEmail() }}
                    </a>
                @endif
                @if (! $whatsappUrl && ! $emailUrl)
                    <p class="text-sm text-slate-500">Kontak admin belum diatur.</p>
                @endif
            </div>
            @if ($pending && $isOwner)
                <p class="mt-3 text-xs text-slate-500">Pesan otomatis sudah berisi detail pengajuan #{{ $pending->getKey() }}.</p>
            @endif
        </x-filament::section>

        {{-- Riwayat langganan (khusus owner) --}}
        @if ($isOwner)
            <x-filament::section heading="Riwayat Langganan">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[36rem] text-sm">
                        <thead>
                            <tr class="border-b border-slate-100 text-left text-xs font-bold uppercase tracking-wider text-slate-400">
                                <th class="pb-3">Tanggal</th>
                                <th class="pb-3">Paket</th>
                                <th class="pb-3">Masa Aktif</th>
                                <th class="pb-3">Status</th>
                                <th class="pb-3 text-right">Nominal</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($this->history as $payment)
                                <tr>
                                    <td class="py-2.5 text-slate-700">{{ ($payment->paid_at ?? $payment->updated_at)?->translatedFormat('d M Y') }}</td>
                                    <td class="py-2.5 font-semibold text-slate-800">{{ $payment->durationLabel() }}</td>
                                    <td class="py-2.5 text-slate-600">
                                        @if ($payment->period_start && $payment->period_end)
                                            {{ $payment->period_start->translatedFormat('d M Y') }} – {{ $payment->period_end->translatedFormat('d M Y') }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="py-2.5">
                                        @php $rejected = $payment->status === \App\Models\SubscriptionPayment::STATUS_CANCELLED && str_starts_with((string) $payment->note, 'Ditolak admin'); @endphp
                                        <x-filament::badge :color="$payment->status === \App\Models\SubscriptionPayment::STATUS_PAID ? 'success' : ($rejected ? 'danger' : 'gray')">
                                            {{ $rejected ? 'Ditolak admin' : $payment->statusLabel() }}
                                        </x-filament::badge>
                                        @if ($rejected && str_contains((string) $payment->note, ':'))
                                            <p class="mt-1 max-w-xs text-[11px] text-rose-700">{{ trim(\Illuminate\Support\Str::after($payment->note, ':')) }}</p>
                                        @endif
                                    </td>
                                    <td class="py-2.5 text-right tabular font-bold text-slate-900">{{ \App\Support\Format::rupiah($payment->amount) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-8 text-center text-xs text-slate-400">Belum ada riwayat perpanjangan.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif

        @if ($this->canManageApiKey())
            <x-filament::section>
                <x-slot name="heading">Kunci Akses API (Storefront & Integrasi)</x-slot>
                <x-slot name="description">
                    Gunakan kunci ini untuk menghubungkan aplikasi pemesanan atau integrasi pihak ketiga via header <code>X-Api-Key</code>.
                </x-slot>

                <div class="flex flex-wrap items-center gap-3">
                    <code class="break-all rounded-xl border border-slate-200 bg-slate-50 px-4 py-2.5 font-mono text-xs font-bold text-navy-900">
                        {{ $tenant->api_key ?? 'Belum tersedia' }}
                    </code>
                    <x-filament::button
                        color="gray"
                        size="sm"
                        wire:click="regenerateApiKey"
                        wire:confirm="Buat ulang kunci API? Kunci lama akan berhenti bekerja."
                    >
                        Buat Ulang Kunci
                    </x-filament::button>
                </div>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
