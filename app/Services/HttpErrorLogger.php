<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;

class HttpErrorLogger
{
    public function __construct(private ?LoggerInterface $logger = null) {}

    public function report(Throwable $exception, Request $request, int $status): void
    {
        try {
            $user = $request->user();

            $this->logger()->warning('http_error_'.$status, [
                'status' => $status,
                'time' => now()->toIso8601String(),
                'method' => $request->method(),
                'path' => '/'.$request->path(),
                'user_id' => $user?->id,
                // 405 terjadi saat routing, sebelum StartSession/auth berjalan,
                // sehingga user sering tidak terbaca. Jangan memulai sesi penuh
                // hanya untuk mencatat; tandai apa adanya.
                'user_note' => $user === null ? 'user tidak terbaca (sebelum sesi)' : null,
                'role' => $user?->role?->slug,
                'branch_id' => $user?->branch_id,
                'branch' => $user?->branch?->name,
                'user_agent' => Str::limit((string) $request->userAgent(), 120, ''),
                'referer_path' => $this->refererPath($request),
            ]);
        } catch (Throwable) {
            // Pencatatan error tidak boleh menggagalkan respons error itu sendiri.
        }
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= Log::channel('daily');
    }

    private function refererPath(Request $request): ?string
    {
        $referer = (string) $request->headers->get('referer', '');
        if ($referer === '') {
            return null;
        }

        $path = parse_url($referer, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : null;
    }
}
