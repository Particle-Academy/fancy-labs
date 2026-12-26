<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CoworkDefinitionDigestTest extends TestCase
{
    use RefreshDatabase;

    /** Original approved Laravel definitions and neutral, unapproved Node/Python definitions. */
    public static function definitions(): array
    {
        return [
            ['cowork-laravel-v1', '389100f0941e8d3bdc8a57ddd4087aebed84c4bd3d598860754adf0e4fb821ff', LabTests::STATUS_APPROVED],
            ['cowork-laravel-v2', 'fe91055ec37b34c35c5b543656ff13dfe348bacda16f9e6d5ac91aaa31994be8', LabTests::STATUS_APPROVED],
            ['cowork-node-v1', 'a3e8ba49d82256028c1fb4fc0a6b174b6c8ab8f01e9cfb7b37fd9fabc3e94a74', LabTests::STATUS_AWAITING],
            ['cowork-python-v1', '07bada6701a96c6f610eb089f3c5ab519a85856ee074b6a26d3bf6af2580b375', LabTests::STATUS_AWAITING],
        ];
    }

    #[DataProvider('definitions')]
    public function test_a_fresh_migration_keeps_the_definition_digest_and_approval_state(string $slug, string $digest, string $status): void
    {
        $test = (new LabTests)->findBySlug($slug);
        $this->assertSame($digest, $test['digest']);
        $this->assertSame($digest, LabTests::specOf($test)->digest());
        $this->assertSame($status, $test['status']);
    }
}
