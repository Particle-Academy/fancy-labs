<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\RunReport;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FlowEvidenceSerializationTest extends TestCase
{
    public function test_native_measurement_stays_available_to_settlement_without_duplicating_the_report_payload(): void
    {
        $this->assertSame(realpath(dirname(__DIR__, 2).'/app/Lab/RunReport.php'), (new ReflectionClass(RunReport::class))->getFileName());
        $test = new LabTest(1, 'test-1', null, 'flow', 'Flow', 'Brief', 'Structure', 'Meaning', null, [], false, [], null, [], str_repeat('a', 64), 'approved');
        $evidence = ['name' => '@particle-academy/fancy-flow', 'measurement' => ['sources' => [['path' => 'native-profile-only', 'functions' => [['count' => 1]]]]]];
        $report = new RunReport($test, 'native', null, Verdict::pass('Graph passed'), Verdict::unknown('Reference'), [], null, 'Transcript', new DateTimeImmutable('2026-12-24T00:00:00Z'), $evidence);

        $this->assertSame($evidence, $report->engineEvidence, 'Settlement retains the measurement through its explicit side channel.');
        $serialized = $report->toArray();
        $this->assertArrayNotHasKey('engine_evidence', $serialized);
        $this->assertStringNotContainsString('native-profile-only', json_encode($serialized, JSON_THROW_ON_ERROR));
        $this->assertSame('pass', $serialized['structural']['outcome']);
    }
}
