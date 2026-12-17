<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trial length (days) for a newly registered cafe
    |--------------------------------------------------------------------------
    */
    'trial_days' => (int) env('SITRANS_TRIAL_DAYS', 14),

    /*
    |--------------------------------------------------------------------------
    | Display currency
    |--------------------------------------------------------------------------
    */
    'currency' => 'IDR',
    'currency_symbol' => 'Rp',

    /*
    |--------------------------------------------------------------------------
    | Default tax / service defaults used at registration
    |--------------------------------------------------------------------------
    */
    'default_pb1_rate' => 10,
    'default_service_rate' => 5,

    /*
    |--------------------------------------------------------------------------
    | Paket langganan (jumlah bulan => harga dalam rupiah)
    |--------------------------------------------------------------------------
    | 1 bulan dihitung 30 hari. Ubah harga lewat .env tanpa menyentuh kode.
    */
    'days_per_month' => 30,

    'plans' => [
        1 => (int) env('SITRANS_PRICE_1_MONTH', 149000),
        3 => (int) env('SITRANS_PRICE_3_MONTHS', 399000),
        6 => (int) env('SITRANS_PRICE_6_MONTHS', 749000),
        12 => (int) env('SITRANS_PRICE_12_MONTHS', 1399000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Kontak admin Sitrans (ditampilkan di halaman Langganan owner)
    |--------------------------------------------------------------------------
    | WhatsApp memakai format internasional tanpa "+" atau spasi, mis.
    | 6281234567890. Kosongkan untuk menyembunyikan tombol WhatsApp.
    */
    'admin_contact' => [
        'whatsapp' => env('SITRANS_ADMIN_WHATSAPP'),
        'email' => env('SITRANS_ADMIN_EMAIL', 'halo@sitrans.biz.id'),
        'payment_instructions' => env('SITRANS_PAYMENT_INSTRUCTIONS', 'Transfer ke rekening resmi Sitrans yang dikirim admin, lalu kirim bukti transfer lewat WhatsApp atau email.'),
    ],
];
