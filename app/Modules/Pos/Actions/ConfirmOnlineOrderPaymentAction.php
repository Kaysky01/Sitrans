<?php

namespace App\Modules\Pos\Actions;

use App\Exceptions\ConflictError;
use App\Exceptions\ValidationError;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\Audit\ActivityLogger;
use Illuminate\Support\Facades\DB;

/**
 * Kasir mengonfirmasi bahwa pelanggan online sudah membayar. Baru di titik
 * ini pembayaran dicatat, stok dipotong dan pesanan dihitung sebagai omzet.
 */
final class ConfirmOnlineOrderPaymentAction
{
    public function __construct(private readonly PayOrderAction $pay) {}

    public function execute(Order $order, User $cashier, ?int $paymentMethodId = null): Order
    {
        return DB::transaction(function () use ($order, $cashier, $paymentMethodId): Order {
            if (! $order->awaitsPaymentConfirmation()) {
                throw new ConflictError(
                    'Pesanan ini tidak sedang menunggu konfirmasi pembayaran. Muat ulang daftar pesanan.',
                    'status',
                    'STATUS_TIDAK_VALID',
                );
            }

            $method = $this->resolveMethod($order, $paymentMethodId);

            // Kasir yang mengonfirmasi tercatat sebagai penanggung jawab
            // transaksi, sehingga uang tunai masuk ke shift kasnya.
            if ($order->user_id === null) {
                $order->forceFill(['user_id' => $cashier->getKey()])->save();
            }

            $paid = $this->pay->execute($order, [[
                'payment_method_id' => $method->getKey(),
                'method_name' => $method->name,
                'method_type' => $method->type,
                'amount' => (float) $order->grand_total,
            ]]);

            app(ActivityLogger::class)->log(
                'order.payment_confirmed',
                "Pembayaran pesanan online {$paid->number} dikonfirmasi ({$method->name})",
                $paid,
                ['payment_method_id' => $method->getKey()],
                user: $cashier,
            );

            return $paid;
        });
    }

    private function resolveMethod(Order $order, ?int $paymentMethodId): PaymentMethod
    {
        $id = $paymentMethodId ?? $order->requested_payment_method_id;

        $query = PaymentMethod::query()->where('is_active', true);

        $method = $id !== null
            ? (clone $query)->whereKey($id)->first()
            : $query->orderBy('sort_order')->first();

        if ($method === null) {
            throw ValidationError::with(
                'payment_method',
                'Metode pembayaran tidak tersedia. Aktifkan metode pembayaran di Pengaturan.',
                'METODE_BAYAR_TIDAK_ADA',
            );
        }

        return $method;
    }
}
