<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Advisor\AdvisorChecks;
use App\Lab\Advisor\AdvisorHost;
use App\Lab\Advisor\AdvisorPlan;
use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Advisor\AdvisorRunner;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Synthetic trusted-host boundary fixtures, never an official candidate run. */
final class AdvisorLateCreditTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private bool $retainTransportFixture = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/advisor-late-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        $root = realpath($this->root);
        self::assertIsString($root);
        self::assertStringStartsWith(realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR, $root);
        self::assertFalse(is_link($root));
        if ($this->retainTransportFixture) {
            fwrite(STDERR, 'Retained synthetic transport fixture: '.$root.PHP_EOL);
        } else {
            File::deleteDirectory($root);
        }
        parent::tearDown();
    }

    public function test_missing_late_mlm_withholds_only_mlm_and_keeps_other_measured_packages(): void
    {
        [$host, $proof, $used] = $this->fixture();
        unset($proof['particle-academy/fancy-mlm']);
        try {
            $credit = AdvisorProvenance::assertReceipt($host, $proof, $used);
        } catch (RuntimeException $error) {
            self::fail('Missing late MLM must not discard the early credits: '.$error->getMessage());
        }
        self::assertSame([$used[0], $used[2]], $credit['used']);
        self::assertSame(['fancy-mlm-php'], array_keys($credit['withheld']));
        self::assertStringContainsString('late', $credit['withheld']['fancy-mlm-php']);
    }

    public function test_exact_late_http_proof_credits_the_selected_commit_without_inventing_usage(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        unset($proof['particle-academy/fancy-mlm']);
        try {
            $credit = AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
        } catch (RuntimeException $error) {
            self::fail('Exact measured late MLM must be credited: '.$error->getMessage());
        }
        self::assertSame($used, $credit['used']);
        self::assertSame([], $credit['withheld']);
        $credit = AdvisorProvenance::assertReceipt($host, $proof, [$used[0], $used[2]], [$late]);
        self::assertSame([$used[0], $used[2]], $credit['used']);
        self::assertArrayHasKey('fancy-mlm-php', $credit['withheld']);
    }

    #[DataProvider('unsuccessfulLateStatuses')]
    public function test_an_unsuccessful_http_response_cannot_earn_late_credit(int $status): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['request']['status'] = $status;
        unset($proof['particle-academy/fancy-mlm']);
        $credit = AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
        self::assertSame([$used[0], $used[2]], $credit['used']);
        self::assertSame(['fancy-mlm-php'], array_keys($credit['withheld']));
    }

    public static function unsuccessfulLateStatuses(): array
    {
        return ['server failure' => [500], 'authentication refusal' => [403], 'bad request' => [400], 'interim only' => [199],
            'redirect boundary' => [300], 'login redirect' => [302], 'redirect ceiling' => [399]];
    }

    #[DataProvider('successfulLateStatuses')]
    public function test_a_successful_http_response_preserves_exact_late_credit(int $status): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['request']['status'] = $status;
        unset($proof['particle-academy/fancy-mlm']);
        $credit = AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
        self::assertSame($used, $credit['used']);
        self::assertSame([], $credit['withheld']);
    }

    public static function successfulLateStatuses(): array
    {
        return ['ok' => [200], 'no content' => [204], 'partial content' => [206], 'last successful status' => [299]];
    }

    #[DataProvider('labOwnedPaths')]
    public function test_lab_owned_http_receipts_cannot_earn_package_credit(string $path): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['request']['path'] = $path;
        $credit = AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
        self::assertSame([$used[0], $used[2]], $credit['used']);
        self::assertArrayHasKey('fancy-mlm-php', $credit['withheld']);
    }

    public static function labOwnedPaths(): array
    {
        return ['instrument root' => ['/__advisor_lab'], 'session' => ['/__advisor_lab/session'],
            'evidence' => ['/__advisor_lab/evidence/fixture'], 'preparation' => ['/__advisor_lab/prepare/daily']];
    }

    public function test_a_similarly_named_consumer_route_still_earns_partial_content_credit(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['request'] = ['method' => 'GET', 'path' => '/__advisor_lab-notes', 'status' => 206];
        self::assertSame($used, AdvisorProvenance::assertReceipt($host, $proof, $used, [$late])['used']);
    }

    public function test_an_early_mlm_observation_without_a_successful_http_receipt_cannot_earn_credit(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $credit = AdvisorProvenance::assertReceipt($host, $proof, $used);
        self::assertSame([$used[0], $used[2]], $credit['used']);
        self::assertSame(['fancy-mlm-php'], array_keys($credit['withheld']));
    }

    public function test_early_mlm_observation_cannot_bypass_a_login_redirect_but_valid_http_proof_still_counts(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['request']['status'] = 302;
        self::assertSame([$used[0], $used[2]], AdvisorProvenance::assertReceipt($host, $proof, $used, [$late])['used']);
        $late['request']['status'] = 200;
        self::assertSame($used, AdvisorProvenance::assertReceipt($host, $proof, $used, [$late])['used']);
        $proof['particle-academy/fancy-mlm']['commit'] = str_repeat('f', 40);
        $this->expectException(RuntimeException::class);
        AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
    }

    #[DataProvider('badLateReceipts')]
    public function test_invalid_late_metadata_refuses_without_a_warning_or_accidental_credit(array $changes): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = array_replace_recursive($this->late($proof['particle-academy/fancy-mlm']), $changes);
        unset($proof['particle-academy/fancy-mlm']);
        $caught = null;
        try {
            AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
        } catch (\Throwable $error) {
            $caught = $error;
        }
        self::assertInstanceOf(RuntimeException::class, $caught);
    }

    public static function badLateReceipts(): array
    {
        return [
            'unknown schema' => [['schema' => 'unknown']],
            'wrong phase' => [['phase' => 'before-http']],
            'recorded error' => [['error' => 'The observation failed.']],
            'null error field' => [['error' => null]],
            'non-text error field' => [['error' => ['invalid' => true]]],
            'wrong deferred commit' => [['deferred' => ['particle-academy/fancy-mlm' => str_repeat('f', 40)]]],
            'unknown deferred package' => [['deferred' => ['unreviewed/package' => str_repeat('f', 40)]]],
            'non-numeric status' => [['request' => ['status' => '200']]],
        ];
    }

    public function test_late_mlm_does_not_excuse_missing_early_chat_proof(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        unset($proof['particle-academy/fancy-chat-php']);
        $this->expectExceptionMessage('Missing measured advisor candidate receipt for particle-academy/fancy-chat-php');
        AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
    }

    public function test_a_wrong_late_commit_is_a_mismatch_even_if_an_earlier_proof_was_good(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['proof']['particle-academy/fancy-mlm']['commit'] = str_repeat('f', 40);
        $this->expectExceptionMessage('mismatch');
        AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
    }

    public function test_changed_late_file_hash_is_a_mismatch(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['proof']['particle-academy/fancy-mlm']['files']['src/Subject.php'] = str_repeat('0', 64);
        unset($proof['particle-academy/fancy-mlm']);
        $this->expectExceptionMessage('bytes');
        AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
    }

    public function test_changed_installed_late_bytes_refuse_before_credit_is_returned(): void
    {
        [$host, $proof, $used] = $this->fixture();
        File::append($host.'/vendor/particle-academy/fancy-mlm/src/Subject.php', ' /* changed */');
        $this->expectExceptionMessage('installed code bytes');
        AdvisorProvenance::assertReceipt($host, $proof, $used, [$this->late($proof['particle-academy/fancy-mlm'])]);
    }

    public function test_wrong_measured_mlm_commit_is_not_relabelled_as_missing(): void
    {
        [$host, $proof, $used] = $this->fixture();
        unset($proof['particle-academy/fancy-mlm']);
        $used[1]['reference'] = str_repeat('f', 40);
        $this->expectExceptionMessage('mismatch');
        AdvisorProvenance::assertReceipt($host, $proof, $used);
    }

    public function test_bad_early_mlm_bytes_are_a_mismatch_even_when_the_usage_tuple_is_missing(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $proof['particle-academy/fancy-mlm']['files']['src/Subject.php'] = str_repeat('0', 64);
        $this->expectExceptionMessage('bytes');
        AdvisorProvenance::assertReceipt($host, $proof, [$used[0], $used[2]]);
    }

    public function test_non_http_proof_cannot_earn_late_credit(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['phase'] = 'cli-bootstrap';
        unset($proof['particle-academy/fancy-mlm']);
        $this->expectExceptionMessage('HTTP');
        AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
    }

    public function test_malformed_late_file_evidence_is_not_a_missing_proof(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['proof']['particle-academy/fancy-mlm']['files'] = 'not a file map';
        $this->expectExceptionMessage('bytes');
        AdvisorProvenance::assertReceipt($host, $proof, $used, [$late]);
    }

    public function test_late_collection_never_autoloads_missing_code_or_requires_unrelated_early_code(): void
    {
        [$host] = $this->fixture();
        $program = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'$before=get_declared_classes();$seen=\\App\\Lab\\Advisor\\AdvisorProvenance::afterHttp('.var_export($host, true).');'
            .'$added=array_values(array_filter(array_diff(get_declared_classes(),$before),fn($c)=>str_starts_with($c,"UnitBoundary")));'
            .'echo json_encode(["seen"=>$seen,"package_classes_added"=>$added],JSON_THROW_ON_ERROR);';
        $process = new Process([PHP_BINARY, '-r', $program], $host, AdvisorHost::environment($host, false), timeout: 30);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $result['seen']['proof']);
        self::assertSame([], $result['package_classes_added']);
        self::assertSame(['particle-academy/fancy-mlm'], array_keys($result['seen']['deferred']));
    }

    public function test_late_collection_excludes_provider_code_and_measures_an_already_loaded_non_provider(): void
    {
        [$host] = $this->fixture();
        $package = $host.'/vendor/particle-academy/fancy-mlm';
        $program = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'require '.var_export($package.'/src/Provider.php', true).';'
            .'$provider=\\App\\Lab\\Advisor\\AdvisorProvenance::afterHttp('.var_export($host, true).');'
            .'require '.var_export($package.'/src/Subject.php', true).';'
            .'$behaviour=\\App\\Lab\\Advisor\\AdvisorProvenance::afterHttp('.var_export($host, true).');'
            .'echo json_encode(["provider"=>$provider,"behaviour"=>$behaviour],JSON_THROW_ON_ERROR);';
        $process = new Process([PHP_BINARY, '-r', $program], $host, AdvisorHost::environment($host, false), timeout: 30);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $result['provider']['proof']);
        self::assertSame([], $result['behaviour']['deferred']);
        self::assertSame(['src/Subject.php'], array_keys($result['behaviour']['proof']['particle-academy/fancy-mlm']['files']));
    }

    public function test_settlement_does_not_recreate_withheld_mlm_from_the_broader_class_inventory(): void
    {
        [$host, $proof, $used] = $this->fixture();
        unset($proof['particle-academy/fancy-mlm']);
        [$laneId, $test] = $this->lane();
        $report = new KitSiteReport($test, Verdict::pass('Synthetic unit provenance fixture; no paid call.'),
            ['project_dir' => $host, 'loaded' => ['particle-academy/fancy-chat-php', 'particle-academy/fancy-mlm'],
                'used_packages' => [$used[0]], 'candidate_provenance' => $proof, 'candidate_provenance_shutdown' => [],
                'candidate_withheld' => ['fancy-mlm-php' => 'Missing late proof.']],
            ['instrument' => AdvisorPlan::KIND], AdvisorPlan::KIND);
        $this->mock(AdvisorRunner::class, static fn ($mock) => $mock->shouldReceive('run')->once()->andReturn($report));
        (new RunLaneJob($laneId))->handle();
        $lane = DB::table('lab_lanes')->find($laneId);
        self::assertSame('clean', $lane->status, (string) $lane->error);
        $persisted = json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['fancy-chat-php'], array_column($persisted, 'repo'));
        self::assertSame($used[0]['reference'], $persisted[0]['reference']);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_settlement_revalidates_late_mismatch_instead_of_trusting_a_claimed_clean_report(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['proof']['particle-academy/fancy-mlm']['commit'] = str_repeat('f', 40);
        [$laneId, $test] = $this->lane();
        $report = new KitSiteReport($test, Verdict::pass('Synthetic claimed-clean unit fixture; no paid call.'),
            ['project_dir' => $host, 'loaded' => ['particle-academy/fancy-chat-php', 'particle-academy/fancy-mlm'],
                'used_packages' => $used, 'candidate_provenance' => $proof, 'candidate_provenance_shutdown' => [$late]],
            ['instrument' => AdvisorPlan::KIND], AdvisorPlan::KIND);
        $this->mock(AdvisorRunner::class, static fn ($mock) => $mock->shouldReceive('run')->once()->andReturn($report));
        (new RunLaneJob($laneId))->handle();
        $lane = DB::table('lab_lanes')->find($laneId);
        self::assertSame('failed', $lane->status);
        self::assertStringContainsString('mismatch', (string) $lane->error);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_settlement_keeps_an_original_failure_when_provenance_also_fails(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        $late['proof']['particle-academy/fancy-mlm']['commit'] = str_repeat('f', 40);
        [$laneId, $test] = $this->lane();
        $originalError = 'The broker could not bind its loopback port.';
        DB::table('lab_lanes')->where('id', $laneId)->update(['error' => $originalError]);
        $report = new KitSiteReport($test, Verdict::fail('Original HTTP contract failure.', ['The reply was incomplete.']),
            ['project_dir' => $host, 'loaded' => ['particle-academy/fancy-chat-php', 'particle-academy/fancy-mlm'],
                'used_packages' => $used, 'candidate_provenance' => $proof, 'candidate_provenance_shutdown' => [$late]],
            ['instrument' => AdvisorPlan::KIND], AdvisorPlan::KIND);
        $this->mock(AdvisorRunner::class, static fn ($mock) => $mock->shouldReceive('run')->once()->andReturn($report));
        (new RunLaneJob($laneId))->handle();
        $lane = DB::table('lab_lanes')->find($laneId);
        self::assertSame('failed', $lane->status);
        self::assertSame('Original HTTP contract failure.', $lane->structural_reasoning);
        self::assertSame($originalError, $lane->error);
        $summary = json_decode($lane->report, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['The reply was incomplete.'], $summary['structural']['evidence']);
        self::assertStringContainsString('mismatch', $summary['candidate_provenance_error']);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_original_advisor_infrastructure_failure_stays_primary_when_no_error_was_persisted(): void
    {
        [$host] = $this->fixture();
        [$laneId, $test] = $this->lane();
        $report = new KitSiteReport($test, Verdict::fail('Advisor infrastructure failed.', ['Cannot allocate budget broker port.']),
            ['project_dir' => $host, 'loaded' => [], 'candidate_provenance' => [], 'candidate_provenance_shutdown' => []],
            ['instrument' => AdvisorPlan::KIND], AdvisorPlan::KIND);
        $this->mock(AdvisorRunner::class, static fn ($mock) => $mock->shouldReceive('run')->once()->andReturn($report));
        (new RunLaneJob($laneId))->handle();
        $lane = DB::table('lab_lanes')->find($laneId);
        self::assertSame('failed', $lane->status);
        self::assertStringContainsString('Cannot allocate budget broker port.', $lane->error);
        $summary = json_decode($lane->report, true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty($summary['candidate_provenance_error']);
        self::assertNotSame($summary['candidate_provenance_error'], $lane->error);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_runner_keeps_early_credit_and_records_the_missing_late_reason(): void
    {
        [$host, $proof] = $this->fixture();
        unset($proof['particle-academy/fancy-mlm']);
        $report = $this->runnerReport($host, $proof, []);
        self::assertArrayHasKey('used_packages', $report->detail, $report->structural->reasoning);
        self::assertSame(['fancy-chat-php'], array_column($report->detail['used_packages'], 'repo'));
        self::assertSame(['fancy-mlm-php'], array_keys($report->detail['candidate_withheld']));
        self::assertSame([], $report->detail['candidate_provenance_shutdown']);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_a_torn_late_row_still_leaves_a_complete_driver_result(): void
    {
        [$host] = $this->fixture();
        $driver = $this->stoppedDriver($host, '{"partial":');
        self::assertFileExists($driver['dir'].'/seed-stop-reached');
        self::assertFileExists($driver['dir'].'/advisor-result.json');
        $result = json_decode(File::get($driver['dir'].'/advisor-result.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('offline', $result['mode']);
        self::assertSame([], $result['candidate_provenance_shutdown']);
        self::assertStringContainsString('Advisor late evidence', implode(' ', $result['errors']));
        self::assertSame(0, $result['paid_calls'] ?? 0);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_a_torn_early_journal_leaves_a_complete_result_and_clears_all_partial_early_proof(): void
    {
        [$host, $proof] = $this->fixture();
        $early = json_encode(['proof' => $proof], JSON_THROW_ON_ERROR)."\n".'{"unfinished":';
        $driver = $this->stoppedDriver($host, '', $early);
        self::assertFileExists($driver['dir'].'/advisor-result.json', 'A torn early journal must not interrupt final result persistence.');
        $result = json_decode(File::get($driver['dir'].'/advisor-result.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $result['candidate_provenance_calls']);
        self::assertSame([], $result['candidate_provenance']);
        self::assertStringContainsString('Advisor call evidence could not be read', implode(' ', $result['errors']));
        self::assertSame(0, $result['paid_calls'] ?? 0);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_a_complete_early_journal_is_retained_exactly_without_claiming_an_offline_paid_credit(): void
    {
        [$host, $proof] = $this->fixture();
        $row = ['proof' => $proof];
        $driver = $this->stoppedDriver($host, '', json_encode($row, JSON_THROW_ON_ERROR)."\n");
        $result = json_decode(File::get($driver['dir'].'/advisor-result.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$row], $result['candidate_provenance_calls']);
        self::assertSame($proof, $result['candidate_provenance']);
        self::assertStringNotContainsString('Advisor call evidence could not be read', implode(' ', $result['errors']));
        self::assertSame(0, $result['paid_calls'] ?? 0);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_a_valid_early_row_followed_by_a_row_without_proof_clears_both_partial_collections(): void
    {
        [$host, $proof] = $this->fixture();
        $early = json_encode(['proof' => $proof], JSON_THROW_ON_ERROR)."\n".json_encode(['call' => 'missing-proof'], JSON_THROW_ON_ERROR)."\n";
        $driver = $this->stoppedDriver($host, '', $early);
        $result = json_decode(File::get($driver['dir'].'/advisor-result.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $result['candidate_provenance_calls']);
        self::assertSame([], $result['candidate_provenance']);
        self::assertStringContainsString('Advisor call evidence could not be read', implode(' ', $result['errors']));
        self::assertSame(0, $result['paid_calls'] ?? 0);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_real_redirect_error_and_partial_content_statuses_are_recorded_by_the_router(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $raw = $this->routerRows($host, [302, 500, 206]);
        $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", $raw), static fn (string $line): bool => $line !== '')));
        self::assertSame([200, 302, 500, 206], array_column(array_column($rows, 'request'), 'status'));
        self::assertSame(['/__fixture_ready', '/consumer/302', '/consumer/500', '/consumer/206'], array_column(array_column($rows, 'request'), 'path'));
        self::assertArrayHasKey('particle-academy/fancy-mlm', $rows[1]['proof']);
        self::assertArrayHasKey('particle-academy/fancy-mlm', $rows[2]['proof']);
        unset($proof['particle-academy/fancy-mlm']);
        self::assertSame([$used[0], $used[2]], AdvisorProvenance::assertReceipt($host, $proof, $used, array_slice($rows, 0, 3))['used']);
        self::assertSame($used, AdvisorProvenance::assertReceipt($host, $proof, $used, $rows)['used']);
    }

    public function test_real_router_shutdown_rows_are_read_by_the_actual_driver(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->routerRows($host);
        $driver = $this->stoppedDriver($host, $late);
        self::assertFileExists($driver['dir'].'/advisor-result.json');
        $result = json_decode(File::get($driver['dir'].'/advisor-result.json'), true, flags: JSON_THROW_ON_ERROR);
        $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", $late), static fn (string $line): bool => $line !== '')));
        self::assertSame($rows, $result['candidate_provenance_shutdown']);
        self::assertCount(2, $rows, 'Application readiness must complete before the consumer request.');
        self::assertSame('/__fixture_ready', $rows[0]['request']['path']);
        self::assertSame([], $rows[0]['proof'], 'Readiness must not manufacture candidate execution.');
        self::assertSame('http-kernel-terminated', $rows[1]['phase']);
        self::assertSame('/consumer', $rows[1]['request']['path']);
        self::assertSame(200, $rows[1]['request']['status']);
        unset($proof['particle-academy/fancy-mlm']);
        $credit = AdvisorProvenance::assertReceipt($host, $proof, $used, $rows);
        self::assertSame($used, $credit['used']);
        self::assertSame([], $credit['withheld']);
        self::assertSame(0, $result['paid_calls'] ?? 0);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_the_artifact_endpoint_preserves_candidate_withholding_and_its_reason(): void
    {
        [$laneId] = $this->lane();
        config(['lab.kit_site.root' => $this->root.'/runs']);
        $withheld = ['fancy-mlm-php' => 'No real late HTTP proof for the selected commit.'];
        DB::table('lab_lanes')->where('id', $laneId)->update(['status' => 'failed', 'used' => '[]',
            'report' => json_encode(['kind' => 'advisor', 'candidate_withheld' => $withheld,
                'candidate_provenance_error' => 'An additional provenance failure was recorded.'])]);
        $this->getJson('/lab/lanes/'.$laneId.'/artifacts')->assertOk()
            ->assertJsonPath('kind', 'advisor')
            ->assertJsonPath('candidate_withheld', $withheld)
            ->assertJsonPath('candidate_provenance_error', 'An additional provenance failure was recorded.');
    }

    public function test_the_artifact_endpoint_normalizes_a_legacy_used_error_and_retains_its_message(): void
    {
        [$laneId] = $this->lane();
        config(['lab.kit_site.root' => $this->root.'/runs']);
        $reason = 'The broker could not produce a measured candidate receipt.';
        DB::table('lab_lanes')->where('id', $laneId)->update(['status' => 'failed', 'used' => json_encode(['error' => $reason]),
            'report' => json_encode(['kind' => 'advisor'])]);
        $this->getJson('/lab/lanes/'.$laneId.'/artifacts')->assertOk()
            ->assertJsonPath('used', null)
            ->assertJsonPath('candidate_provenance_error', $reason);
        self::assertSame(['error' => $reason], json_decode(DB::table('lab_lanes')->where('id', $laneId)->value('used'), true));
    }

    public function test_advisor_checks_have_the_stable_row_contract_the_run_page_reads(): void
    {
        $judged = AdvisorChecks::evaluate([]);
        self::assertNotSame([], $judged['steps']);
        foreach ($judged['steps'] as $index => $step) {
            self::assertSame($index, $step['index'] ?? null);
            self::assertSame($step['id'], $step['call'] ?? null);
            self::assertSame('lab', $step['by'] ?? null);
            self::assertIsArray($step['problems'] ?? null);
        }
    }

    public function test_runner_preserves_exact_late_proof_and_measured_credit(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        unset($proof['particle-academy/fancy-mlm']);
        $report = $this->runnerReport($host, $proof, [$late]);
        self::assertArrayHasKey('used_packages', $report->detail, $report->structural->reasoning);
        self::assertArrayHasKey('candidate_withheld', $report->detail);
        self::assertSame([$used[0]['reference'], $used[1]['reference']], array_column($report->detail['used_packages'], 'reference'));
        self::assertSame([], $report->detail['candidate_withheld']);
        self::assertSame([$late], $report->detail['candidate_provenance_shutdown']);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_settlement_persists_the_exact_commit_when_late_http_proof_is_present(): void
    {
        [$host, $proof, $used] = $this->fixture();
        $late = $this->late($proof['particle-academy/fancy-mlm']);
        unset($proof['particle-academy/fancy-mlm']);
        [$laneId, $test] = $this->lane();
        $report = new KitSiteReport($test, Verdict::pass('Synthetic unit capture, no provider call.'),
            ['project_dir' => $host, 'loaded' => ['particle-academy/fancy-chat-php', 'particle-academy/fancy-mlm'],
                'candidate_provenance' => $proof, 'candidate_provenance_shutdown' => [$late]],
            ['instrument' => AdvisorPlan::KIND], AdvisorPlan::KIND);
        $this->mock(AdvisorRunner::class, static fn ($mock) => $mock->shouldReceive('run')->once()->andReturn($report));
        (new RunLaneJob($laneId))->handle();
        $lane = DB::table('lab_lanes')->find($laneId);
        self::assertSame('clean', $lane->status, (string) $lane->error);
        $persisted = json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['fancy-chat-php', 'fancy-mlm-php'], array_column($persisted, 'repo'));
        self::assertSame($used[1]['reference'], $persisted[1]['reference']);
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_runner_preserves_native_seed_failure_before_missing_early_provenance(): void
    {
        [$lane, $report, $captured] = $this->nativeRunnerFailure('seed');
        $this->assertNativeFailureEvidence($lane, $report, $captured, 'Isolated showcase migrations/seed failed');
        self::assertStringContainsString('Missing measured advisor candidate receipt', $report['candidate_provenance_error']);
    }

    public function test_runner_preserves_native_timeout_before_a_bad_late_observation(): void
    {
        [$lane, $report, $captured] = $this->nativeRunnerFailure('timeout');
        $this->assertNativeFailureEvidence($lane, $report, $captured, 'exceeded the timeout');
        self::assertStringContainsString('fixture late observation failed', $report['candidate_provenance_error']);
        self::assertSame('fixture late observation failed', $report['capture']['candidate_provenance_shutdown'][0]['error']);
    }

    #[DataProvider('runnerEarlyJournalFailures')]
    public function test_runner_preserves_a_failed_native_early_journal_without_partial_credit(string $kind): void
    {
        [$lane, $report, $captured] = $this->nativeRunnerFailure($kind);
        $this->assertNativeFailureEvidence($lane, $report, $captured, 'Isolated showcase migrations/seed failed');
        self::assertStringContainsString('Advisor call evidence could not be read', implode(' ', $report['capture']['errors']));
        self::assertSame([], $report['capture']['candidate_provenance_calls']);
        self::assertSame([], $report['capture']['candidate_provenance']);
        self::assertStringContainsString('Missing measured advisor candidate receipt', $report['candidate_provenance_error']);
    }

    public static function runnerEarlyJournalFailures(): array
    {
        return ['torn JSON' => ['torn-json'], 'valid JSON missing its proof' => ['missing-proof']];
    }

    private function assertNativeFailureEvidence(object $lane, array $report, array $captured, string $primary): void
    {
        self::assertSame('failed', $lane->status);
        self::assertStringContainsString($primary, $lane->error, 'The native driver failure must remain the primary lane error.');
        self::assertSame('Advisor driver failed.', $report['structural']['reasoning']);
        self::assertStringContainsString($primary, $report['structural']['evidence'][0]);
        self::assertStringStartsWith('Advisor provenance/measurement failed:', end($report['structural']['evidence']));
        self::assertSame($captured, $report['capture'] ?? null);
        self::assertSame(0.125, $report['cost_usd'] ?? null, 'Preserve the synthetic reported counter, not actual spend.');
        self::assertSame(1, $report['paid_calls'] ?? null, 'The counter is synthetic; this fixture makes no provider calls.');
        self::assertNotEmpty($report['steps']);
        self::assertNotEmpty($report['failures']);
        self::assertArrayHasKey('error', json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(0, DB::table('spend_ledger')->count());
    }

    /** Real runner, driver and settlement. Only the host and offline seed are fixtures. */
    private function nativeRunnerFailure(string $kind): array
    {
        [$host, $proof] = $this->fixture();
        config(['advisor_lab.paid_approval' => 'q_unit_no_provider', 'advisor_lab.approval_root' => $this->root.'/grants',
            'lab.certify.candidates' => $this->root.'/not-selected.json', 'lab.kit_site.root' => $this->root.'/runs']);
        File::put($this->root.'/not-selected.json', '{}');
        File::put($host.'/artisan', '<?php // The native seed fixture stops before application boot.');
        $early = null;
        if (in_array($kind, ['torn-json', 'missing-proof'], true)) {
            $early = json_encode(['proof' => $proof], JSON_THROW_ON_ERROR)."\n"
                .($kind === 'torn-json' ? '{"unfinished":' : json_encode(['call' => 'no-proof'], JSON_THROW_ON_ERROR)."\n");
        }
        $late = $kind === 'timeout' ? json_encode($this->late($proof['particle-academy/fancy-mlm'])
            + ['error' => 'fixture late observation failed'], JSON_THROW_ON_ERROR)."\n" : '';
        $seed = '<?php $dir=getenv("ADVISOR_LAB_RUN_DIR");'
            .'file_put_contents($dir."/fixture-seed-reached","Native fixture before any provider call.");'
            .'file_put_contents($dir."/candidate-provenance-shutdown.jsonl",'.var_export($late, true).');';
        if ($early !== null) {
            $seed .= 'file_put_contents($dir."/candidate-provenance.jsonl",'.var_export($early, true).');';
        }
        $seed .= $kind === 'timeout' ? 'usleep(4000000);exit(23);' : 'exit(23);';
        File::put($host.'/vendor/autoload.php', $seed);
        [$laneId] = $this->lane();
        $provider = \Mockery::mock(AdvisorHost::class);
        $provider->shouldReceive('ensure')->once()->andReturn(['dir' => $host, 'commit' => str_repeat('e', 40)]);
        $runner = new class($provider, $kind) extends AdvisorRunner
        {
            public array $captured = [];

            public ?KitSiteReport $reported = null;

            public function __construct(AdvisorHost $host, private string $kind)
            {
                parent::__construct($host);
            }

            public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
            {
                return $this->reported = parent::run($laneId, $test, $log);
            }

            public function capture(array $host, string $dir, bool $paid = false, ?int $laneId = null, ?int $timeout = null): array
            {
                // The production driver runs offline: no credentials or budget broker.
                // Nonzero reported counters are deliberately synthetic retention data.
                $captured = parent::capture($host, $dir, false, null, $this->kind === 'timeout' ? 2 : 20);
                $captured['cost_usd'] = 0.125;
                $captured['paid_calls'] = 1;
                $captured['fixture_only_counters'] = true;

                return $this->captured = $captured;
            }
        };
        $this->app->instance(AdvisorRunner::class, $runner);
        (new RunLaneJob($laneId))->handle();
        self::assertNotEmpty($runner->captured['errors']);
        self::assertNotNull($runner->reported);
        self::assertSame($runner->captured, $runner->reported->detail['capture'] ?? null);
        self::assertArrayHasKey('candidate_provenance_error', $runner->reported->detail, 'The runner must preserve its own secondary diagnostic before settlement.');
        self::assertStringContainsString($kind === 'timeout' ? 'fixture late observation failed' : 'Missing measured advisor candidate receipt',
            $runner->reported->detail['candidate_provenance_error']);
        self::assertArrayNotHasKey('used_packages', $runner->reported->detail, 'Refused measurements must not publish unvalidated credit.');
        self::assertFileExists($this->root.'/runs/runs/lane-'.$laneId.'/fixture-seed-reached');
        $lane = DB::table('lab_lanes')->find($laneId);

        return [$lane, json_decode($lane->report, true, flags: JSON_THROW_ON_ERROR), $runner->captured];
    }

    /** Actual production router bytes and a real HTTP kernel; only the host boot is a local fixture. */
    private function routerRows(string $host, array $statuses = [200]): string
    {
        $router = $this->root.'/router';
        $run = $this->root.'/router-run';
        foreach ([$router, $run.'/storage/logs', $host.'/bootstrap/cache'] as $directory) {
            File::ensureDirectoryExists($directory);
        }
        File::put($host.'/bootstrap/providers.php', '<?php return [];');
        File::copy(base_path('lanes/advisor/router.php'), $router.'/router.php');
        self::assertSame(hash_file('sha256', base_path('lanes/advisor/router.php')), hash_file('sha256', $router.'/router.php'));
        $bootstrap = <<<'PHP'
<?php
use Composer\Autoload\ClassLoader;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
require __AUTOLOAD__;
$loader = new ClassLoader;
$loader->addPsr4('UnitBoundary1'.chr(92), __CANDIDATE__);
$loader->register(true);
$app = Application::configure(basePath: __HOST__)->withRouting(using: static function (): void {
    Route::get('/__fixture_ready', static function () {
        file_put_contents(__READY__, 'Application ready before consumer request.');

        return response()->json(['ready' => true]);
    });
    Route::get('/consumer/{status?}', static function (?string $status = null) {
        $class = 'UnitBoundary1'.chr(92).'Subject';
        $subject = new $class;
        $status = $status === null ? 200 : (int) $status;
        if ($status === 302) {
            return redirect('/consumer');
        }

        return response()->json(['observed' => get_class($subject), 'ready_before_consumer' => is_file(__READY__)], $status);
    });
})->withExceptions(static function ($exceptions): void {
    $exceptions->report(static function (Throwable $error): bool {
        file_put_contents(__ERROR__, $error::class.': '.$error->getMessage().PHP_EOL, FILE_APPEND | LOCK_EX);

        return false;
    });
})->create();
$app->useStoragePath(__STORAGE__);
$app->instance('request', Request::capture());
if (preg_match('/^[A-Za-z]:/', __STORAGE__, $drive) === 1) {
    $app->addAbsoluteCachePathPrefix($drive[0]);
}
try {
    $app->make(Kernel::class)->bootstrap();
} catch (Throwable $error) {
    file_put_contents(__ERROR__, 'BOOTSTRAP: '.$error::class.': '.$error->getMessage().PHP_EOL, FILE_APPEND | LOCK_EX);
    throw $error;
}
return $app;
PHP;
        $values = [base_path('vendor/autoload.php'), $host.'/vendor/particle-academy/fancy-mlm/src', $host, $run.'/storage', $run.'/fixture-error.txt', $run.'/application-ready'];
        File::put($router.'/host-bootstrap.php', str_replace(
            ['__AUTOLOAD__', '__CANDIDATE__', '__HOST__', '__STORAGE__', '__ERROR__', '__READY__'],
            array_map(static fn (string $value): string => var_export($value, true), $values), $bootstrap,
        ));
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $token = bin2hex(random_bytes(12));
        $env = array_replace(AdvisorHost::environment($run, false), ['ADVISOR_LAB_HOST' => $host, 'ADVISOR_LAB_TOKEN' => $token]);
        $fixtureSeconds = 20;
        $deadline = microtime(true) + $fixtureSeconds;
        $server = new Process([PHP_BINARY, '-S', $address, $router.'/router.php'], $host, $env, null, $fixtureSeconds);
        $output = '';
        try {
            $server->start();
            $ready = $server->waitUntil(static function (string $type, string $text) use (&$output): bool {
                $output .= $text;

                return str_contains($output, 'Development Server') && str_contains($output, 'started');
            });
            self::assertTrue($ready, $output);
            // The banner proves only a listener. Complete one real application
            // response as a barrier, inside the existing total fixture budget.
            $remaining = $deadline - microtime(true);
            self::assertGreaterThan(0, $remaining);
            $readiness = fopen('http://'.$address.'/__fixture_ready', 'rb', false, stream_context_create(['http' => [
                'header' => "X-Advisor-Lab: {$token}\r\nAccept: application/json\r\n", 'timeout' => $remaining, 'ignore_errors' => true,
            ]]));
            self::assertIsResource($readiness, $output);
            try {
                $headers = stream_get_meta_data($readiness)['wrapper_data'] ?? [];
                $body = stream_get_contents($readiness);
            } finally {
                fclose($readiness);
            }
            self::assertStringContainsString('200', $headers[0] ?? '', $server->getErrorOutput());
            self::assertTrue(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['ready']);
            self::assertFileExists($run.'/application-ready');
            foreach ($statuses as $status) {
                $remaining = $deadline - microtime(true);
                self::assertGreaterThan(0, $remaining);
                $path = $status === 200 ? '/consumer' : '/consumer/'.$status;
                $stream = fopen('http://'.$address.$path, 'rb', false, stream_context_create(['http' => [
                    'header' => "X-Advisor-Lab: {$token}\r\nAccept: application/json\r\n", 'timeout' => min(5, $remaining),
                    'ignore_errors' => true, 'follow_location' => 0,
                ]]));
                self::assertIsResource($stream, $output);
                try {
                    $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
                    $body = stream_get_contents($stream);
                } finally {
                    fclose($stream);
                }
                self::assertIsString($body, $output);
                if (! str_contains($headers[0] ?? '', (string) $status)) {
                    $this->retainTransportFixture = true;
                }
                $diagnostic = is_file($run.'/fixture-error.txt') ? File::get($run.'/fixture-error.txt') : $server->getErrorOutput();
                self::assertStringContainsString((string) $status, $headers[0] ?? '', $diagnostic);
                if ($status !== 302) {
                    self::assertSame('UnitBoundary1'.chr(92).'Subject', json_decode($body, true, flags: JSON_THROW_ON_ERROR)['observed']);
                    self::assertTrue(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['ready_before_consumer'], 'The listener banner is not application readiness.');
                }
            }
            self::assertLessThanOrEqual($deadline, microtime(true), 'The original total fixture deadline still applies.');
        } finally {
            $server->stop(1);
            File::put($run.'/router.log', $server->getOutput().$server->getErrorOutput());
        }
        self::assertFalse($server->isRunning());
        self::assertFileExists($run.'/candidate-provenance-shutdown.jsonl', File::get($run.'/router.log'));

        return File::get($run.'/candidate-provenance-shutdown.jsonl');
    }

    /** The actual driver reads the supplied bytes after a deterministic zero-call seed stop. */
    private function stoppedDriver(string $host, string $late, ?string $early = null): array
    {
        $run = $this->root.'/driver-run';
        File::ensureDirectoryExists($run);
        File::put($host.'/artisan', '<?php // The fixture stops before booting an application.');
        $autoload = <<<'PHP'
<?php
$dir = getenv('ADVISOR_LAB_RUN_DIR');
file_put_contents($dir.'/candidate-provenance-shutdown.jsonl', __LATE_BYTES__);
if (__EARLY_BYTES__ !== null) {
    file_put_contents($dir.'/candidate-provenance.jsonl', __EARLY_BYTES__);
}
file_put_contents($dir.'/seed-stop-reached', 'Stopped before HTTP, model calls or reservations.');
exit(23);
PHP;
        File::put($host.'/vendor/autoload.php', str_replace(['__LATE_BYTES__', '__EARLY_BYTES__'], [var_export($late, true), var_export($early, true)], $autoload));
        File::put($run.'/job.json', json_encode(['host' => $host, 'run_dir' => $run, 'mode' => 'offline',
            'commit' => str_repeat('e', 40), 'timeout' => 20, 'request_timeout' => 2, 'php' => PHP_BINARY,
            'recorder' => resource_path('kit-site/record-classes.php'), 'prefixes' => []], JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, base_path('lanes/advisor/drive.php'), $run.'/job.json'], base_path(), AdvisorHost::environment($run, false), null, 30);
        try {
            $process->run();
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
            File::put($run.'/fixture-driver.log', $process->getOutput().$process->getErrorOutput());
        }
        self::assertNotSame(0, $process->getExitCode());
        self::assertFileExists($run.'/seed-stop-reached', File::get($run.'/fixture-driver.log'));
        self::assertSame($late, File::get($run.'/candidate-provenance-shutdown.jsonl'));
        if ($early !== null) {
            self::assertSame($early, File::get($run.'/candidate-provenance.jsonl'));
        }

        return ['dir' => $run, 'exit' => $process->getExitCode()];
    }

    private function runnerReport(string $host, array $proof, array $late): KitSiteReport
    {
        [$laneId, $test] = $this->lane();
        config(['advisor_lab.paid_approval' => 'q_unit_no_provider', 'advisor_lab.approval_root' => $this->root.'/grants',
            'lab.certify.candidates' => $this->root.'/not-selected.json', 'lab.kit_site.root' => $this->root.'/runs']);
        File::put($this->root.'/not-selected.json', '{}');
        $provider = \Mockery::mock(AdvisorHost::class);
        $provider->shouldReceive('ensure')->once()->andReturn(['dir' => $host, 'commit' => str_repeat('e', 40)]);
        $runner = new class($provider, $proof, $late) extends AdvisorRunner
        {
            public function __construct(AdvisorHost $host, private array $proof, private array $late)
            {
                parent::__construct($host);
            }

            public function capture(array $host, string $dir, bool $paid = false, ?int $laneId = null, ?int $timeout = null): array
            {
                File::put($dir.'/classes.log', "UnitBoundary0\\Subject\nUnitBoundary1\\Subject\n");

                return ['errors' => [], 'turns' => [], 'cost_usd' => 0, 'paid_calls' => 0,
                    'candidate_provenance' => $this->proof, 'candidate_provenance_shutdown' => $this->late];
            }
        };

        return $runner->run($laneId, $test);
    }

    private function lane(): array
    {
        Queue::fake();
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $row = $tests->approveAsAgent($row['id'], 'unit-fixture', 'Test-definition approval only; no paid allocation or call.');
        $lanes = (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => AdvisorPlan::REFERENCE]]);
        $run = (new LabRuns)->runLane($lanes[0]['id'], reviewPolicy: 'checks');

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function late(array $proof): array
    {
        return ['schema' => 'flabs.advisor-late.v1', 'phase' => 'http-kernel-terminated',
            'request' => ['method' => 'GET', 'path' => '/packages/fixture', 'status' => 200],
            'proof' => ['particle-academy/fancy-mlm' => $proof], 'deferred' => []];
    }

    /** Valid snapshot/lock boundary data; no real package's commit or code is claimed. */
    private function fixture(): array
    {
        $host = $this->root.'/host';
        File::ensureDirectoryExists($host.'/vendor/composer');
        $records = $proof = $packages = $used = $require = [];
        foreach (['fancy-chat-php' => 'fancy-chat-php', 'fancy-mlm-php' => 'fancy-mlm'] as $repo => $slug) {
            $name = 'particle-academy/'.$slug;
            $commit = substr(hash('sha256', 'synthetic unit boundary '.$repo), 0, 40);
            $path = $host.'/vendor/'.$name;
            File::ensureDirectoryExists($path.'/src');
            File::put($path.'/src/Subject.php', '<?php namespace UnitBoundary'.count($records).'; final class Subject {}');
            if ($repo === 'fancy-mlm-php') {
                File::put($path.'/src/Provider.php', '<?php namespace UnitBoundary'.count($records).'; final class Provider extends \\Illuminate\\Support\\ServiceProvider {}');
            }
            File::put($path.'/composer.json', json_encode(['name' => $name], JSON_THROW_ON_ERROR));
            $records[$repo] = ['name' => $name, 'kind' => 'composer', 'commit' => $commit, 'path' => $host.'/snapshots/'.$repo,
                'version' => '1.0.0', 'prefixes' => ['UnitBoundary'.count($records).'\\'], 'files' => AdvisorProvenance::files($path)];
            $proof[$name] = ['commit' => $commit, 'files' => ['src/Subject.php' => $records[$repo]['files']['src/Subject.php']]];
            $packages[] = ['name' => $name, 'version' => '1.0.0', 'dist' => ['type' => 'path', 'url' => $records[$repo]['path'], 'reference' => $commit],
                'autoload' => ['psr-4' => [$records[$repo]['prefixes'][0] => 'src/']]];
            $used[] = ['repo' => $repo, 'name' => $name, 'ecosystem' => 'packagist', 'version' => '1.0.0', 'reference' => $commit];
            $require[$name] = '^1.0';
        }
        $used[] = ['repo' => 'prism', 'name' => 'particle-academy/prism', 'ecosystem' => 'packagist', 'version' => 'fixture', 'reference' => str_repeat('d', 40)];
        File::put($host.'/composer.json', json_encode(['require' => $require], JSON_THROW_ON_ERROR));
        File::put($host.'/composer.lock', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
        File::copy($host.'/composer.lock', $host.'/showcase-composer.lock');
        File::put($host.'/vendor/composer/installed.json', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
        File::put($host.'/lab-candidates.json', json_encode($records, JSON_THROW_ON_ERROR));
        File::put($host.'/advisor-lock-diff.json', '[]');
        File::put($host.'/advisor-showcase-audit.json', '{"native_exit":0,"advisories":[]}');
        $head = str_repeat('e', 40);
        $marker = ['commit' => $head, 'key' => AdvisorProvenance::cacheKey($head, $records), 'candidates' => $records,
            'manifest_sha256' => hash_file('sha256', $host.'/composer.json'), 'showcase_lock_sha256' => hash_file('sha256', $host.'/showcase-composer.lock'),
            'derived_lock_sha256' => hash_file('sha256', $host.'/composer.lock'), 'lock_diff_sha256' => hash_file('sha256', $host.'/advisor-lock-diff.json'),
            'showcase_audit_sha256' => hash_file('sha256', $host.'/advisor-showcase-audit.json')];
        File::put($host.'/.advisor-host.json', json_encode($marker, JSON_THROW_ON_ERROR));

        return [$host, $proof, $used];
    }
}
