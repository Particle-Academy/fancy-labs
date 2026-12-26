<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

final class PythonBehaviourCoverageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/python-behaviour-'.bin2hex(random_bytes(5)));
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_real_file_evidence_credits_exact_executed_candidate(): void
    {
        $sha = str_repeat('a', 40);
        $report = PythonBehaviourFixture::report($this->root, commit: $sha);
        $this->assertSame([['repo' => 'holy-sheet-py', 'name' => 'fancy-holy-sheet', 'ecosystem' => 'pypi', 'version' => '1.2.3', 'reference' => $sha]], UsedPackages::fromPythonReport($report));
    }

    public function test_missing_or_changed_file_hash_cannot_certify(): void
    {
        foreach (['missing', 'changed', 'forged-hash', 'wrong-commit', 'outside', 'no-calls'] as $mode) {
            $report = PythonBehaviourFixture::report($this->root.'/'.$mode, commit: str_repeat('b', 40));
            $row = &$report['behaviour']['distributions'][0];
            $source = $row['files'][0];
            match ($mode) {
                'missing' => File::delete($source),
                'changed' => File::put($source, 'changed'),
                'forged-hash' => $row['source_hashes'][$source] = str_repeat('0', 64),
                'wrong-commit' => $row['commit'] = str_repeat('c', 40),
                'outside' => $row['files'] = [__FILE__],
                'no-calls' => $row['calls'] = 0,
            };
            unset($row);
            $error = null;
            try {
                UsedPackages::fromPythonReport($report);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $error, $mode.' must fail closed.');
        }
    }

    public function test_setup_only_import_is_preserved_but_not_credited(): void
    {
        $import = ['name' => 'fancy-holy-sheet', 'version' => '0.9.1', 'commit' => null, 'files' => ['/fixture/holy_sheet/exceptions.py']];
        $report = ['schema' => 'flabs.python-behaviour.v1', 'distributions' => [$import],
            'measurement' => ['scope' => 'judged-requests', 'complete' => true, 'requests' => 1, 'active' => 0, 'errors' => []],
            'behaviour' => ['distributions' => []]];
        $this->assertSame([], UsedPackages::fromPythonReport($report), 'Exception registration must not credit workbook behavior.');
        $this->assertSame([$import], $report['distributions'], 'Keep the import evidence for diagnosis.');
    }

    public function test_legacy_import_inventory_cannot_satisfy_new_execution_measurement(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Python');
        UsedPackages::fromPythonReport(['distributions' => [['name' => 'fancy-holy-sheet', 'version' => '0.9.1']]]);
    }

    public function test_incomplete_or_tampered_measurement_never_falls_back_to_imports(): void
    {
        foreach ([null, false] as $complete) {
            $error = null;
            try {
                UsedPackages::fromPythonReport(['schema' => 'flabs.python-behaviour.v1', 'measurement' => ['complete' => $complete],
                    'distributions' => [['name' => 'fancy-http-guard', 'version' => '0.1.0']], 'behaviour' => ['distributions' => []]]);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $error, 'Incomplete Python execution was accepted.');
            $this->assertStringContainsString('Python', $error->getMessage());
        }
    }
}
