<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Tipe pesanan kini hanya Dine In dan Take Away.
     * Pesanan Pickup lama diubah menjadi Take Away agar tetap terbaca.
     */
    public function up(): void
    {
        DB::table('orders')
            ->where('type', 'pickup')
            ->update(['type' => 'takeaway']);
    }

    public function down(): void
    {
        // Tidak bisa dikembalikan: tipe Pickup sudah tidak dipakai.
    }
};
