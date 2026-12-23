<?php

namespace App\Services;

use Illuminate\Support\Sleep;
use Throwable;

/**
 * Aturan ulang permintaan Google Sheets yang dipakai bersama oleh push lead dan
 * sinkron promo: 429 memakai jeda kuota panjang, 5xx jeda pendek.
 */
class GoogleSheetsRequestRetry
{
    public function run(callable $operation, bool $retryOnServerError = true): mixed
    {
        $quotaAttempt = 0;
        $serverAttempt = 0;
        while (true) {
            try {
                return $operation();
            } catch (Throwable $exception) {
                $httpCode = $this->httpCode($exception);

                if ($httpCode === 429) {
                    $quotaAttempt++;
                    if ($quotaAttempt >= 5) {
                        throw $exception;
                    }
                    $baseSeconds = [1 => 5, 2 => 15, 3 => 30, 4 => 60][$quotaAttempt];
                    Sleep::for($baseSeconds)->seconds()->and(random_int(0, 999))->milliseconds();

                    continue;
                }

                if ($retryOnServerError && in_array($httpCode, [500, 502, 503, 504], true)) {
                    $serverAttempt++;
                    if ($serverAttempt >= 3) {
                        throw $exception;
                    }
                    Sleep::for(250 * (2 ** ($serverAttempt - 1)))->milliseconds();

                    continue;
                }

                throw $exception;
            }
        }
    }

    public function httpCode(Throwable $exception): ?int
    {
        for ($current = $exception, $depth = 0; $current !== null && $depth < 5; $current = $current->getPrevious(), $depth++) {
            $code = $current->getCode();
            if (is_int($code) && $code >= 100 && $code <= 599) {
                return $code;
            }
            if (is_string($code) && ctype_digit($code) && (int) $code >= 100 && (int) $code <= 599) {
                return (int) $code;
            }
            if (method_exists($current, 'getResponse')) {
                try {
                    $response = $current->getResponse();
                    $status = $response !== null && method_exists($response, 'getStatusCode') ? (int) $response->getStatusCode() : 0;
                    if ($status >= 100 && $status <= 599) {
                        return $status;
                    }
                } catch (Throwable) {
                    // Respons tidak tersedia; lanjutkan ke previous.
                }
            }
        }

        return null;
    }
}
