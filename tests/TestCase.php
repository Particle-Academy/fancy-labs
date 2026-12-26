<?php

namespace Tests;

use App\Lab\Certify\PythonCoverageCorrections;
use App\Lab\Feedback\AgentInbox;
use App\Lab\Feedback\IssueTracker;
use App\Lab\Gc\DiskSpace;
use App\Lab\Sites\SiteDraftCapture;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Env;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\ProviderKeys;
use Tests\Support\PythonCorrectionFixturePolicy;
use Tests\Support\RealSigningFiles;

abstract class TestCase extends BaseTestCase
{
    /**
     * Every app boot starts with the provider keys BLANK, whatever .env holds.
     * phpunit.xml forces them once, at process start; a test that later unsets
     * one (2026-11-17: FunLabTwinEnvTest's tearDown) leaves nothing for Dotenv's
     * immutable loader to respect, and the next boot reads the real key from
     * .env. Blanking here, around every (re)boot, covers setUp and any test
     * that calls refreshApplication() itself.
     */
    protected function refreshApplication()
    {
        ProviderKeys::blankEnvironment();
        parent::refreshApplication();
        // Deployment identities and policy are never implicit test fixtures.
        $this->app['config']->set('local_deployment.data', []);
        $this->app['config']->set('council.genie.agent_addresses', []);
        // Fresh fixture databases contain no live correction targets. Cases
        // covering correction policy bind their own exact events explicitly.
        $this->app->instance(PythonCoverageCorrections::class, PythonCorrectionFixturePolicy::make([], []));
        $this->app['config']->set(ProviderKeys::blankConfig((array) $this->app['config']->get('prism.providers', [])));
    }

    /**
     * No test may END with a real-looking provider key in config or env. Fails
     * loudly, naming where and how long, never the value; and re-blanks first
     * so one leaking test cannot poison every test after it.
     */
    protected function tearDown(): void
    {
        $leaks = $this->app === null ? [] : ProviderKeys::leaks(
            (array) $this->app['config']->get('prism.providers', []),
            fn (string $name) => Env::get($name),
        );
        ProviderKeys::blankEnvironment();

        parent::tearDown();

        if ($leaks !== []) {
            throw new AssertionFailedError('A real-looking provider key was present at the end of this test: '.implode('; ', $leaks));
        }

        // No test may change the lab's real signing files (RealSigningFiles).
        // Compared against the hashes taken when the first test of this process
        // started, so the test that did it is the one that fails. Names only.
        $changed = RealSigningFiles::changed(self::$signingFiles ?? [], self::labRoot());
        if ($changed !== []) {
            self::$signingFiles = RealSigningFiles::snapshot(self::labRoot());
            throw new AssertionFailedError('This test changed the lab\'s REAL signing files: '.implode(', ', $changed).'. A test writes only under storage/framework/testing.');
        }
    }

    /** @var array<string,string>|null the real signing files' hashes when this process's first test started */
    private static ?array $signingFiles = null;

    private static function labRoot(): string
    {
        return dirname(__DIR__);
    }

    protected function setUp(): void
    {
        self::$signingFiles ??= RealSigningFiles::snapshot(self::labRoot());

        parent::setUp();

        // No test may file a real [0L] issue or DM a real agent. Both are bound to
        // fakes that FAIL LOUDLY; a test that exercises reporting binds its own.
        $this->app->instance(IssueTracker::class, new class implements IssueTracker
        {
            public function create(string $title, string $body): array
            {
                throw new LogicException('A test tried to file a real [0L] issue: '.$title);
            }

            public function comment(int $number, string $body): void
            {
                throw new LogicException('A test tried to comment on a real issue.');
            }

            public function isOpen(int $number): ?bool
            {
                throw new LogicException('A test tried to read a real issue.');
            }
        });

        // No test may start a real browser for Charlotte's design critic. A test
        // that runs the loop binds its own capture; this one refuses, and
        // Charlotte records the refusal as `render_failed` and carries on.
        $this->app->instance(SiteDraftCapture::class, new class implements SiteDraftCapture
        {
            public function captureDraft(int $laneId, string $revision): array
            {
                throw new LogicException('A test tried to capture a real draft for the design critic.');
            }
        });

        // No test reads the real drive's free space: the "Needs you?" banner and
        // the lab:gc disk guard would otherwise change with this machine's disk.
        // A test of the guard binds its own (LabGcTest).
        $this->app->instance(DiskSpace::class, new class extends DiskSpace
        {
            public function free(string $path): ?float
            {
                return 10.0 * 1024 ** 4;
            }

            public function total(string $path): ?float
            {
                return 20.0 * 1024 ** 4;
            }
        });

        $this->app->instance(AgentInbox::class, new class implements AgentInbox
        {
            public function send(string $to, string $text): array
            {
                throw new LogicException('A test tried to DM a real agent: '.$to);
            }
        });
    }
}
