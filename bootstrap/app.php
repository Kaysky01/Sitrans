<?php

use App\Exceptions\AppError;
use App\Exceptions\ValidationError;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnsureTenantIsActive;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Tenant\TenantNotResolvedException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        // Hanya terima Host sitrans.biz.id (dan subdomainnya, mis. www) di produksi, supaya
        // link reset password tidak bisa diarahkan ke domain lain lewat header
        // Host palsu. Otomatis nonaktif di environment local & saat test.
        $middleware->trustHosts();

        // Situs berada di belakang Cloudflare: percayai header X-Forwarded-*
        // HANYA dari IP Cloudflare, supaya request()->ip() berisi IP asli
        // pengunjung (dipakai rate limit login/registrasi/pesanan) dan skema
        // HTTPS terbaca benar. Request langsung ke IP server tidak bisa
        // memalsukan IP. Daftar resmi: https://www.cloudflare.com/ips/
        $middleware->trustProxies(
            at: [
                '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
                '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
                '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
                '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
                '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
                '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
            ],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Tamu yang membuka halaman terproteksi diarahkan ke login panel yang
        // sesuai (tidak ada route bernama "login" di aplikasi ini).
        $middleware->redirectGuestsTo(
            fn (Request $request): string => $request->is('admin', 'admin/*', 'impersonate/*')
                ? '/admin/login'
                : '/app/login',
        );

        $middleware->alias([
            'tenant' => ResolveTenant::class,
            'tenant.active' => EnsureTenantIsActive::class,
            'api.key' => AuthenticateApiKey::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Semua request API atau XHR yang mengharapkan JSON dirender sebagai
        // JSON; request halaman web (termasuk Livewire) tetap pakai rendering
        // default Laravel + Livewire.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Format response error seragam untuk seluruh endpoint JSON:
        // { success: false, code: "STOK_TIDAK_CUKUP", message: "...", errors: {...} }
        // Detail teknis (stack trace) tetap hanya masuk ke log server.
        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $code = 'KESALAHAN_SERVER';
            $message = 'Server sedang bermasalah, coba beberapa saat lagi.';
            $status = 500;
            $errors = [];

            if ($exception instanceof ValidationException) {
                $code = $exception instanceof ValidationError
                    ? $exception->errorCode
                    : 'VALIDASI_GAGAL';
                $message = 'Periksa kembali data yang kamu isi.';
                $status = 422;
                $errors = collect($exception->errors())
                    ->map(fn (array $messages): string => (string) reset($messages))
                    ->all();
            } elseif ($exception instanceof AppError) {
                $code = $exception->errorCode;
                $message = $exception->getMessage();
                $status = $exception->httpStatus;
                $errors = $exception->errors();
            } elseif ($exception instanceof AuthenticationException) {
                $code = 'SESI_BERAKHIR';
                $message = 'Sesi berakhir, silakan login kembali.';
                $status = 401;
            } elseif ($exception instanceof AuthorizationException) {
                $code = 'TANPA_IZIN';
                $message = 'Kamu tidak punya izin untuk aksi ini.';
                $status = 403;
            } elseif ($exception instanceof ModelNotFoundException) {
                $code = 'TIDAK_DITEMUKAN';
                $message = 'Data yang kamu cari tidak ditemukan. Mungkin sudah dihapus atau tidak pernah ada.';
                $status = 404;
            } elseif ($exception instanceof ThrottleRequestsException) {
                $code = 'TERLALU_BANYAK_PERCOBAAN';
                $message = 'Terlalu banyak percobaan. Tunggu beberapa menit lalu coba lagi.';
                $status = 429;
            } elseif ($exception instanceof TenantNotResolvedException) {
                $code = 'KAFE_TIDAK_TERHUBUNG';
                $message = 'Kafe tidak dikenali dari request ini. Periksa API key atau login kembali.';
                $status = 403;
            } elseif ($exception instanceof HttpExceptionInterface) {
                $status = $exception->getStatusCode();

                // Pesan abort() yang memang ditulis ramah (bahasa Indonesia)
                // dipertahankan; pesan bawaan Symfony diganti dengan pesan
                // generik yang ramah pengguna.
                $custom = $exception->getMessage();
                $generic = [
                    400 => 'Permintaan tidak valid.',
                    401 => 'Sesi berakhir, silakan login kembali.',
                    403 => 'Kamu tidak punya izin untuk aksi ini.',
                    404 => 'Data yang kamu cari tidak ditemukan.',
                    409 => 'Perubahan tidak bisa diproses karena data sudah berubah.',
                    422 => 'Periksa kembali data yang kamu isi.',
                    429 => 'Terlalu banyak percobaan. Tunggu beberapa menit lalu coba lagi.',
                ];
                $code = match (true) {
                    $status === 401 => 'SESI_BERAKHIR',
                    $status === 403 => 'TANPA_IZIN',
                    $status === 404 => 'TIDAK_DITEMUKAN',
                    $status === 409 => 'KONFLIK_STATUS',
                    $status === 422 => 'VALIDASI_GAGAL',
                    $status === 429 => 'TERLALU_BANYAK_PERCOBAAN',
                    $status >= 500 => 'KESALAHAN_SERVER',
                    default => 'PERMINTAAN_TIDAK_VALID',
                };
                $message = $generic[$status] ?? (mb_strpos((string) $custom, ' ') !== false ? $custom : $message);

                if ($status >= 500) {
                    $message = 'Server sedang bermasalah, coba beberapa saat lagi.';
                }
            }

            return response()->json([
                'success' => false,
                'code' => $code,
                'message' => $message,
                'errors' => $errors,
            ], $status);
        });

        // Konteks teknis untuk log server (bukan untuk pengguna).
        $exceptions->context(function (Throwable $exception, array $context): array {
            return [
                ...$context,
                'endpoint' => request()->getMethod().' '.request()->getPathInfo(),
                'user_id' => auth()->id(),
            ];
        });
    })->create();
