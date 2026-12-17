<?php

namespace App\Livewire\Pos;

use App\Exceptions\AppError;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PaymentMethod;
use App\Modules\Pos\Actions\AdvanceOrderFulfillmentAction;
use App\Modules\Pos\Actions\ConfirmOnlineOrderPaymentAction;
use App\Modules\Pos\Actions\VoidOrderAction;
use App\Modules\Pos\Enums\OrderFulfillmentStatus;
use App\Support\Access\RequiresPermission;
use App\Support\Tenant\OutletManager;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Papan kerja pesanan masuk. Menampilkan antrean aktif per outlet dan
 * menyediakan aksi Terima -> Proses -> Selesai.
 */
class IncomingOrders extends Component
{
    use RequiresPermission;

    protected function requiredPermission(): string
    {
        return 'orders.view';
    }

    public string $filter = 'all';

    public ?string $toastMessage = null;

    public string $toastType = 'success';

    /**
     * Metode bayar yang dipilih kasir per pesanan online (order id => method id).
     * Default-nya metode yang dipilih pelanggan.
     *
     * @var array<int, int|string|null>
     */
    public array $paymentChoice = [];

    #[Computed]
    public function outlet(): ?Outlet
    {
        return app(OutletManager::class)->current();
    }

    /**
     * Seluruh antrean aktif, dipakai untuk menghitung posisi antrean.
     *
     * @return Collection<int, Order>
     */
    #[Computed]
    public function allActiveOrders(): Collection
    {
        return Order::query()
            ->with(['items', 'outlet', 'cashier', 'requestedPaymentMethod'])
            ->activeFulfillment()
            ->when($this->outlet !== null, fn ($query) => $query->where('outlet_id', $this->outlet->getKey()))
            ->orderBy('ordered_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<int, int> order id => nomor antrean
     */
    #[Computed]
    public function queuePositions(): array
    {
        $positions = [];

        foreach ($this->allActiveOrders as $index => $order) {
            $positions[$order->getKey()] = $index + 1;
        }

        return $positions;
    }

    /**
     * @return Collection<int, Order>
     */
    #[Computed]
    public function orders(): Collection
    {
        if ($this->filter === 'all') {
            return $this->allActiveOrders;
        }

        $status = OrderFulfillmentStatus::tryFrom($this->filter);

        if ($status === null) {
            return $this->allActiveOrders;
        }

        return $this->allActiveOrders
            ->filter(fn (Order $order): bool => $order->fulfillment_status === $status)
            ->values();
    }

    /**
     * @return Collection<int, PaymentMethod>
     */
    #[Computed]
    public function paymentMethods(): Collection
    {
        return PaymentMethod::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function canHandlePayments(): bool
    {
        return auth()->user()?->can('pos.use') ?? false;
    }

    public function awaitingPaymentCount(): int
    {
        return $this->allActiveOrders
            ->filter(fn (Order $order): bool => $order->awaitsPaymentConfirmation())
            ->count();
    }

    /**
     * Kasir menyatakan pembayaran pesanan online sudah diterima.
     */
    public function confirmPayment(int $orderId): void
    {
        abort_unless($this->canHandlePayments(), 403);

        $order = $this->allActiveOrders->firstWhere('id', $orderId);

        if ($order === null) {
            $this->toast('Pesanan tidak ditemukan atau sudah selesai.', 'error');

            return;
        }

        $choice = $this->paymentChoice[$orderId] ?? null;
        $methodId = filled($choice) ? (int) $choice : null;

        try {
            app(ConfirmOnlineOrderPaymentAction::class)->execute($order, auth()->user(), $methodId);
        } catch (AppError|ValidationException $exception) {
            $message = $exception instanceof ValidationException
                ? (collect($exception->errors())->flatten()->first() ?? 'Pembayaran gagal dikonfirmasi.')
                : $exception->getMessage();

            $this->toast($message, 'error');

            return;
        }

        unset($this->allActiveOrders, $this->orders, $this->queuePositions, $this->paymentChoice[$orderId]);

        $this->toast("Pembayaran pesanan {$order->number} dikonfirmasi.");
    }

    /**
     * Tolak pesanan online yang belum dibayar (pesanan palsu / pelanggan
     * tidak datang). Tidak ada uang tercatat, jadi tidak perlu PIN supervisor.
     */
    public function reject(int $orderId): void
    {
        abort_unless($this->canHandlePayments(), 403);

        $order = $this->allActiveOrders->firstWhere('id', $orderId);

        if ($order === null || ! $order->awaitsPaymentConfirmation()) {
            $this->toast('Hanya pesanan online yang belum dibayar yang bisa ditolak.', 'error');

            return;
        }

        app(VoidOrderAction::class)->execute($order, auth()->user(), 'Pesanan online ditolak kasir (belum dibayar).');

        unset($this->allActiveOrders, $this->orders, $this->queuePositions);

        $this->toast("Pesanan {$order->number} ditolak.");
    }

    public function totalActive(): int
    {
        return $this->allActiveOrders->count();
    }

    public function countByStatus(OrderFulfillmentStatus $status): int
    {
        return $this->allActiveOrders
            ->filter(fn (Order $order): bool => $order->fulfillment_status === $status)
            ->count();
    }

    public function setFilter(string $filter): void
    {
        $this->filter = $filter;
    }

    public function accept(int $orderId): void
    {
        $this->advance($orderId, OrderFulfillmentStatus::Accepted);
    }

    public function process(int $orderId): void
    {
        $this->advance($orderId, OrderFulfillmentStatus::Processing);
    }

    public function complete(int $orderId): void
    {
        $this->advance($orderId, OrderFulfillmentStatus::Completed);
    }

    public function clearToast(): void
    {
        $this->toastMessage = null;
    }

    private function advance(int $orderId, OrderFulfillmentStatus $target): void
    {
        $order = $this->allActiveOrders->firstWhere('id', $orderId);

        if ($order === null) {
            $this->toast('Pesanan tidak ditemukan atau sudah selesai.', 'error');

            return;
        }

        try {
            app(AdvanceOrderFulfillmentAction::class)->execute($order, $target, auth()->user());
        } catch (ValidationException $exception) {
            $this->toast(
                collect($exception->errors())->flatten()->first() ?? 'Status pesanan tidak dapat diubah.',
                'error',
            );

            return;
        }

        unset($this->allActiveOrders, $this->orders, $this->queuePositions);

        $this->toast("Pesanan {$order->number} → {$target->label()}.");
    }

    public function toast(string $message, string $type = 'success'): void
    {
        $this->toastMessage = $message;
        $this->toastType = $type;
    }

    public function render(): View
    {
        return view('livewire.pos.incoming-orders');
    }
}
