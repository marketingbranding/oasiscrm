<?php

namespace Tests\Unit;

use App\Services\LocationPointCoordinateService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LocationPointCoordinateServiceTest extends TestCase
{
    public function test_br55_manual_lat_lng_is_parsed_and_kept_in_indonesia(): void
    {
        $result = (new LocationPointCoordinateService)->parse(' -6.200000, 106.816666 ');

        $this->assertSame(-6.2, $result['latitude']);
        $this->assertSame(106.816666, $result['longitude']);
        $this->assertSame('manual', $result['source']);
        $this->assertFalse($result['warning']);
    }

    public function test_br55_pin_coordinates_take_priority_over_other_url_coordinates(): void
    {
        $result = (new LocationPointCoordinateService)->parse('https://www.google.com/maps/place/Kantor/@-6.175,106.827,17z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d-6.2!4d106.816666!16s0x0:0x0');

        $this->assertSame(-6.2, $result['latitude']);
        $this->assertSame(106.816666, $result['longitude']);
        $this->assertSame('pin', $result['source']);
        $this->assertFalse($result['warning']);
    }

    public function test_br55_maps_search_coordinates_are_read_from_the_final_url(): void
    {
        $result = (new LocationPointCoordinateService)->parse('https://www.google.com/maps/search/-6.200000,106.816666');

        $this->assertSame(-6.2, $result['latitude']);
        $this->assertSame(106.816666, $result['longitude']);
        $this->assertSame('search', $result['source']);
    }

    public function test_br55_map_center_coordinates_require_manual_confirmation(): void
    {
        $result = (new LocationPointCoordinateService)->parse('https://www.google.com/maps/@-6.175,106.827,17z');

        $this->assertSame(-6.175, $result['latitude']);
        $this->assertSame(106.827, $result['longitude']);
        $this->assertSame('map_center', $result['source']);
        $this->assertTrue($result['warning']);
    }

    public function test_br55_coordinates_outside_indonesia_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('di luar wilayah Indonesia');

        (new LocationPointCoordinateService)->parse('40.7128, -74.0060');
    }

    public function test_br55_nearby_singapore_coordinates_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('di luar wilayah Indonesia');

        (new LocationPointCoordinateService)->parse('1.3521, 103.8198');
    }

    public function test_br55_url_without_coordinates_requires_manual_lat_lng(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Isi "lat, lng" secara manual');

        (new LocationPointCoordinateService)->parse('https://www.google.com/maps/place/Kantor+OASIS');
    }
}
