<?php

namespace Tests\Unit;

use App\Services\TemporaryPasswordService;
use PHPUnit\Framework\TestCase;

class TemporaryPasswordServiceTest extends TestCase
{
    public function test_br71_generates_fruit_password_from_at_least_thirty_fruits_with_zero_padded_four_digits(): void
    {
        $service = new TemporaryPasswordService;
        $passwords = array_map(fn (): string => $service->generate(), range(1, 200));

        foreach ($passwords as $password) {
            $this->assertMatchesRegularExpression('/^[A-Z][a-z]+\d{4}$/', $password);
        }

        $fruits = (new \ReflectionClass(TemporaryPasswordService::class))->getConstant('FRUITS');
        $this->assertIsArray($fruits);
        $this->assertGreaterThanOrEqual(30, count($fruits));
    }
}
