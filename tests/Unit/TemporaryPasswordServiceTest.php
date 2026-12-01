<?php

namespace Tests\Unit;

use App\Services\TemporaryPasswordService;
use PHPUnit\Framework\TestCase;

class TemporaryPasswordServiceTest extends TestCase
{
    public function test_br71_generates_fruit_password_with_four_digits(): void
    {
        $password = (new TemporaryPasswordService)->generate();

        $this->assertMatchesRegularExpression('/^[A-Z][a-z]+\d{4}$/', $password);
    }
}
