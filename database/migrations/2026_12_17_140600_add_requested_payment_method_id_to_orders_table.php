<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Metode bayar yang dipilih pelanggan saat memesan online. Pesanan online
     * tidak langsung dibayar; kasir mengonfirmasi pembayaran memakai metode ini.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('requested_payment_method_id')
                ->nullable()
                ->after('cash_shift_id')
                ->constrained('payment_methods')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requested_payment_method_id');
        });
    }
};
