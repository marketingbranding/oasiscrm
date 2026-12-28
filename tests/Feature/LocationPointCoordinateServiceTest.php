<?php

namespace Tests\Feature;

use App\Services\LocationPointCoordinateService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class LocationPointCoordinateServiceTest extends TestCase
{
    public function test_br55_short_maps_url_reads_coordinates_only_from_final_redirect_url(): void
    {
        Http::fake([
            'https://maps.app.goo.gl/office' => Http::response('', 302, ['Location' => 'https://www.google.com/maps/search/-6.200000,106.816666']),
            'https://www.google.com/maps/search/-6.200000,106.816666' => Http::response('', 200),
        ]);

        $result = (new LocationPointCoordinateService)->resolve('https://maps.app.goo.gl/office');

        $this->assertSame(-6.2, $result['latitude']);
        $this->assertSame(106.816666, $result['longitude']);
        $this->assertSame('search', $result['source']);
        $this->assertSame('https://www.google.com/maps/search/-6.200000,106.816666', $result['final_url']);
        Http::assertSentCount(2);
    }

    public function test_br55_each_redirect_host_is_checked_against_google_maps_allowlist(): void
    {
        Http::fake([
            'https://maps.app.goo.gl/office' => Http::response('', 302, ['Location' => 'https://example.test/redirect']),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Host tautan bukan host Google Maps yang diizinkan.');

        (new LocationPointCoordinateService)->resolve('https://maps.app.goo.gl/office');
    }

    public function test_br55_scheme_relative_redirect_host_is_checked_against_allowlist(): void
    {
        Http::fake([
            'https://maps.app.goo.gl/office' => Http::response('', 302, ['Location' => '//example.test/redirect']),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Host tautan bukan host Google Maps yang diizinkan.');

        (new LocationPointCoordinateService)->resolve('https://maps.app.goo.gl/office');
    }

    public function test_br55_redirect_limit_is_enforced_without_following_html(): void
    {
        Http::fakeSequence()
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/one'])
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/two'])
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/three'])
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/four'])
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/five'])
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/six'])
            ->push('<html>coordinates are not trusted</html>', 200);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('terlalu banyak redirect');

        (new LocationPointCoordinateService)->resolve('https://maps.app.goo.gl/office');
        Http::assertSentCount(6);
    }

    public function test_br55_maximum_successful_redirect_chain_is_allowed(): void
    {
        Http::fakeSequence()
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/one'])
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/two'])
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/three'])
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/four'])
            ->push('', 302, ['Location' => 'https://www.google.com/maps/search/-6.200000,106.816666'])
            ->push('', 200);

        $result = (new LocationPointCoordinateService)->resolve('https://maps.app.goo.gl/office');

        $this->assertSame(-6.2, $result['latitude']);
        $this->assertSame(106.816666, $result['longitude']);
        $this->assertSame('https://www.google.com/maps/search/-6.200000,106.816666', $result['final_url']);
        Http::assertSentCount(6);
    }

    public function test_br55_http_redirect_target_is_rejected(): void
    {
        Http::fake([
            'https://maps.app.goo.gl/office' => Http::response('', 302, ['Location' => 'http://maps.google.com/maps/search/-6.2,106.8']),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tautan Maps harus menggunakan HTTPS.');

        (new LocationPointCoordinateService)->resolve('https://maps.app.goo.gl/office');
    }

    public function test_br55_second_redirect_host_is_checked_against_allowlist(): void
    {
        Http::fakeSequence()
            ->push('', 302, ['Location' => 'https://maps.app.goo.gl/second'])
            ->push('', 302, ['Location' => 'https://example.test/redirect']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Host tautan bukan host Google Maps yang diizinkan.');

        (new LocationPointCoordinateService)->resolve('https://maps.app.goo.gl/office');
        Http::assertSentCount(2);
    }

    public function test_br55_redirect_timeout_requires_manual_coordinates(): void
    {
        Http::fake(fn (): never => throw new ConnectionException('timeout'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tautan Maps tidak dapat diikuti. Isi "lat, lng" secara manual.');

        (new LocationPointCoordinateService)->resolve('https://maps.app.goo.gl/office');
    }
}
