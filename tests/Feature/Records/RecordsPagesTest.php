<?php

declare(strict_types=1);

namespace Tests\Feature\Records;

use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\LabKeys;
use App\Lab\Judging\Calibration\CalibrationRunner;
use App\Lab\Judging\Calibration\DefectSites;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\Records\CliSurfaces;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Prism\Prism\Facades\Prism;
use Tests\Support\FakeJudgeGateway;
use Tests\Support\FakeSiteCollector;
use Tests\Support\FindingsFixture;
use Tests\Support\LabCertificateRemote;
use Tests\TestCase;

/**
 * Each records page shows what its commands did. Where a command can run in a
 * test, it runs FIRST, through artisan, and the page is then asked for the
 * result: that is the parity the owner asked for, not a page agreeing with
 * fixtures it was written against.
 */
final class RecordsPagesTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        FindingsFixture::install();
        $this->root = sys_get_temp_dir().'/flabs-records-pages-'.bin2hex(random_bytes(4));
        config(['lab.kit_site.root' => $this->root.'/kit-site', 'judging.artifacts_root' => $this->root.'/judging', 'lab.certify.candidates' => $this->root.'/lab-candidates.json']);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_records_index_lists_every_registered_command(): void
    {
        $this->get('/records')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Records/Index')
            ->has('commands', count(CliSurfaces::COMMANDS))
            ->where('commands.0.command', array_key_first(CliSurfaces::COMMANDS))
            ->has('artifacts', count(CliSurfaces::ARTIFACTS)));
    }

    public function test_certificates_page_shows_what_lab_exempt_published_and_the_coverage_the_cli_prints(): void
    {
        $remote = new LabCertificateRemote(storage_path('framework/testing/records-certs-'.bin2hex(random_bytes(4))));
        try {
            $pair = sodium_crypto_sign_keypair();
            $keyFile = $remote->root.'/lab-cert-keys.json';
            LabKeys::forSingleKey(sodium_crypto_sign_publickey($pair))->write($keyFile);
            config(['lab.certify.secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)), 'lab.certify.keys_path' => $keyFile]);

            // The CLI acts first.
            $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--reason' => 'tooling, not part of the kit'])->assertSuccessful();
            $this->artisan('lab:exempt', ['package' => 'mcp-relay-client', '--reason' => 'client'])->assertSuccessful();
            $this->artisan('lab:exempt', ['package' => 'mcp-relay-client', '--revoke' => true, '--reason' => 'now in the kit'])->assertSuccessful();

            // A certificate as lab:certify writes it (signed, at <package>/<version>.json),
            // and a forged one beside it.
            $signer = CertificateSigner::fromConfig();
            $cert = $signer->sign(['v' => 1, 'package' => 'holy-sheet-js', 'version' => '2.15.0', 'commit' => str_repeat('c', 40), 'ecosystem' => 'npm',
                'tests' => [['id' => 'test-1', 'result' => 'pass', 'run_id' => 7]], 'benchmarks' => ['documents'], 'known_red' => [], 'paid_runs' => 0,
                'lab_commit' => str_repeat('d', 40), 'issued_at' => '2026-11-12T00:00:00Z']);
            File::ensureDirectoryExists($remote->clone.'/holy-sheet-js');
            File::put($remote->clone.'/holy-sheet-js/2.15.0.json', json_encode($cert));
            File::put($remote->clone.'/holy-sheet-js/2.16.0.json', json_encode(['package' => 'holy-sheet-js', 'version' => '2.16.0'] + $cert));
            config(['lab.certify.remote' => 'https://github.com/Particle-Academy/lab-certificates.git']);

            $page = $this->get('/records/certificates')->assertOk();
            $props = $page->viewData('page')['props'];

            $this->assertTrue($props['clone']['exists']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $props['clone']['commit']);
            $this->assertTrue($props['public_key']['present']);

            $exempt = collect($props['exemptions'])->keyBy('package');
            $this->assertTrue($exempt['docs-mcp']['standing']);
            $this->assertSame('tooling, not part of the kit', $exempt['docs-mcp']['reason']);
            $this->assertTrue($exempt['docs-mcp']['verifies']);
            $this->assertFalse($exempt['mcp-relay-client']['standing'], 'a revoked exemption is listed and does not count');
            $this->assertTrue($exempt['mcp-relay-client']['revoked']);
            $this->assertSame('https://github.com/Particle-Academy/lab-certificates/blob/main/docs-mcp/exempt.json', $exempt['docs-mcp']['url']);

            $certs = collect($props['certificates'])->keyBy('version');
            $this->assertTrue($certs['2.15.0']['verifies']);
            $this->assertSame(str_repeat('c', 40), $certs['2.15.0']['commit']);
            $this->assertSame([['id' => 'test-1', 'result' => 'pass', 'run_id' => 7]], $certs['2.15.0']['tests']);
            $this->assertFalse($certs['2.16.0']['verifies'], 'a certificate whose signed content was changed does not verify');

            // The coverage table: every row the page draws is a row the CLI prints.
            config(['lab.certify.remote' => $remote->bare]);
            $this->assertSame(0, Artisan::call('lab:certify', ['--coverage' => true]));
            $cli = Artisan::output();
            $this->assertNotEmpty($props['coverage']);
            foreach ($props['coverage'] as $row) {
                $this->assertMatchesRegularExpression('/\|\s*'.preg_quote($row['package'], '/').'\s*\|\s*'.preg_quote($row['ecosystem'], '/').'\s*\|\s*'.$row['tests_using'].'\s*\|\s*'.$row['tests_required'].'\s*\|/', $cli, "{$row['package']} differs between the page and lab:certify --coverage");
            }
            $this->assertStringContainsString('docs-mcp', $cli);
        } finally {
            $remote->remove();
        }
    }

    public function test_kit_host_page_lists_goldens_candidates_and_serves_the_build_log(): void
    {
        $golden = $this->root.'/kit-site/golden/abcdef123456';
        File::ensureDirectoryExists($golden);
        File::put($golden.'/.kit-host.json', json_encode(['key' => 'abcdef123456', 'starter_commit' => str_repeat('9', 40), 'starter_version' => '1.1.126',
            'built_at' => '2026-11-12T08:38:31+00:00', 'timings_s' => ['composer install' => 18.9, 'npm run build' => 27.1], 'candidates' => [],
            'npm' => ['@particle-academy/react-fancy' => '6.19.1'], 'composer' => ['particle-academy/fancy-cms' => ['version' => 'v0.8.1', 'reference' => str_repeat('e', 40)]]]));
        File::put($golden.'/build.log', "### npm ci\n\e[37;44m INFO \e[39;49m done\n");
        File::ensureDirectoryExists($this->root.'/kit-site/golden/0123456789ab.building');
        File::put($this->root.'/kit-site/candidates.json', json_encode(['react-fancy' => ['name' => '@particle-academy/react-fancy', 'commit' => str_repeat('f', 40), 'integrity' => 'sha512-x', 'tarball' => '/t.tgz']]));
        File::put($this->root.'/lab-candidates.json', json_encode(['holy-sheet-js' => ['ecosystem' => 'npm', 'commit' => str_repeat('1', 40), 'original' => '2.14.0']]));

        $this->get('/records/kit-host')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Records/KitHost')
            ->has('goldens', 2)
            ->where('goldens', fn ($g) => collect($g)->contains(fn ($x) => $x['key'] === 'abcdef123456' && $x['starter_version'] === '1.1.126' && $x['timings_s']['npm run build'] === 27.1)
                && collect($g)->contains(fn ($x) => $x['key'] === '0123456789ab' && $x['building'] === true))
            ->where('site_candidates.0.package', 'react-fancy')
            ->where('site_candidates.0.commit', str_repeat('f', 40))
            ->where('lane_candidates.0.package', 'holy-sheet-js')
            ->where('lane_candidates.0.restores_to', '2.14.0'));

        $log = $this->get('/records/kit-host/abcdef123456/build-log')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $this->assertSame("### npm ci\n INFO  done\n", $log->getContent(), 'ANSI colour codes are stripped');
        $this->get('/records/kit-host/ffffffffffff/build-log')->assertNotFound();
        $this->get('/records/kit-host/..%2F..%2Fcandidates.json/build-log')->assertNotFound();
    }

    public function test_findings_page_shows_the_recorded_findings_and_a_cli_known_red_mark(): void
    {
        $test = (new LabTests)->findBySlug('saas-landing-kit-v1');
        $this->artisan('lab:known-red', ['test' => (string) $test['id'], 'finding' => 'S11', '--reason' => 'long tokens overflow until fancy-cms wraps them'])->assertSuccessful();

        $findings = FindingsFixture::records();
        $this->get('/sites/findings')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('SitesFindings')
            ->has('findings', count($findings))
            ->where('known_red.0.finding_id', 'S11')
            ->where('known_red.0.test_id', $test['id'])
            ->where('known_red_events.0.action', 'mark')
            ->where('findings', fn ($f) => collect($f)->firstWhere('id', 'S11')['known_red_tests'] === [$test['id']])
            ->where('markdown', fn ($md) => str_contains((string) $md, '# Kit site benchmark: findings')));
    }

    public function test_every_point_score_transcript_and_catalog_entry_is_reachable(): void
    {
        $points = new ScoringPoints(new FakeSiteCollector);
        $clean = $points->create('saas-landing-kit-v1', KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1')), ['kind' => 'reference']);
        $site = (new DefectSites)->create('saas-landing-kit-v1', 'lorem-ipsum', 'mild', 't', 'seeded for the records test');
        $defect = $points->create('saas-landing-kit-v1', $site['site'], ['kind' => 'defect', 'defect_site_id' => $site['id']]);
        config(['judging.judges' => [
            'small' => ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'family' => 'anthropic', 'line' => 'haiku', 'max_tokens' => 512],
            'big1' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'family' => 'anthropic', 'line' => 'sonnet', 'max_tokens' => 512],
            'big2' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'family' => 'anthropic', 'line' => 'opus', 'max_tokens' => 512],
        ]]);
        $fake = Prism::fake([]);
        $cal = (new CalibrationRunner)->run([$clean['id'], $defect['id']], ['small'], ['big1', 'big2'], ['anchored'], 1,
            new FakeJudgeGateway(fn ($c) => str_contains($c->prompt, 'Lorem ipsum') ? 0.25 : 0.75), [], ['C6']);

        $this->get('/judging/points')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Judging/Points')->has('points', 2));

        $this->get("/judging/points/{$defect['id']}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Judging/Point')
            ->where('defect.defect_id', 'lorem-ipsum')
            ->where('defect.reason', 'seeded for the records test')
            ->where('calibrations.0.id', $cal['id'])
            ->has('point.gates', 12)
            ->where('passes', fn ($p) => count($p) > 0 && count($p[0]['scores']) > 0));

        $scoreId = (int) DB::table('judging_scores')->where('point_id', $defect['id'])->orderBy('id')->value('id');
        $this->get("/judging/scores/{$scoreId}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Judging/Score')
            ->where('score.id', $scoreId)
            ->where('score.prompt.matches', true)
            ->where('score.prompt.prompt', fn ($p) => str_contains((string) $p, 'Lorem ipsum')));
        $this->getJson("/lab/judging/scores/{$scoreId}")->assertOk()->assertJsonPath('prompt.matches', true);

        $this->get('/judging/catalog')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Judging/Catalog')
            ->where('defects.0.defect_id', 'lorem-ipsum')
            ->where('defects.0.point_ids', [$defect['id']])
            ->where('rubrics', fn ($r) => count($r) > 0)
            ->where('checklists', fn ($c) => count($c) > 0));

        $this->get('/judging/points/999999')->assertNotFound();
        $this->get('/judging/scores/999999')->assertNotFound();
        $fake->assertCallCount(0);
    }
}
