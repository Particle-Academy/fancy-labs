<?php

declare(strict_types=1);

use App\Lab\Advisor\AdvisorBudgetBroker;
use App\Lab\Advisor\AdvisorHost;
use App\Lab\Advisor\AdvisorPaidGrant;
use App\Lab\Advisor\AdvisorPlan;
use App\Lab\Advisor\AdvisorProviderEnvironment;
use App\Lab\Advisor\AdvisorRunner;
use App\Lab\Advisor\AdvisorSecrets;
use App\Lab\Certify\CertificateGit;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\ProviderKeys;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('makes the paid advisor lane explicit and keeps it out of zero-paid approval', function () {
    expect(TestSpec::SITE_KINDS)->toContain(AdvisorPlan::KIND)
        ->and(LaneCatalog::REFERENCES[TestSpec::LAB_SITES])->toHaveKey(AdvisorPlan::REFERENCE)
        ->and(LaneCatalog::ZERO_PAID_REFERENCES)->not->toContain(AdvisorPlan::REFERENCE);
});

it('refuses paid execution before preparing a host unless an owner run approval is configured', function () {
    config(['advisor_lab.paid_approval' => '']);
    expect(fn () => AdvisorRunner::assertPaidApproval())->toThrow(RuntimeException::class, 'owner');
});

it('clears inherited provider keys and shared database variables from an offline host', function () {
    putenv('ANTHROPIC_API_KEY=must-not-reach-advisor-host');
    putenv('DB_PASSWORD=must-not-reach-advisor-host');
    try {
        $env = AdvisorHost::environment('/tmp/advisor-run', false);
        $this->assertSame('false', $env['ADVISOR_TITLE_ENABLED'] ?? null);
        expect($env['ANTHROPIC_API_KEY'])->toBeFalse()
            ->and($env['DB_CONNECTION'])->toBe('sqlite')
            ->and($env['DB_DATABASE'])->toBe('/tmp/advisor-run/host.sqlite')
            ->and($env['DB_PASSWORD'])->toBe('')
            ->and($env['ADVISOR_ENABLED'])->toBe('true');
    } finally {
        putenv('ANTHROPIC_API_KEY');
        putenv('DB_PASSWORD');
    }
});

it('archives the committed showcase and never copies a live environment or dependency install', function () {
    $root = storage_path('framework/testing/advisor-archive-command-'.bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($root);
    $this->beforeApplicationDestroyed(static fn () => (new SafePaths(dirname($root)))->delete($root));
    $run = static function (array $arguments) use ($root): string {
        $process = new Process(['git', '--git-dir='.$root.'/.git', '--work-tree='.$root, ...$arguments],
            $root, CertificateGit::environmentFor($root), timeout: 20);
        $process->mustRun();

        return $process->getOutput();
    };
    $run(['init', '-q', '-b', 'main']);
    File::put($root.'/app.txt', 'committed source');
    $run(['add', '--', 'app.txt']);
    $run(['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'source']);
    $head = trim($run(['rev-parse', 'HEAD']));
    $commands = AdvisorHost::buildCommands($root, $head, $root.'/host');
    expect($commands['archive'][0])->toBe('git')
        ->and($commands['archive'])->toContain($head, '--git-dir='.str_replace('\\', '/', realpath($root)).'/.git')
        ->and($commands['install'])->toContain('--no-scripts', '--no-plugins')
        ->and($commands['install'])->not->toContain('update');
});

it('reserves each advisor call under the shared session cap and its own turn cap', function () {
    config(['advisor_lab.turn_usd' => 0.5, 'lab.budget.session_usd' => 15]);
    $first = new SiteSpendBudget('sites-run:999', 'lane-999:advisor:laravel', 'claude-sonnet-5-5', 'advisor_turn');
    $first->reserveCall('advisor-one', 0.4, static fn () => null);
    expect(fn () => $first->reserveCall('advisor-two', 0.11, static fn () => null))
        ->toThrow(SiteBudgetRefused::class);
    $first->settleCall('advisor-one', 0.1, ['usage_known' => true]);
    $first->reserveCall('advisor-two', 0.4, static fn () => null);
    $other = new SiteSpendBudget('sites-run:999', 'lane-999:advisor:python', 'claude-sonnet-5-5', 'advisor_turn');
    $other->reserveCall('advisor-three', 0.5, static fn () => null);
    expect($other->snapshot()['page_cap'])->toBe(0.5)
        ->and($other->snapshot()['session_cap'])->toBe(15.0);
});

it('audits approval of the advisor test separately from permission to perform paid runs', function () {
    config(['local_deployment.data.approval_answers.advisor' => 'reply-example-advisor']);
    $tests = new LabTests;
    $draft = $tests->find((int) DB::table('lab_tests')->where('slug', 'showcase-advisor-chat-v1')->value('id'));
    $approved = $tests->approveAsAgent($draft['id'], 'advisor-reviewer', 'Owner direction reviewed. Paid runs excluded.');
    expect($approved['approved_by_agent'])->toBe('advisor-reviewer')
        ->and($approved['approval_ruling']['answer'])->toBe('reply-example-advisor')
        ->and($tests->isZeroPaid($draft['id']))->toBeFalse();
    config(['advisor_lab.paid_approval' => '']);
    expect(fn () => AdvisorRunner::assertPaidApproval())->toThrow(RuntimeException::class, 'owner');
});

it('requests approval for the new brief and freezes the exact user turns in its digest', function () {
    $row = DB::table('lab_tests')->where('slug', 'showcase-advisor-chat-v1')->first();
    expect($row)->not->toBeNull();
    $test = (new LabTests)->find($row->id);
    expect($test['status'])->toBe('awaiting_approval')
        ->and($test['input']['turns'])->toBe(AdvisorPlan::turns())
        ->and((new LabTests)->isZeroPaid($row->id))->toBeFalse();
});

it('books and settles broker calls against the active lane and rejects crossing turn scope', function () {
    config(['advisor_lab.paid_approval' => 'q_fixture_no_model_calls']);
    Queue::fake();
    $tests = new LabTests;
    $id = (int) DB::table('lab_tests')->where('slug', 'showcase-advisor-chat-v1')->value('id');
    $tests->approveAsAgent($id, 'fixture-reviewer');
    $configured = (new TestLanes)->forTest($id)[0];
    $run = (new LabRuns)->runLane($configured['id'], reviewPolicy: 'checks');
    $lane = DB::table('lab_lanes')->where('run_id', $run['id'])->first();
    DB::table('lab_lanes')->where('id', $lane->id)->update(['status' => 'running']);
    config(['advisor_lab.approval_root' => storage_path('framework/testing/advisor-broker-'.bin2hex(random_bytes(6)))]);
    AdvisorPaidGrant::claim((int) $run['id']);
    $broker = new AdvisorBudgetBroker($lane->id);
    $broker->call(['action' => 'reserve', 'case' => 'laravel', 'call' => 'real-call', 'usd' => 0.4]);
    expect(fn () => $broker->call(['action' => 'settle', 'case' => 'python', 'call' => 'real-call', 'usd' => 0.1]))
        ->toThrow(SiteBudgetRefused::class);
    $broker->call(['action' => 'settle', 'case' => 'laravel', 'call' => 'real-call', 'usd' => 0.1, 'usage' => ['usage_known' => true]]);
    $bill = DB::table('spend_ledger')->where('purpose', 'advisor_turn')->sole();
    expect((float) $bill->cost_usd)->toBe(0.1)->and((int) $bill->lane_id)->toBe((int) $lane->id)->and($bill->kind)->toBe('advisor');
    DB::table('lab_lanes')->where('id', $lane->id)->update(['status' => 'cancelled']);
    expect(fn () => $broker->call(['action' => 'reserve', 'case' => 'node', 'call' => 'after-stop', 'usd' => 0.1]))
        ->toThrow(RuntimeException::class, 'active');
});

it('binds an owner paid approval to one run and refuses reuse on a different run', function () {
    config(['advisor_lab.paid_approval' => 'q_fixture_single_run',
        'advisor_lab.approval_root' => storage_path('framework/testing/advisor-grant-'.bin2hex(random_bytes(6)))]);
    AdvisorPaidGrant::claim(123);
    AdvisorPaidGrant::assertForRun(123);
    expect(fn () => AdvisorPaidGrant::claim(124))->toThrow(RuntimeException::class, 'already bound');
    expect(fn () => AdvisorPaidGrant::assertForRun(124))->toThrow(RuntimeException::class, 'this run');
});

it('exports one provider credential only after an owner grant is bound to this run', function () {
    $sentinel = 'fixture-must-not-leak-advisor-key';
    config(['advisor_lab.paid_approval' => 'q_fixture_transport',
        'advisor_lab.approval_root' => storage_path('framework/testing/advisor-transport-'.bin2hex(random_bytes(6))),
        'prism.providers.anthropic.api_key' => $sentinel]);
    expect(fn () => AdvisorProviderEnvironment::forRun(123))->toThrow(RuntimeException::class, 'this run');
    AdvisorPaidGrant::claim(123);
    expect(AdvisorProviderEnvironment::forRun(123))->toBe(['ADVISOR_LAB_PROVIDER_KEY' => $sentinel]);
    expect(fn () => AdvisorProviderEnvironment::forRun(124))->toThrow(RuntimeException::class, 'this run');
    config(['prism.providers.anthropic.api_key' => '']);
    expect(fn () => AdvisorProviderEnvironment::forRun(123))->toThrow(RuntimeException::class, 'provider credential');
});

it('isolates paid child credentials and prevents their serialization to logs and receipts', function () {
    $sentinel = 'fixture-must-not-leak-advisor-key';
    putenv('ANTHROPIC_API_KEY=fixture-parent-anthropic');
    putenv('OPENAI_API_KEY=fixture-parent-openai');
    try {
        $env = AdvisorHost::environment('/tmp/advisor-paid-run', true, ['ANTHROPIC_API_KEY' => $sentinel]);
        $this->assertSame('false', $env['ADVISOR_TITLE_ENABLED'] ?? null);
        expect($env['ANTHROPIC_API_KEY'])->toBe($sentinel)
            ->and($env['OPENAI_API_KEY'])->toBeFalse()
            ->and($env['LOG_CHANNEL'])->toBe('"null"')
            ->and($env['APP_CONFIG_CACHE'])->toBe('/tmp/advisor-paid-run/config-cache.php');
        $process = new Process([PHP_BINARY, '-r',
            'echo getenv("ANTHROPIC_API_KEY"); fwrite(STDERR, getenv("ANTHROPIC_API_KEY"));'], null, $env);
        $process->mustRun();
        $safe = AdvisorSecrets::text($process->getOutput().$process->getErrorOutput(), $sentinel);
        $receipt = AdvisorSecrets::data(['exception' => $sentinel, '0L' => ['message' => $sentinel]], $sentinel);
        expect($safe.json_encode($receipt).$process->getCommandLine())->not->toContain($sentinel)
            ->and($safe)->toContain('[provider credential redacted]');
        // Environment transport creates no config cache or other credential file.
        expect(is_file($env['APP_CONFIG_CACHE']))->toBeFalse();
    } finally {
        ProviderKeys::blankEnvironment();
    }
});
