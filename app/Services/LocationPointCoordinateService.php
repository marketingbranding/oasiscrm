<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class LocationPointCoordinateService
{
    private const MAX_REDIRECTS = 5;

    private const TIMEOUT_SECONDS = 5;

    /** @var array<int, string> */
    private const ALLOWED_HOSTS = [
        'google.co.id',
        'google.com',
        'goo.gl',
        'maps.app.goo.gl',
        'maps.google.co.id',
        'maps.google.com',
        'www.google.co.id',
        'www.google.com',
    ];

    /**
     * @return array{latitude:float,longitude:float,source:string,warning:bool,message:?string,final_url:?string}
     */
    public function resolve(string $input): array
    {
        $input = trim($input);
        if ($this->isManualCoordinate($input)) {
            return $this->coordinatesFromPair($input, 'manual', false);
        }

        $url = $this->validateUrl($input);
        $finalUrl = $this->isShortHost($this->host($url)) ? $this->followRedirects($url) : $url;
        $result = $this->parseUrl($finalUrl);
        $result['final_url'] = $finalUrl;

        return $result;
    }

    /**
     * Parse a manual coordinate or a final Google Maps URL. This method never fetches HTML.
     *
     * @return array{latitude:float,longitude:float,source:string,warning:bool,message:?string,final_url:?string}
     */
    public function parse(string $input): array
    {
        $input = trim($input);
        if ($this->isManualCoordinate($input)) {
            return $this->coordinatesFromPair($input, 'manual', false);
        }

        return $this->parseUrl($this->validateUrl($input));
    }

    /**
     * @return array{latitude:float,longitude:float,source:string,warning:bool,message:?string,final_url:?string}
     */
    private function parseUrl(string $url): array
    {
        $parts = parse_url($url);
        $path = rawurldecode($parts['path'] ?? '');
        $query = [];
        parse_str($parts['query'] ?? '', $query);

        if (preg_match('/!3d(?<lat>[+-]?(?:\d+(?:\.\d+)?|\.\d+))!4d(?<lng>[+-]?(?:\d+(?:\.\d+)?|\.\d+))/i', $url, $match) === 1) {
            return $this->coordinates((float) $match['lat'], (float) $match['lng'], 'pin', false);
        }

        if (preg_match('/\/maps\/search\/(?<lat>[+-]?(?:\d+(?:\.\d+)?|\.\d+))\s*,\s*(?<lng>[+-]?(?:\d+(?:\.\d+)?|\.\d+))/i', $path, $match) === 1) {
            return $this->coordinates((float) $match['lat'], (float) $match['lng'], 'search', false);
        }

        if (preg_match('/@(?<lat>[+-]?(?:\d+(?:\.\d+)?|\.\d+))\s*,\s*(?<lng>[+-]?(?:\d+(?:\.\d+)?|\.\d+))/i', $path, $match) === 1) {
            return $this->coordinates((float) $match['lat'], (float) $match['lng'], 'map_center', true);
        }

        foreach (['query', 'q', 'll', 'center'] as $key) {
            $value = $query[$key] ?? null;
            if (is_string($value) && $this->isCoordinatePair($value)) {
                return $this->coordinatesFromPair($value, 'url', false);
            }
        }

        if (preg_match('/\/(?<lat>[+-]?(?:\d+(?:\.\d+)?|\.\d+))\s*,\s*(?<lng>[+-]?(?:\d+(?:\.\d+)?|\.\d+))(?:\/|$)/i', $path, $match) === 1) {
            return $this->coordinates((float) $match['lat'], (float) $match['lng'], 'url', false);
        }

        throw new InvalidArgumentException('Koordinat tidak terbaca dari URL akhir. Isi "lat, lng" secara manual.');
    }

    private function followRedirects(string $url): string
    {
        $visited = [];
        $current = $url;

        for ($redirect = 0; $redirect <= self::MAX_REDIRECTS; $redirect++) {
            $this->validateUrl($current);
            if (isset($visited[$current])) {
                throw new InvalidArgumentException('Tautan Maps memiliki redirect berulang.');
            }
            $visited[$current] = true;

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->withOptions(['allow_redirects' => false])
                    ->get($current);
            } catch (ConnectionException) {
                throw new InvalidArgumentException('Tautan Maps tidak dapat diikuti. Isi "lat, lng" secara manual.');
            }

            if ($response->status() < 300 || $response->status() >= 400) {
                return $current;
            }

            $location = $response->header('Location');
            if (! is_string($location) || trim($location) === '') {
                throw new InvalidArgumentException('Redirect Maps tidak memiliki URL tujuan yang valid.');
            }

            $current = $this->resolveRedirectUrl($current, trim($location));
        }

        throw new InvalidArgumentException('Tautan Maps terlalu banyak redirect. Isi "lat, lng" secara manual.');
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (filter_var($location, FILTER_VALIDATE_URL) !== false) {
            return $location;
        }

        $base = parse_url($baseUrl);
        $origin = ($base['scheme'] ?? 'https').'://'.$base['host'];
        if (isset($base['port'])) {
            $origin .= ':'.$base['port'];
        }

        if (str_starts_with($location, '//')) {
            return ($base['scheme'] ?? 'https').':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        if (str_starts_with($location, '?')) {
            return $origin.($base['path'] ?? '/').$location;
        }

        $basePath = $base['path'] ?? '/';
        $directory = rtrim(str_replace('\\', '/', dirname($basePath)), '/');

        return $origin.'/'.ltrim($directory.'/'.$location, '/');
    }

    private function validateUrl(string $input): string
    {
        if (filter_var($input, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Isi lokasi dengan format "lat, lng" atau tautan Google Maps yang valid.');
        }

        $parts = parse_url($input);
        if (strtolower($parts['scheme'] ?? '') !== 'https') {
            throw new InvalidArgumentException('Tautan Maps harus menggunakan HTTPS.');
        }

        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        if (! in_array($host, self::ALLOWED_HOSTS, true)) {
            throw new InvalidArgumentException('Host tautan bukan host Google Maps yang diizinkan.');
        }

        return $input;
    }

    private function host(string $url): string
    {
        return strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));
    }

    private function isShortHost(string $host): bool
    {
        return in_array($host, ['goo.gl', 'maps.app.goo.gl'], true);
    }

    private function isManualCoordinate(string $input): bool
    {
        return $this->isCoordinatePair($input);
    }

    private function isCoordinatePair(string $value): bool
    {
        return preg_match('/^\s*[+-]?(?:\d+(?:\.\d+)?|\.\d+)\s*,\s*[+-]?(?:\d+(?:\.\d+)?|\.\d+)\s*$/', $value) === 1;
    }

    /**
     * @return array{latitude:float,longitude:float,source:string,warning:bool,message:?string,final_url:?string}
     */
    private function coordinatesFromPair(string $pair, string $source, bool $warning): array
    {
        preg_match('/^\s*(?<lat>[+-]?(?:\d+(?:\.\d+)?|\.\d+))\s*,\s*(?<lng>[+-]?(?:\d+(?:\.\d+)?|\.\d+))\s*$/', $pair, $match);

        return $this->coordinates((float) $match['lat'], (float) $match['lng'], $source, $warning);
    }

    /**
     * @return array{latitude:float,longitude:float,source:string,warning:bool,message:?string,final_url:?string}
     */
    private function coordinates(float $latitude, float $longitude, string $source, bool $warning): array
    {
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw new InvalidArgumentException('Koordinat latitude atau longitude tidak valid.');
        }

        if (! $this->isInIndonesia($latitude, $longitude)) {
            throw new InvalidArgumentException('Koordinat berada di luar wilayah Indonesia.');
        }

        return [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'source' => $source,
            'warning' => $warning,
            'message' => $warning ? 'Koordinat ini berasal dari pusat layar Maps. Periksa titik pin sebelum menyimpan.' : null,
            'final_url' => null,
        ];
    }

    private function isInIndonesia(float $latitude, float $longitude): bool
    {
        foreach ($this->indonesiaPolygons() as $polygon) {
            if ($this->pointInPolygon($longitude, $latitude, $polygon)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Natural Earth 1:10m Admin-0 boundary for Indonesia, simplified to preserve its land polygons.
     * Source: https://github.com/nvkelso/natural-earth-vector (public domain).
     *
     * @return array<int, array<int, array{0:float,1:float}>>
     */
    private function indonesiaPolygons(): array
    {
        static $polygons;

        if (is_array($polygons)) {
            return $polygons;
        }

        $contents = file_get_contents(__DIR__.'/../../resources/data/indonesia-boundary.json');
        if ($contents === false) {
            throw new RuntimeException('Batas wilayah Indonesia tidak tersedia.');
        }

        $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('Batas wilayah Indonesia tidak valid.');
        }

        return $polygons = $decoded;
    }

    /** @param array<int, array{0:float,1:float}> $polygon */
    private function pointInPolygon(float $x, float $y, array $polygon): bool
    {
        $inside = false;
        $count = count($polygon);
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$xi, $yi] = $polygon[$i];
            [$xj, $yj] = $polygon[$j];
            $intersects = (($yi > $y) !== ($yj > $y))
                && ($x < (($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 0.0000001)) + $xi);
            if ($intersects) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }
}
