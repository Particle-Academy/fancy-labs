<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\PythonCandidate;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\PdfReaderPython\PdfChecks;
use App\Lab\PdfReaderPython\PdfRunner;
use App\Lab\PdfReaderPython\PdfUsage;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

final class PdfReaderPythonTest extends TestCase
{
    use RefreshDatabase;

    public function test_python_pdf_uploads_have_an_installable_zero_paid_candidate_lane(): void
    {
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-fine-print', 'repo' => 'fine-print-py'], (new CandidateInstaller)->resolve('fine-print-py'));
        $tests = new LabTests;
        $test = $tests->findBySlug('pdf-reader-python-v1');
        $this->assertNotNull($test);
        $this->assertSame(['sites', 'pdf-reader-python', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, 'pdf-reader-python-v1'], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains('pdf-reader-python-v1', LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertSame(['fine-print-py'], BenchmarkCandidates::declared('pdf-reader-python'));
        $tests->approveAsAgent($test['id'], 'test', 'Free native Python PDF consumer');
        $plan = (new LabCertification)->plan('fine-print-py');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
    }

    public function test_independent_php_reads_and_fixed_contract_values_pass(): void
    {
        [$capture, $oracle] = self::good();
        $judged = PdfChecks::evaluate($capture, $oracle, 0);
        $this->assertSame([], $judged['failures']);
        $this->assertSame(PdfChecks::STEPS, array_column($judged['steps'], 'call'));
    }

    public function test_the_php_producer_default_includes_the_explicit_source_api(): void
    {
        $this->assertSame('>=0.11 <1.0', config('lab.pdf_reader_python.php_version'));
    }

    public static function obsoletePhpProducers(): array
    {
        return [['v0.10.0'], ['0.10.9'], [null], ['dev-main']];
    }

    #[DataProvider('obsoletePhpProducers')]
    public function test_an_oracle_without_a_verified_source_api_version_refuses(?string $version): void
    {
        [$capture, $oracle] = self::good();
        if ($version === null) {
            unset($oracle['php_package']);
        } else {
            $oracle['php_package']['version'] = $version;
        }
        $this->assertContains('host', array_column(PdfChecks::evaluate($capture, $oracle, 0)['failures'], 'check'));
    }

    public static function sourceAwarePhpProducers(): array
    {
        return [['v0.11.0'], ['0.11.0'], ['v0.12.0']];
    }

    #[DataProvider('sourceAwarePhpProducers')]
    public function test_a_source_aware_php_producer_keeps_the_same_verdict(string $version): void
    {
        [$capture, $oracle] = self::good();
        $oracle['php_package']['version'] = $version;
        $this->assertSame([], PdfChecks::evaluate($capture, $oracle, 0)['failures']);
    }

    public static function defects(): array
    {
        $cases = [
            'lost page' => [['calls', 'plain', 'pages', 1, 'text'], 'lost'],
            'wrong word box' => [['calls', 'plain', 'pages', 0, 'words', 0, 'x0'], 999],
            'unredacted hidden text' => [['calls', 'hidden', 'pages', 0, 'text'], 'Visible text private fixture note'],
            'notice dropped' => [['calls', 'hidden', 'notice'], ''],
            'redaction count dropped' => [['calls', 'hidden', 'redacted', 'count'], 0],
            'encrypted accepted' => [['calls', 'encrypted', 'ok'], true],
            'wrong encrypted refusal' => [['calls', 'encrypted', 'refused', 'reason'], 'not_pdf'],
            'damaged accepted' => [['calls', 'damaged', 'ok'], true],
            'wrong damaged refusal' => [['calls', 'damaged', 'refused', 'reason'], 'encrypted'],
            'bytes read filename' => [['calls', 'literal', 'read', 'ok'], true],
            'bytes unredacted read filename' => [['calls', 'literal', 'unredacted', 'ok'], true],
            'bytes count read filename' => [['calls', 'literal', 'page_count'], ['value' => 2]],
            'bytes opened filename but refused later' => [['opens', 'literal'], ['plain.pdf']],
            'path not read' => [['calls', 'path', 'read', 'ok'], false],
            'path wrong contents' => [['calls', 'path', 'read', 'pages', 0, 'text'], 'other bytes'],
            'path count wrong' => [['calls', 'path', 'page_count'], ['value' => 1]],
            'path never opened' => [['opens', 'path'], []],
            'missing path accepted' => [['calls', 'missing', 'read'], ['ok' => true]],
            'missing count accepted' => [['calls', 'missing', 'page_count'], ['value' => 0]],
            'scheme fetched' => [['opens', 'schemes'], ['https://example.com/fixture.pdf']],
            'scheme path accepted' => [['calls', 'schemes', 'https', 'path', 'read'], ['ok' => true]],
            'scheme legacy accepted' => [['calls', 'schemes', 'file', 'legacy', 'read'], ['ok' => true]],
            'network access' => [['network'], ['blocked attempt']],
            'wrong upload bytes' => [['input_sha256', 'plain'], str_repeat('0', 64)],
            'incomplete process' => [['completed'], false],
            'driver exception' => [['errors'], ['incomplete']],
            'case inventory missing' => [['calls'], []],
        ];
        $steps = ['plain' => 'page-text', 'hidden' => 'redaction', 'encrypted' => 'encrypted', 'damaged' => 'damaged',
            'literal' => 'bytes-mode', 'path' => 'path-mode', 'missing' => 'missing-path', 'schemes' => 'schemes'];
        foreach ($cases as &$case) {
            $path = $case[0];
            $case[] = in_array($path[0], ['calls', 'opens'], true) ? ($steps[$path[1] ?? ''] ?? 'host') : 'host';
            if (($path[1] ?? null) === 'plain' && in_array('words', $path, true)) {
                $case[2] = 'word-boxes';
            }
        }
        unset($case);

        return $cases;
    }

    public function test_every_named_check_has_its_own_negative_control(): void
    {
        $controlled = array_values(array_unique(array_column(self::defects(), 2)));
        $required = PdfChecks::STEPS;
        sort($controlled);
        sort($required);
        $this->assertSame($required, $controlled);
    }

    public static function fixtureHelpers(): array
    {
        return [['PdfBuilder.php'], ['Encryptor.php']];
    }

    #[DataProvider('fixtureHelpers')]
    public function test_changed_php_fixture_helpers_refuse_before_loading_any_package(string $name): void
    {
        $root = storage_path('framework/testing/pdf-fixture-pin-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root.'/fixtures');
        try {
            File::copy(base_path('lanes/pdf-reader-python/produce.php'), $root.'/produce.php');
            foreach (['PdfBuilder.php', 'Encryptor.php'] as $helper) {
                $source = base_path('lanes/pdf-reader-python/fixtures/'.$helper);
                $extension = is_file($source.'.fixture') ? '.fixture' : '';
                File::copy($source.$extension, $root.'/fixtures/'.$helper.$extension);
            }
            $fixture = $root.'/fixtures/'.$name.(is_file($root.'/fixtures/'.$name.'.fixture') ? '.fixture' : '');
            File::append($fixture, "\n// Deliberate fixture change.\n");
            $marker = $root.'/autoload-was-loaded';
            File::put($root.'/autoload.php', '<?php file_put_contents('.var_export($marker, true).', "loaded"); exit(0);');
            File::put($root.'/job.json', json_encode(['autoload' => $root.'/autoload.php', 'directory' => $root], JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, $root.'/produce.php', $root.'/job.json'], base_path(), null, null, 10);
            $process->run();
            $this->assertNotSame(0, $process->getExitCode());
            $this->assertFileDoesNotExist($marker);
            $this->assertStringContainsString('The pinned PHP PDF fixture helper changed: '.$name, $process->getOutput().$process->getErrorOutput());
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_json_integer_and_float_geometry_are_compared_numerically(): void
    {
        [$capture, $oracle] = self::good();
        $capture['calls']['hidden']['pages'][0]['width'] = 612.0;
        $capture['calls']['hidden']['pages'][0]['height'] = 792.0;
        $this->assertSame([], PdfChecks::evaluate($capture, $oracle, 0)['failures']);
    }

    #[DataProvider('defects')]
    public function test_every_required_check_can_fail(array $path, mixed $value, string $check): void
    {
        [$capture, $oracle] = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        unset($at);
        $judged = PdfChecks::evaluate($capture, $oracle, 0);
        $this->assertContains($check, array_column($judged['failures'], 'check'), 'The planted observation must fail its own named check.');
    }

    public function test_a_missing_or_changed_oracle_and_a_crashed_driver_cannot_pass(): void
    {
        [$capture, $oracle] = self::good();
        $this->assertNotEmpty(PdfChecks::evaluate([], $oracle, 0)['failures']);
        $this->assertNotEmpty(PdfChecks::evaluate($capture, [], 0)['failures']);
        $this->assertNotEmpty(PdfChecks::evaluate($capture, $oracle, 7)['failures']);
        $oracle['cases']['plain']['read']['pages'][0]['text'] = 'a different contract';
        $capture['calls']['plain']['pages'][0]['text'] = 'a different contract';
        $this->assertNotEmpty(PdfChecks::evaluate($capture, $oracle, 0)['failures'], 'Matching two wrong implementations cannot replace the fixed plain-text contract.');
    }

    public function test_models_other_runtimes_and_cross_wired_references_are_refused(): void
    {
        $test = ['lab' => 'sites', 'kind' => 'pdf-reader-python'];
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'pdf-reader-python-v1'];
        $this->assertSame([], LaneCatalog::errors($lane, $test));
        foreach ([['model' => 'provider-model'], ['runtime' => 'node'], ['builder' => 'model'], ['reference' => 'other']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($lane, $change), $test));
        }
        $this->assertNotEmpty(LaneCatalog::errors($lane, ['lab' => 'sites', 'kind' => 'features-python']));
    }

    public function test_loaded_only_released_wrong_commit_and_changed_source_never_earn_candidate_credit(): void
    {
        $root = storage_path('framework/testing/pdf-reader-credit-'.bin2hex(random_bytes(5)));
        try {
            $sha = str_repeat('a', 40);
            $report = PythonBehaviourFixture::report($root, 'fancy-fine-print', $sha, 'fine-print-py');
            $this->assertSame([['repo' => 'fine-print-py', 'name' => 'fancy-fine-print', 'ecosystem' => 'pypi', 'version' => '1.2.3', 'reference' => $sha]], UsedPackages::fromPythonReport($report));
            $report['behaviour']['distributions'] = [];
            $this->assertSame([], UsedPackages::fromPythonReport($report));
            $this->assertSame([], PdfUsage::collect(['structural' => ['outcome' => 'fail']]));
            $report = PythonBehaviourFixture::report($root.'/release', 'fancy-fine-print', null, 'fine-print-py');
            $this->assertNull(UsedPackages::fromPythonReport($report)[0]['reference']);
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_existing_receipts_and_disabled_deadlines_refuse_before_processes(): void
    {
        $root = storage_path('framework/testing/pdf-reader-preserve-'.bin2hex(random_bytes(5)));
        mkdir($root, recursive: true);
        file_put_contents($root.'/sentinel', 'original');
        try {
            try {
                (new PdfRunner)->execute('not-started', $root);
                $this->fail('An existing directory must be preserved.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('preserved', $error->getMessage());
            }
            $this->assertSame('original', file_get_contents($root.'/sentinel'));
            config(['lab.pdf_reader_python.timeout' => 0]);
            try {
                (new PdfRunner)->execute('not-started', $root.'-fresh');
                $this->fail('A disabled deadline must refuse.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('deadline', $error->getMessage());
            }
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public static function provenanceDefects(): array
    {
        return array_map(static fn (string $case): array => [$case], ['wrong-commit', 'release', 'loaded-only', 'changed-bytes', 'outside-environment']);
    }

    #[DataProvider('provenanceDefects')]
    public function test_selected_candidate_proof_refuses_substitutions(string $case): void
    {
        [$candidate, $report, $path] = $this->measurement();
        if ($case === 'changed-bytes') {
            File::append($report['distributions'][0]['files'][0], "# changed\n");
        } elseif ($case === 'outside-environment') {
            $report['environment'] = dirname($path);
        } elseif ($case === 'loaded-only') {
            $report['behaviour']['distributions'] = [];
        } else {
            foreach (['installed', 'distributions'] as $key) {
                $report[$key][0]['commit'] = $case === 'release' ? null : str_repeat('b', 40);
            }
            $report['behaviour']['distributions'][0]['commit'] = $case === 'release' ? null : str_repeat('b', 40);
        }
        File::put($path, json_encode($report, JSON_THROW_ON_ERROR));
        $this->expectException(\RuntimeException::class);
        $candidate->python();
        $candidate->proven([$path]);
    }

    public function test_a_passing_label_cannot_hide_a_failed_original_receipt(): void
    {
        [$candidate, $report, $path] = $this->measurement();
        [$capture, $oracle] = self::good();
        $directory = dirname($path).'/run';
        File::ensureDirectoryExists($directory.'/inputs');
        foreach (['plain', 'hidden', 'encrypted', 'damaged'] as $case) {
            $bytes = 'unit fixture '.$case;
            File::put($directory.'/inputs/'.$case.'.pdf', $bytes);
            $oracle['cases'][$case]['sha256'] = $capture['input_sha256'][$case] = hash('sha256', $bytes);
        }
        File::put($directory.'/pdf-reader-oracle.json', json_encode($oracle, JSON_THROW_ON_ERROR));
        File::put($directory.'/pdf-reader-result.json', json_encode($capture, JSON_THROW_ON_ERROR));
        File::put($directory.'/pdf-reader-execution.json', json_encode($report, JSON_THROW_ON_ERROR));
        $summary = ['run_dir' => $directory, 'driver_exit' => 0, 'structural' => ['outcome' => 'pass']];
        $this->assertSame([$candidate->proven([$path])[0]], PdfUsage::collect($summary));
        $this->assertSame([], PdfUsage::collect(array_replace($summary, ['structural' => ['outcome' => 'fail']])));
        $capture['calls']['plain']['pageCount'] = 1;
        File::put($directory.'/pdf-reader-result.json', json_encode($capture, JSON_THROW_ON_ERROR));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no complete successful consumer execution');
        PdfUsage::collect($summary);
    }

    private function measurement(): array
    {
        $root = storage_path('framework/testing/pdf-reader-proof-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root);
        $this->beforeApplicationDestroyed(static fn () => (new SafePaths(dirname($root)))->delete($root));
        config(['lab.pdf_reader_python.root' => $root, 'lab.certify.candidates' => $root.'/lab-candidates.json']);
        $candidates = (new SidecarCandidates)->root('fine-print-py');
        $report = PythonBehaviourFixture::report($candidates.'/install-one/venv', 'fancy-fine-print', str_repeat('a', 40), 'fine-print-py');
        $binary = $candidates.'/install-one/venv/'.(PHP_OS_FAMILY === 'Windows' ? 'Scripts/python.exe' : 'bin/python');
        File::ensureDirectoryExists(dirname($binary));
        File::put($binary, 'unit-only placeholder; never executed');
        $entry = ['ecosystem' => 'pypi', 'name' => 'fancy-fine-print', 'kind' => 'isolated-python', 'path' => $candidates.'/install-one',
            'version' => '1.2.3', 'commit' => str_repeat('a', 40)];
        $entry['artifact'] = (new FixtureCandidateHistory($candidates))->snapshot($entry);
        File::put((string) config('lab.certify.candidates'), json_encode(['fine-print-py' => $entry], JSON_THROW_ON_ERROR));
        $path = $root.'/measurement.json';
        File::put($path, json_encode($report, JSON_THROW_ON_ERROR));

        return [PythonCandidate::selected('fine-print-py', 'fancy-fine-print'), $report, $path];
    }

    public static function good(): array
    {
        $plain = ['ok' => true, 'pageCount' => 2, 'redacted' => ['count' => 0], 'notice' => 'No redaction.', 'pages' => []];
        foreach (['Page one total 27', 'Page two total 42'] as $i => $text) {
            $words = [];
            foreach (explode(' ', $text) as $j => $word) {
                $words[] = ['text' => $word, 'x0' => 72 + $j * 30, 'x1' => 96 + $j * 30, 'top' => 72, 'bottom' => 84];
            }
            $plain['pages'][] = ['page' => $i + 1, 'width' => 612, 'height' => 792, 'text' => $text, 'words' => $words];
        }
        $hidden = ['ok' => true, 'pageCount' => 1, 'pages' => [['page' => 1, 'width' => 612, 'height' => 792, 'text' => "Visible text\n[fine-print: removed hidden text]", 'words' => []]],
            'notice' => 'One hidden item was removed.', 'redacted' => ['count' => 1, 'byRule' => ['hidden-text' => 1]]];
        $refusal = static fn (string $reason): array => ['ok' => false, 'refused' => ['reason' => $reason, 'message' => 'Document refused.']];
        $literal = ['read' => $refusal('not_pdf'), 'unredacted' => $refusal('not_pdf'), 'page_count' => ['error' => 'RefusedException', 'reason' => 'not_pdf']];
        $missing = array_fill_keys(['read', 'unredacted', 'page_count'], ['error' => 'RuntimeError', 'message' => 'The source path is not a readable local file.']);
        $schemes = array_fill_keys(['https', 'file'], ['bytes' => $literal, 'path' => $missing, 'legacy' => $literal]);
        $calls = ['plain' => $plain, 'hidden' => $hidden, 'encrypted' => $refusal('encrypted'), 'damaged' => $refusal('corrupt'),
            'literal' => $literal, 'path' => ['read' => $plain, 'unredacted' => $plain, 'page_count' => ['value' => 2]], 'missing' => $missing, 'schemes' => $schemes];
        $hashes = array_fill_keys(['plain', 'hidden', 'encrypted', 'damaged'], str_repeat('a', 64));
        $cases = [];
        foreach ($hashes as $name => $sha) {
            $cases[$name] = ['sha256' => $sha, 'read' => $calls[$name]];
        }

        return [['schema' => 'flabs.pdf-reader-python.v1', 'completed' => true, 'errors' => [], 'calls' => $calls, 'input_sha256' => $hashes,
            'opens' => array_replace(array_fill_keys(array_keys($calls), []), ['path' => ['plain.pdf', 'plain.pdf', 'plain.pdf']]), 'network' => []],
            ['schema' => 'flabs.pdf-reader-oracle.v1', 'php_package' => ['version' => 'v0.11.0'], 'cases' => $cases, 'hidden_original' => 'Visible text private fixture note']];
    }
}
