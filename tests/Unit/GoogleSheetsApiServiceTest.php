<?php

namespace Tests\Unit;

use App\Services\ExternalWriteGuard;
use App\Services\GoogleSheetsApiService;
use Google\Service\Sheets\ValueRange;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class GoogleSheetsApiServiceTest extends TestCase
{
    public function test_write_values_normalize_null_and_sparse_numeric_keys_to_dense_rows(): void
    {
        $service = (new ReflectionClass(GoogleSheetsApiService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(GoogleSheetsApiService::class, 'normalizeWriteValues');
        $method->setAccessible(true);

        $values = $method->invoke($service, [[0 => 'A', 2 => null, 5 => 'F'], [0 => null, 1 => 'B']]);

        $this->assertSame([['A', '', '', '', '', 'F'], ['', 'B']], $values);
        $payload = (new ValueRange(['values' => $values]))->toSimpleObject();
        $this->assertSame('["A","","","","","F"]', json_encode($payload->values[0], JSON_THROW_ON_ERROR));
    }

    public function test_real_google_service_still_requires_credentials_when_constructed_directly(): void
    {
        $missingCredentialsPath = storage_path('app/google/ci-test-missing-service-account.json');
        config()->set('services.google_sheets.credentials_path', $missingCredentialsPath);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Google Sheets credentials file tidak ditemukan: '.$missingCredentialsPath);

        new GoogleSheetsApiService(new ExternalWriteGuard);
    }
}
