<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\KitSite\LoadedClasses;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class AdvisorRunner
{
    public function __construct(private readonly AdvisorHost $host = new AdvisorHost) {}

    public static function assertPaidApproval(): void
    {
        if (trim((string) config('advisor_lab.paid_approval')) === '') {
            throw new RuntimeException('A separate owner approval for this paid advisor run is required (FLABS_ADVISOR_PAID_APPROVAL). Test approval does not authorize model calls.');
        }
    }

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $started = microtime(true);
        $stack = ['instrument' => AdvisorPlan::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => AdvisorPlan::REFERENCE];
        $detail = [];
        $verdict = null;
        try {
            self::assertPaidApproval();
            if (($test->input['turns'] ?? null) != AdvisorPlan::turns()
                || ($test->input['steps_per_turn'] ?? null) !== AdvisorPlan::STEPS
                || (float) ($test->input['turn_usd'] ?? 0) !== AdvisorPlan::TURN_USD) {
                throw new RuntimeException('Advisor corpus differs from the approved test digest; amend the brief first.');
            }
            $lane = DB::table('lab_lanes')->find($laneId);
            $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
            if ($lane === null || $run === null || (int) $run->test_id !== $test->testId || $lane->runtime !== 'php'
                || $lane->builder !== 'reference' || $lane->reference !== AdvisorPlan::REFERENCE || $run->review_policy !== 'checks') {
                throw new RuntimeException('Advisor runs require their PHP showcase-advisor-v1 lane and checks review policy.');
            }
            $selection = json_decode($run->advisor_candidates ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $detail['candidate_selection'] = $selection;
            $detail['not_selected_candidates'] = AdvisorCandidates::notSelected(array_keys($selection));
            $host = $this->host->ensure(fn (string $m) => $log?->append('advisor.host', ['message' => $m]), $selection);
            AdvisorProvenance::installed($host['dir']);
            $dir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
            if (is_dir($dir)) {
                throw new RuntimeException('Existing advisor capture retained; refusing to overwrite it.');
            }
            File::ensureDirectoryExists($dir);
            $detail += ['project_dir' => $host['dir'], 'run_dir' => $dir, 'showcase_commit' => $host['commit'],
                'lock_diff' => $selection === [] ? [] : json_decode(File::get($host['dir'].'/advisor-lock-diff.json'), true, flags: JSON_THROW_ON_ERROR),
                'showcase_audit' => $selection === [] ? null : json_decode(File::get($host['dir'].'/advisor-showcase-audit.json'), true, flags: JSON_THROW_ON_ERROR)];
            $remaining = (int) config('advisor_lab.timeout', 480) - (int) ceil(microtime(true) - $started);
            if ($remaining < 30) {
                throw new RuntimeException('Advisor host preparation exhausted the lane deadline before any paid call.');
            }
            AdvisorPaidGrant::claim((int) $run->id);
            $capture = $this->capture($host, $dir, true, $laneId, $remaining);
            // A provenance reader may refuse the capture. Preserve the original
            // driver evidence and counters before attempting any measurement.
            $detail += ['capture' => $capture, 'cost_usd' => $capture['cost_usd'] ?? null,
                'paid_calls' => $capture['paid_calls'] ?? null, 'owner_approval' => (string) config('advisor_lab.paid_approval'),
                'candidate_provenance' => $capture['candidate_provenance'] ?? [],
                'candidate_provenance_shutdown' => $capture['candidate_provenance_shutdown'] ?? []];
            $judged = AdvisorChecks::evaluate($capture);
            $detail += ['steps' => $judged['steps'], 'failures' => $judged['failures']];
            $driverErrors = array_values(array_filter($capture['errors'] ?? [], 'is_string'));
            $verdict = $driverErrors !== [] ? Verdict::fail('Advisor driver failed.', [...$driverErrors, ...array_column($judged['failures'], 'check')])
                : ($judged['failures'] === [] ? Verdict::pass('All showcase advisor HTTP, grounding, safety, limits and real API replay checks passed.')
                    : Verdict::fail('Advisor checks failed.', array_column($judged['failures'], 'check')));
            $php = LoadedClasses::packages($host['dir'], $dir.'/classes.log');
            $detail['loaded'] = $php['loaded'];
            $used = UsedPackages::projectUsage($host['dir'], $php['loaded'])['used'];
            $credit = AdvisorProvenance::assertReceipt($host['dir'], $capture['candidate_provenance'] ?? [], $used, $capture['candidate_provenance_shutdown'] ?? []);
            $detail += ['used_packages' => $credit['used'], 'candidate_withheld' => $credit['withheld']];

            return new KitSiteReport($test, $verdict, $detail, $stack, AdvisorPlan::KIND);
        } catch (Throwable $e) {
            if ($verdict !== null) {
                $detail['candidate_provenance_error'] = $e->getMessage();
                $verdict = Verdict::fail($verdict->passed() ? 'Advisor infrastructure failed.' : $verdict->reasoning,
                    [...$verdict->evidence, 'Advisor provenance/measurement failed: '.$e->getMessage()]);

                return new KitSiteReport($test, $verdict, $detail, $stack, AdvisorPlan::KIND);
            }

            return new KitSiteReport($test, Verdict::fail('Advisor infrastructure failed.', [$e->getMessage()]), $detail, $stack, AdvisorPlan::KIND);
        }
    }

    /** Offline captures are diagnostic, never a clean paid/API certification. */
    public function capture(array $host, string $dir, bool $paid = false, ?int $laneId = null, ?int $timeout = null): array
    {
        if ($paid) {
            self::assertPaidApproval();
        }
        AdvisorProvenance::installed($host['dir']);
        File::ensureDirectoryExists($dir);
        $php = (string) config('lab.kit_site.php', PHP_BINARY);
        $job = ['host' => $host['dir'], 'commit' => $host['commit'], 'run_dir' => $dir,
            'mode' => $paid ? 'paid' : 'offline', 'php' => $php, 'timeout' => $timeout ?? (int) config('advisor_lab.timeout', 480),
            'request_timeout' => (int) config('advisor_lab.request_timeout', 120),
            'recorder' => resource_path('kit-site/record-classes.php'), 'prefixes' => LoadedClasses::prefixes($host['dir'])];
        File::put($dir.'/job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        $broker = null;
        $token = bin2hex(random_bytes(24));
        $env = AdvisorHost::environment($dir, false);
        $env['ADVISOR_LAB_TOKEN'] = $token;
        $key = '';
        try {
            if ($paid) {
                $lane = $laneId === null ? null : DB::table('lab_lanes')->find($laneId);
                if ($lane === null || $lane->status !== 'running') {
                    throw new RuntimeException('No active authorized lane for paid advisor capture.');
                }
                $credentials = AdvisorProviderEnvironment::forRun((int) $lane->run_id);
                $key = $credentials['ADVISOR_LAB_PROVIDER_KEY'];
                $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
                if ($socket === false) {
                    throw new RuntimeException('Cannot allocate budget broker port.');
                }
                $address = stream_socket_get_name($socket, false);
                fclose($socket);
                $broker = new Process([$php, '-S', $address, base_path('lanes/advisor/budget-router.php')], base_path(),
                    ['ADVISOR_LAB_TOKEN' => $token, 'ADVISOR_LAB_LANE' => (string) $laneId], null, null);
                $broker->start();
                $env['ADVISOR_LAB_BROKER'] = 'http://'.$address.'/';
                $env = array_replace($env, $credentials);
            }
            $process = new Process([$php, base_path('lanes/advisor/drive.php'), $dir.'/job.json'], base_path(), $env, null, $job['timeout'] + 20);
            $process->run();
            File::put($dir.'/driver.log', AdvisorSecrets::text($process->getOutput().$process->getErrorOutput(), $key));
            $result = is_file($dir.'/advisor-result.json') ? json_decode((string) file_get_contents($dir.'/advisor-result.json'), true, flags: JSON_THROW_ON_ERROR) : [];
            if (! $process->isSuccessful()) {
                $result['errors'][] = 'Advisor driver exited '.($process->getExitCode() ?? 'unknown').'; see driver.log.';
            }

            return AdvisorSecrets::data($result, $key);
        } catch (Throwable $e) {
            // Process exceptions include output; never propagate that unfiltered.
            throw new RuntimeException(AdvisorSecrets::text($e->getMessage(), $key));
        } finally {
            $broker?->stop(2);
            if ($broker !== null) {
                File::put($dir.'/budget-broker.log', AdvisorSecrets::text($broker->getOutput().$broker->getErrorOutput(), $key));
            }
        }
    }
}
