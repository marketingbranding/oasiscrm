<?php

namespace Tests\Unit;

use App\Services\LocationPointCoordinateService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_br55_map_center_coordinates_are_marked_for_manual_confirmation(): void
    {
        $result = (new LocationPointCoordinateService)->parse('https://www.google.com/maps/@-6.175,106.827,17z');

        $this->assertSame(-6.175, $result['latitude']);
        $this->assertSame(106.827, $result['longitude']);
        $this->assertSame('map_center', $result['source']);
        $this->assertTrue($result['warning']);
    }

    #[DataProvider('foreignCoordinates')]
    public function test_br55_foreign_coordinates_are_rejected(string $coordinates): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('di luar wilayah Indonesia');

        (new LocationPointCoordinateService)->parse($coordinates);
    }

    /** @return array<string, array{string}> */
    public static function foreignCoordinates(): array
    {
        return [
            'United States' => ['40.7128, -74.0060'],
            'Singapore' => ['1.3521, 103.8198'],
            'Kuching Malaysia' => ['1.5533, 110.3592'],
            'Dili Timor-Leste' => ['-8.5569, 125.5603'],
            'Sabah Malaysia' => ['5.0, 116.0'],
        ];
    }

    #[DataProvider('validIndonesiaCoordinates')]
    public function test_br55_representative_indonesian_regions_are_accepted(string $coordinates): void
    {
        $result = (new LocationPointCoordinateService)->parse($coordinates);

        $this->assertFalse($result['warning']);
    }

    /** @return array<string, array{string}> */
    public static function validIndonesiaCoordinates(): array
    {
        return [
            'Jakarta' => ['-6.200000, 106.816666'],
            'Denpasar' => ['-8.65, 115.2167'],
            'Mataram' => ['-8.5833, 116.1167'],
            'Ambon' => ['-3.695, 128.181'],
            'Balikpapan' => ['-1.2654, 116.8312'],
            'Makassar' => ['-5.1477, 119.4327'],
            'Jayapura' => ['-2.533, 140.718'],
        ];
    }

    public function test_br55_url_without_coordinates_requires_manual_lat_lng(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Isi "lat, lng" secara manual');

        (new LocationPointCoordinateService)->parse('https://www.google.com/maps/place/Kantor+OASIS');
    }
}
