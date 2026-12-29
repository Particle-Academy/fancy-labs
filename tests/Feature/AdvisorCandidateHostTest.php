<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Advisor\AdvisorCandidates;
use App\Lab\Advisor\AdvisorHost;
use App\Lab\Advisor\AdvisorLockChanges;
use App\Lab\Advisor\AdvisorPaidGrant;
use App\Lab\Advisor\AdvisorPlan;
use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Advisor\AdvisorRunner;
use App\Lab\Certify\CertificateGit;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class AdvisorCandidateHostTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $packageName = 'particle-academy/advisor-fixture';

    private string $repoName = 'advisor-fixture';

    private string $candidateSha;

    public function test_git_verification_binds_the_same_file_hashes_captured_during_selection(): void
    {
        [$source, $commit] = $this->showcase();
        AdvisorCandidates::assertSource($source, $source, $commit, ['composer.json' => hash_file('sha256', $source.'/composer.json')]);
        $selected = hash('sha256', File::get($source.'/composer.json').'changed at selection');
        $this->expectExceptionMessage('source bytes changed during verification');
        AdvisorCandidates::assertSource($source, $source, $commit, ['composer.json' => $selected]);
    }

    public function test_git_relative_file_links_match_windows_expanded_targets_but_never_a_different_file(): void
    {
        File::put($this->root.'/CONTRIBUTING.md', 'committed instructions');
        File::put($this->root.'/OTHER.md', 'other instructions');
        $method = new ReflectionMethod(AdvisorCandidates::class, 'sameLinkTarget');
        $link = $this->root.'/CLAUDE.md';
        $this->assertTrue($method->invoke(null, $link, $this->root.'/CONTRIBUTING.md', 'CONTRIBUTING.md'));
        $this->assertTrue($method->invoke(null, $link, 'CONTRIBUTING.md', 'CONTRIBUTING.md'));
        $this->assertFalse($method->invoke(null, $link, $this->root.'/OTHER.md', 'CONTRIBUTING.md'));
        $this->assertFalse($method->invoke(null, $link, 'missing.md', 'CONTRIBUTING.md'));
    }

    public function test_loaded_provenance_keeps_each_reservation_instead_of_overwriting_the_previous_call(): void
    {
        $host = $this->derived('per-call-receipts');
        $program = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'eval(\'namespace App\\\\Support\\\\Advisor; class AdvisorSpendLedger { public function reserving($call,$run):void {throw new \\\\RuntimeException("fixture ledger stop");} }\');'
            .'$app=new \\Illuminate\\Container\\Container; \\Illuminate\\Container\\Container::setInstance($app);'
            .'$app->instance(\\App\\Support\\Advisor\\AdvisorSpendLedger::class,new \\App\\Support\\Advisor\\AdvisorSpendLedger);'
            .'require '.var_export($host.'/vendor/'.$this->packageName.'/src/Subject.php', true).';'
            .'require '.var_export(base_path('lanes/advisor/broker-observer.php'), true).';'
            .'$observer=new AdvisorBrokerObserver('.var_export($host, true).',"laravel",true);'
            .'$run=(new ReflectionClass(\\Prism\\Harness\\Subagents\\RunContext::class))->newInstanceWithoutConstructor();'
            .'foreach(["first","second"] as $id){$call=new \\Prism\\Harness\\Subagents\\CallReservation($id,"fixture","fixture",0.1,"text");'
            .'try{$observer->reserving($call,$run);exit(90);}catch(Throwable $e){if($e->getMessage()!=="fixture ledger stop"){fwrite(STDERR,$e->getMessage());exit(23);}}}';
        $env = AdvisorHost::environment($host, false);
        $env['ADVISOR_LAB_HOST'] = $host;
        $process = new Process([PHP_BINARY, '-r', $program], $host, $env, timeout: 30);
        $process->mustRun();
        $this->assertFileExists($host.'/candidate-provenance.jsonl');
        $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($host.'/candidate-provenance.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $this->assertSame(['first', 'second'], array_column($rows, 'call'));
        foreach ($rows as $row) {
            $this->assertSame($this->candidateSha, $row['proof'][$this->packageName]['commit']);
            $this->assertNotEmpty($row['proof'][$this->packageName]['files']);
        }
        $this->assertFileDoesNotExist($host.'/calls.jsonl', 'Both refusals precede transport and the lab budget broker.');
    }

    public function test_provider_inheritance_traits_and_interfaces_cannot_earn_candidate_credit(): void
    {
        $host = $this->derived('provider-only');
        $code = '<?php namespace AdvisorFixture; interface BootContract {} trait BootHelpers {} '
            .'abstract class BootBase extends \\Illuminate\\Support\\ServiceProvider implements BootContract { use BootHelpers; } '
            .'final class ExtensionProvider extends BootBase {}';
        File::put($host.'/vendor/'.$this->packageName.'/src/Subject.php', $code);
        $records = json_decode(File::get($host.'/lab-candidates.json'), true);
        $records[$this->repoName]['files']['src/Subject.php'] = hash('sha256', $code);
        $marker = json_decode(File::get($host.'/.advisor-host.json'), true);
        $marker['candidates'] = $records;
        $marker['key'] = AdvisorHost::cacheKey($marker['commit'], $records);
        File::put($host.'/lab-candidates.json', json_encode($records, JSON_THROW_ON_ERROR));
        File::put($host.'/.advisor-host.json', json_encode($marker, JSON_THROW_ON_ERROR));
        $this->assertRefusedBeforeCall($host, 'has not loaded', 'require '.var_export(base_path('vendor/autoload.php'), true).';require '.var_export($host.'/vendor/'.$this->packageName.'/src/Subject.php', true).';');
    }

    public function test_every_installed_file_is_verified_even_when_it_has_not_been_loaded(): void
    {
        $host = $this->derived('unloaded-drift');
        File::append($host.'/vendor/'.$this->packageName.'/CHANGELOG.md', 'unloaded drift');
        $this->expectExceptionMessage('installed code bytes');
        AdvisorProvenance::installed($host);
    }

    public function test_cached_host_reuse_refuses_an_added_unloaded_file(): void
    {
        [$source] = $this->showcase();
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode([$this->repoName => $entry], JSON_THROW_ON_ERROR));
        $builder = new AdvisorHost($source, $this->root.'/hosts');
        $host = $builder->ensure(null, [$this->repoName => $entry['commit']]);
        File::put($host['dir'].'/vendor/'.$this->packageName.'/extra.php', '<?php /* uncommitted */');
        $this->expectExceptionMessage('installed code bytes');
        $builder->ensure(null, [$this->repoName => $entry['commit']]);
    }

    public function test_source_edit_between_selection_and_install_never_changes_the_verified_dist(): void
    {
        [$source] = $this->showcase();
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode([$this->repoName => $entry], JSON_THROW_ON_ERROR));
        $original = File::get($entry['path'].'/src/Subject.php');
        try {
            $host = (new AdvisorHost($source, $this->root.'/hosts'))->ensure(static function (string $phase) use ($entry): void {
                if ($phase === 'advisor host: install verified lock') {
                    File::append($entry['path'].'/src/Subject.php', ' /* changed after selection */');
                }
            }, [$this->repoName => $entry['commit']]);
        } catch (RuntimeException $e) {
            $this->fail('An edit to the original source must not change or break the verified snapshot: '.$e->getMessage());
        }
        $this->assertSame($original, File::get($host['dir'].'/vendor/'.$this->packageName.'/src/Subject.php'));
        $this->assertNotSame($entry['path'], $host['candidates'][$this->repoName]['path']);
        AdvisorProvenance::installed($host['dir']);
    }

    public function test_a_host_path_artifact_cannot_claim_a_commit_without_git_proof(): void
    {
        $entry = $this->candidate();
        $entry['commit'] = str_repeat('e', 40);
        File::put($this->root.'/selected.json', json_encode([$this->repoName => $entry], JSON_THROW_ON_ERROR));
        $this->expectExceptionMessage('source commit');
        AdvisorCandidates::selected([$this->repoName]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/advisor-candidate-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
        config(['lab.certify.candidates' => $this->root.'/selected.json', 'lab.kit_site.root' => $this->root.'/site']);
    }

    protected function tearDown(): void
    {
        if (! $this->status()->isFailure() && ! $this->status()->isError()) {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        }
        parent::tearDown();
    }

    public function test_a_selected_composer_candidate_cannot_reuse_the_plain_showcase_host(): void
    {
        [$source, $head] = $this->showcase();
        $plain = $this->root.'/hosts/hosts/'.substr(hash('sha256', $head.'|advisor-http-v1'), 0, 20);
        File::ensureDirectoryExists($plain.'/vendor');
        File::put($plain.'/vendor/autoload.php', '<?php');
        File::put($plain.'/.advisor-host.json', json_encode(['dir' => $plain, 'commit' => $head, 'key' => basename($plain)], JSON_THROW_ON_ERROR));
        $candidate = $this->candidate();
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $candidate], JSON_THROW_ON_ERROR));
        $before = hash_file('sha256', $source.'/composer.json');

        $host = (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => $candidate['commit']]);

        $this->assertNotSame($plain, $host['dir'], 'The selected candidate must never reuse the plain host.');
        $this->assertSame($before, hash_file('sha256', $source.'/composer.json'));
        $this->assertFileDoesNotExist($source.'/vendor/autoload.php');
        $lock = json_decode(File::get($host['dir'].'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($candidate['commit'], $lock['packages'][0]['dist']['reference']);
        $this->assertSame(['particle-academy/advisor-fixture' => '^1.0'], json_decode(File::get($host['dir'].'/composer.json'), true)['require']);
        $this->assertSame($host, (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => $candidate['commit']]));
        $this->assertSame(realpath($host['dir'].'/vendor/particle-academy/advisor-fixture'), realpath($host['dir'].'/vendor/composer/../particle-academy/advisor-fixture'));
        $this->assertFalse(SafePaths::isLink($host['dir'].'/vendor/particle-academy/advisor-fixture', $host['dir'].'/vendor/particle-academy'));
    }

    public function test_conflicting_candidate_version_names_the_unchanged_showcase_constraint_without_running_code(): void
    {
        [$source] = $this->showcase('^2.0');
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $entry], JSON_THROW_ON_ERROR));
        $before = File::get($source.'/composer.json');
        try {
            (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => $entry['commit']]);
            $this->fail('An incompatible candidate must not be aliased into the showcase range.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('particle-academy/advisor-fixture', $e->getMessage());
            $this->assertStringContainsString('^2.0', $e->getMessage());
        }
        $this->assertSame($before, File::get($source.'/composer.json'));
        $this->assertFileDoesNotExist($source.'/vendor/autoload.php');
    }

    public function test_every_selected_package_commit_separates_the_cache_and_order_does_not(): void
    {
        $head = str_repeat('f', 40);
        $a = ['a' => ['name' => 'particle-academy/a', 'commit' => str_repeat('a', 40)]];
        $b = ['b' => ['name' => 'particle-academy/b', 'commit' => str_repeat('b', 40)]];
        $key = AdvisorHost::cacheKey($head, $a + $b);
        $this->assertSame($key, AdvisorHost::cacheKey($head, $b + $a));
        $this->assertNotSame($key, AdvisorHost::cacheKey($head, $a));
        $b['b']['commit'] = str_repeat('c', 40);
        $this->assertNotSame($key, AdvisorHost::cacheKey($head, $a + $b));
        $this->assertNotSame($key, AdvisorHost::cacheKey($head, []));
        $this->assertSame(substr(hash('sha256', $head.'|advisor-http-v1'), 0, 20), AdvisorHost::cacheKey($head, []));
    }

    public function test_the_installed_candidate_artifact_cannot_change_under_its_recorded_commit(): void
    {
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $entry], JSON_THROW_ON_ERROR));
        File::append($entry['path'].'/src/Subject.php', ' /* drift */');
        $this->expectExceptionMessage('artifact provenance');
        AdvisorCandidates::selected(['advisor-fixture']);
    }

    public function test_selected_names_with_different_commits_in_the_two_registries_refuse(): void
    {
        $a = $this->candidate();
        $b = $this->candidate(str_repeat('b', 40));
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $a], JSON_THROW_ON_ERROR));
        File::ensureDirectoryExists($this->root.'/site');
        File::put($this->root.'/site/candidates.json', json_encode(['advisor-fixture' => $b], JSON_THROW_ON_ERROR));
        $this->expectExceptionMessage('Conflicting advisor selections for advisor-fixture: commit differs.');
        AdvisorCandidates::selected(['advisor-fixture']);
    }

    public function test_byte_equal_selected_records_at_different_paths_merge_after_both_sources_are_verified(): void
    {
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode([$this->repoName => $entry], JSON_THROW_ON_ERROR));
        $single = AdvisorCandidates::selected([$this->repoName]);
        $site = $this->duplicateSiteRecord($entry);
        $merged = AdvisorCandidates::selected([$this->repoName]);
        $this->assertSame($single, $merged, 'The verified first record and every single-record field stay unchanged.');
        $this->assertNotSame($entry['path'], $site['path']);
        $this->assertCount(1, $merged);
    }

    public function test_a_duplicate_with_changed_source_bytes_is_verified_before_it_can_merge(): void
    {
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode([$this->repoName => $entry], JSON_THROW_ON_ERROR));
        $site = $this->duplicateSiteRecord($entry);
        File::append($site['path'].'/src/Subject.php', ' /* not the selected commit */');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('src/Subject.php');
        AdvisorCandidates::selected([$this->repoName]);
    }

    /** Pure identity defence is checked separately from the source verifier's own invariants. */
    public function test_verified_duplicate_identity_names_every_conflicting_field(): void
    {
        $merge = new ReflectionMethod(AdvisorCandidates::class, 'mergeVerified');
        $record = ['name' => $this->packageName, 'commit' => str_repeat('a', 40), 'version' => '1.2.0',
            'path' => '/fixture/first', 'kind' => 'composer', 'files' => ['src/Subject.php' => str_repeat('a', 64)]];
        $equal = array_replace($record, ['path' => '/fixture/second']);
        $this->assertSame([$this->repoName => $record], $merge->invoke(null, [], $this->repoName, $record));
        $this->assertSame([$this->repoName => $record], $merge->invoke(null, [$this->repoName => $record], $this->repoName, $equal));
        foreach (['name' => ['particle-academy/other-fixture', 'package'], 'commit' => [str_repeat('b', 40), 'commit'],
            'version' => ['1.3.0', 'version'], 'files' => [['src/Subject.php' => str_repeat('b', 64)], 'file bytes']] as $field => [$value, $label]) {
            $error = null;
            try {
                $merge->invoke(null, [$this->repoName => $record], $this->repoName, array_replace($equal, [$field => $value]));
            } catch (RuntimeException $failure) {
                $error = $failure;
            }
            $this->assertInstanceOf(RuntimeException::class, $error, 'Duplicate '.$field.' mismatch was accepted.');
            $this->assertSame('Conflicting advisor selections for advisor-fixture: '.$label.' differs.', $error->getMessage());
        }
    }

    private function duplicateSiteRecord(array $entry): array
    {
        $path = $this->root.'/duplicate-source';
        File::copyDirectory($entry['path'], $path);
        $site = ['name' => $entry['name'], 'kind' => 'composer', 'commit' => $entry['commit'], 'path' => $path, 'version' => $entry['version']];
        File::ensureDirectoryExists($this->root.'/site');
        File::put($this->root.'/site/candidates.json', json_encode([$this->repoName => $site], JSON_THROW_ON_ERROR));

        return $site;
    }

    public function test_only_a_committed_link_target_has_an_equivalent_plain_file_representation(): void
    {
        $entry = $this->candidate();
        $source = $this->root.'/sources/'.$this->repoName;
        File::put($source.'/GUIDE.md', "fixture guidance\n");
        File::put($source.'/ALIAS.md', 'GUIDE.md');
        File::put($source.'/REGULAR.md', 'GUIDE.md');
        $this->git($source, ['add', '--', 'GUIDE.md', 'REGULAR.md']);
        $blob = trim($this->git($source, ['hash-object', '-w', '--', 'ALIAS.md']));
        $this->git($source, ['update-index', '--add', '--cacheinfo', '120000,'.$blob.',ALIAS.md']);
        $this->git($source, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'committed link target']);
        $commit = trim($this->git($source, ['rev-parse', 'HEAD']));
        $files = ['ALIAS.md' => hash('sha256', 'GUIDE.md'), 'GUIDE.md' => hash_file('sha256', $source.'/GUIDE.md')];
        $links = AdvisorCandidates::assertSource($source, $source, $commit, $files);
        $this->assertSame(['ALIAS.md' => hash('sha256', 'GUIDE.md')], $links);
        $merge = new ReflectionMethod(AdvisorCandidates::class, 'mergeVerified');
        $record = ['name' => $this->packageName, 'commit' => $commit, 'version' => '1.2.0', 'path' => $source, 'files' => $files];
        $linked = array_replace($record, ['files' => array_replace($files, ['ALIAS.md' => hash('sha256', "fixture guidance\n")])]);
        $this->assertSame([$this->repoName => $linked], $merge->invoke(null, [$this->repoName => $linked], $this->repoName,
            $record, [$this->repoName => array_replace($linked['files'], $links)], array_replace($files, $links)));

        $archive = $this->root.'/linked-source.tar';
        $extracted = $this->root.'/linked-source';
        File::ensureDirectoryExists($extracted);
        $this->git($source, ['-c', 'core.autocrlf=false', '-c', 'core.eol=lf', '-c', 'core.attributesFile=', 'archive', '--format=tar', '--output='.$archive, $commit]);
        (new Process(['tar', '-xf', $archive, '-C', $extracted], $this->root, timeout: 30))->mustRun();
        $this->assertTrue(is_link($extracted.'/ALIAS.md'), 'The fixture must exercise a real Git symlink.');
        $walk = new ReflectionMethod(AdvisorCandidates::class, 'files');
        $this->assertSame($links, AdvisorCandidates::assertSource($extracted, $source, $commit, $walk->invoke(null, $extracted)));
        $actual = ['kind' => 'composer', 'name' => $entry['name'], 'path' => $extracted, 'commit' => $commit, 'version' => $entry['version']];
        File::put($this->root.'/selected.json', json_encode([$this->repoName => $actual], JSON_THROW_ON_ERROR));
        $single = AdvisorCandidates::selected([$this->repoName]);
        $plainFiles = $walk->invoke(null, $source);
        $linkedFiles = $single[$this->repoName]['files'];
        $this->assertSame(array_replace($plainFiles, AdvisorCandidates::assertSource($source, $source, $commit, $plainFiles)),
            array_replace($linkedFiles, AdvisorCandidates::assertSource($extracted, $source, $commit, $linkedFiles)));
        File::ensureDirectoryExists($this->root.'/site');
        File::put($this->root.'/site/candidates.json', json_encode([$this->repoName => array_replace($actual, ['path' => $source])], JSON_THROW_ON_ERROR));
        $this->assertSame($single, AdvisorCandidates::selected([$this->repoName]));
        $snapshot = AdvisorCandidates::snapshot($single, $this->root.'/verified-snapshot');
        $this->assertSame("fixture guidance\n", File::get($snapshot[$this->repoName]['path'].'/ALIAS.md'));
        $this->assertSame($single[$this->repoName]['files'], $snapshot[$this->repoName]['files']);

        unlink($extracted.'/REGULAR.md');
        rename($extracted.'/ALIAS.md', $extracted.'/REGULAR.md');
        $error = null;
        try {
            AdvisorCandidates::assertSource($extracted, $source, $commit, ['REGULAR.md' => hash('sha256', "fixture guidance\n")]);
        } catch (RuntimeException $failure) {
            $error = $failure;
        }
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame('Advisor candidate source link differs for REGULAR.md at '.$commit.'.', $error->getMessage());

        File::put($source.'/ALIAS.md', "GUIDE.md\n");
        foreach ([$files, array_replace($files, ['ALIAS.md' => hash_file('sha256', $source.'/ALIAS.md')])] as $index => $tampered) {
            $error = null;
            try {
                AdvisorCandidates::assertSource($source, $source, $commit, $tampered);
            } catch (RuntimeException $failure) {
                $error = $failure;
            }
            $this->assertInstanceOf(RuntimeException::class, $error);
            $this->assertSame('Advisor candidate source bytes '.($index === 0 ? 'changed during verification' : 'differ').' for ALIAS.md at '.$commit.'.', $error->getMessage());
        }
    }

    public function test_a_regular_committed_file_has_no_link_equivalence(): void
    {
        [$source, $commit] = $this->showcase();
        $this->assertSame([], AdvisorCandidates::assertSource($source, $source, $commit, ['composer.json' => hash_file('sha256', $source.'/composer.json')]));
    }

    public function test_a_site_kit_composer_candidate_is_verified_against_the_package_repository(): void
    {
        $entry = $this->siteKitCandidate();
        $this->assertDirectoryDoesNotExist($entry['path'].'/.git');

        $record = AdvisorCandidates::selected([$this->repoName])[$this->repoName];

        $this->assertSame($entry['commit'], $record['commit']);
        $this->assertSame('1.2.0', $record['version']);
        $this->assertArrayHasKey('src/Subject.php', $record['files']);
    }

    public function test_a_site_kit_composer_candidate_that_differs_from_its_commit_refuses(): void
    {
        $entry = $this->siteKitCandidate();
        File::append($entry['path'].'/src/Subject.php', ' /* drift */');
        $this->expectExceptionMessage('src/Subject.php');
        AdvisorCandidates::selected([$this->repoName]);
    }

    /** The website lane records a plain copy of the commit: kind composer, no Git metadata of its own. */
    private function siteKitCandidate(): array
    {
        $entry = $this->candidate();
        $entry = ['name' => $entry['name'], 'kind' => 'composer', 'commit' => $entry['commit'],
            'path' => $entry['path'], 'version' => $entry['version'], 'source' => 'github'];
        File::ensureDirectoryExists($this->root.'/site');
        File::put($this->root.'/site/candidates.json', json_encode([$this->repoName => $entry], JSON_THROW_ON_ERROR));

        return $entry;
    }

    public function test_lock_and_installed_references_must_each_equal_the_candidate_before_a_call(): void
    {
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $relative) {
            $host = $this->derived(basename($relative));
            $file = $host.'/'.$relative;
            $data = json_decode(File::get($file), true);
            $data['packages'][0]['dist']['reference'] = str_repeat('b', 40);
            File::put($file, json_encode($data, JSON_THROW_ON_ERROR));
            if ($relative === 'composer.lock') {
                $marker = json_decode(File::get($host.'/.advisor-host.json'), true);
                $marker['derived_lock_sha256'] = hash_file('sha256', $file);
                File::put($host.'/.advisor-host.json', json_encode($marker, JSON_THROW_ON_ERROR));
            }
            $this->assertRefusedBeforeCall($host, 'provenance');
        }
    }

    public function test_missing_metadata_and_missing_candidate_marker_refuse_before_a_call(): void
    {
        $host = $this->derived('missing-lock');
        File::delete($host.'/composer.lock');
        $this->assertRefusedBeforeCall($host, 'Missing advisor provenance');
        $host = $this->derived('missing-marker-candidates');
        $data = json_decode(File::get($host.'/.advisor-host.json'), true);
        unset($data['candidates']);
        File::put($host.'/.advisor-host.json', json_encode($data, JSON_THROW_ON_ERROR));
        $this->assertRefusedBeforeCall($host, 'cache identity');
    }

    public function test_loaded_code_must_come_from_the_isolated_candidate_copy(): void
    {
        $host = $this->derived('foreign-code');
        $records = AdvisorProvenance::installed($host);
        $path = $records['advisor-fixture']['path'].'/src/Subject.php';
        $this->assertRefusedBeforeCall($host, 'outside its selected install', 'require '.var_export($path, true).';');
    }

    public function test_modified_loaded_bytes_and_no_loaded_classes_refuse_before_a_call(): void
    {
        $host = $this->derived('drift');
        File::append($host.'/vendor/particle-academy/advisor-fixture/src/Subject.php', ' /* changed */');
        $this->assertRefusedBeforeCall($host, 'installed code bytes');
        $host = $this->derived('not-loaded');
        $this->assertRefusedBeforeCall($host, 'has not loaded', '');
    }

    public function test_loaded_candidate_proof_and_measured_usage_record_the_exact_commit(): void
    {
        $host = $this->derived('measured');
        $process = $this->runtime($host);
        $process->mustRun();
        $proof = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($this->candidateSha, $proof['particle-academy/advisor-fixture']['commit']);
        $this->assertNotEmpty($proof['particle-academy/advisor-fixture']['files']);
        $used = UsedPackages::projectUsage($host, ['particle-academy/advisor-fixture'])['used'];
        $this->assertSame($this->candidateSha, $used[0]['reference']);
        AdvisorProvenance::assertReceipt($host, $proof, $used);
        $used[0]['reference'] = str_repeat('b', 40);
        $this->expectExceptionMessage('Missing measured advisor candidate receipt');
        AdvisorProvenance::assertReceipt($host, $proof, $used);
    }

    public function test_a_missing_or_wrong_runtime_proof_cannot_be_credited_from_lock_metadata_alone(): void
    {
        $host = $this->derived('no-proof');
        $used = UsedPackages::projectUsage($host, ['particle-academy/advisor-fixture'])['used'];
        foreach ([[], ['particle-academy/advisor-fixture' => ['commit' => str_repeat('b', 40), 'files' => ['src/Subject.php' => 'wrong']]]] as $proof) {
            try {
                AdvisorProvenance::assertReceipt($host, $proof, $used);
                $this->fail('Missing measured loaded-code provenance must refuse credit.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Missing measured', $e->getMessage());
            }
        }
    }

    public function test_the_actual_cost_observer_checks_loaded_provenance_before_touching_the_budget_or_transport(): void
    {
        $host = $this->derived('observer');
        $program = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'require '.var_export(base_path('lanes/advisor/broker-observer.php'), true).';'
            .'$observer=new AdvisorBrokerObserver('.var_export($host, true).',"laravel",true);'
            .'$call=(new ReflectionClass(\\Prism\\Harness\\Subagents\\CallReservation::class))->newInstanceWithoutConstructor();'
            .'$run=(new ReflectionClass(\\Prism\\Harness\\Subagents\\RunContext::class))->newInstanceWithoutConstructor();'
            .'try{$observer->reserving($call,$run);exit(90);}catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(23);}';
        $env = AdvisorHost::environment($host, false);
        $env['ADVISOR_LAB_HOST'] = $host;
        $process = new Process([PHP_BINARY, '-r', $program], $host, $env, timeout: 30);
        $process->run();
        $this->assertSame(23, $process->getExitCode());
        $this->assertStringContainsString('has not loaded selected', $process->getErrorOutput());
        $this->assertFileDoesNotExist($host.'/calls.jsonl');
    }

    public function test_late_mlm_may_reach_the_ledger_without_manufacturing_loaded_code(): void
    {
        $this->packageName = 'particle-academy/fancy-mlm';
        $this->repoName = 'fancy-mlm-php';
        $host = $this->derived('late-mlm-before-call');
        $process = $this->lateMlmObserver($host);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertSame(1, json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['ledger_calls']);
        $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($host.'/candidate-provenance.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $this->assertSame([], $rows[0]['proof']);
        $this->assertSame([$this->packageName => $this->candidateSha], $rows[0]['deferred']);
        $this->assertFileDoesNotExist($host.'/calls.jsonl');
    }

    public function test_late_mlm_unloaded_bytes_are_checked_again_before_every_reservation(): void
    {
        $this->packageName = 'particle-academy/fancy-mlm';
        $this->repoName = 'fancy-mlm-php';
        $host = $this->derived('late-mlm-drift');
        $process = $this->lateMlmObserver($host, true);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertSame(1, json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['ledger_calls']);
        $this->assertSame(1, count(file($host.'/candidate-provenance.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)));
        $this->assertFileDoesNotExist($host.'/calls.jsonl');
    }

    public function test_an_unreviewed_late_mlm_alias_cannot_defer_early_loaded_code(): void
    {
        $this->packageName = 'particle-academy/fancy-mlm';
        $this->repoName = 'unreviewed-mlm';
        $host = $this->derived('unreviewed-late-mlm');
        $process = $this->lateMlmObserver($host);
        $process->run();
        $this->assertSame(23, $process->getExitCode());
        $this->assertStringContainsString('has not loaded selected '.$this->packageName, $process->getErrorOutput());
        $this->assertFileDoesNotExist($host.'/candidate-provenance.jsonl');
        $this->assertFileDoesNotExist($host.'/calls.jsonl');
    }

    public function test_an_unselected_plain_host_retains_its_existing_marker_and_has_no_candidate_receipt_requirement(): void
    {
        $host = $this->root.'/plain';
        File::ensureDirectoryExists($host);
        $head = str_repeat('f', 40);
        File::put($host.'/.advisor-host.json', json_encode(['commit' => $head, 'key' => AdvisorHost::cacheKey($head, [])], JSON_THROW_ON_ERROR));
        $this->assertSame([], AdvisorProvenance::installed($host));
        $this->assertSame([], AdvisorProvenance::loaded($host));
        AdvisorProvenance::assertReceipt($host, [], []);
    }

    public function test_the_advisor_job_persists_the_measured_candidate_and_the_gate_refuses_another_commit(): void
    {
        Queue::fake();
        $this->packageName = 'particle-academy/fancy-chat-php';
        $this->repoName = 'fancy-chat-php';
        $host = $this->derived('credit');
        $process = $this->runtime($host);
        $process->mustRun();
        $proof = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $used = UsedPackages::projectUsage($host, [$this->packageName])['used'];
        AdvisorProvenance::assertReceipt($host, $proof, $used);
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $row = $tests->approveAsAgent($row['id'], 'unit-test', 'Offline measured-provenance fixture; no paid authorization or calls.');
        $lanes = (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => AdvisorPlan::REFERENCE]]);
        $run = (new LabRuns)->runLane($lanes[0]['id'], reviewPolicy: 'checks');
        $laneId = $run['lanes'][0]['id'];
        $report = new KitSiteReport(LabTest::fromRow($row), Verdict::pass('Offline controlled provenance fixture.'),
            ['project_dir' => $host, 'loaded' => [$this->packageName], 'used_packages' => $used, 'candidate_provenance' => $proof],
            ['instrument' => AdvisorPlan::KIND], AdvisorPlan::KIND);
        $this->mock(AdvisorRunner::class, static fn ($mock) => $mock->shouldReceive('run')->once()->andReturn($report));
        (new RunLaneJob($laneId))->handle();
        $lane = DB::table('lab_lanes')->find($laneId);
        $this->assertSame('clean', $lane->status, (string) $lane->error);
        $this->assertSame($this->candidateSha, json_decode($lane->used, true)[0]['reference']);
        $good = (new LabCertification)->evaluate('fancy-chat-php', '0.6.0', $this->candidateSha);
        $bad = (new LabCertification)->evaluate('fancy-chat-php', '0.6.0', str_repeat('b', 40));
        $key = 'test-'.$row['id'];
        $this->assertSame([], array_values(array_filter($good['refusals'], static fn (string $r): bool => str_contains($r, $key.' '))));
        $this->assertNotSame([], array_values(array_filter($bad['refusals'], static fn (string $r): bool => str_contains($r, $key.' never run on '.str_repeat('b', 40)))));
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_capture_refuses_bad_install_provenance_before_exporting_a_key_or_starting_children(): void
    {
        $host = $this->derived('capture-preflight');
        File::delete($host.'/composer.lock');
        config(['advisor_lab.paid_approval' => 'q_fixture_no_model']);
        $this->expectExceptionMessage('Missing advisor provenance');
        (new AdvisorRunner)->capture(['dir' => $host, 'commit' => str_repeat('f', 40)], $this->root.'/never-started', true, 999999);
    }

    public function test_the_runner_rejects_an_unproven_capture_instead_of_writing_used_credit(): void
    {
        Queue::fake();
        $host = $this->derived('runner-receipt');
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $row = $tests->approveAsAgent($row['id'], 'unit-test', 'Offline refusal fixture.');
        $lanes = (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => AdvisorPlan::REFERENCE]]);
        $run = (new LabRuns)->runLane($lanes[0]['id'], reviewPolicy: 'checks');
        $laneId = $run['lanes'][0]['id'];
        $provider = \Mockery::mock(AdvisorHost::class);
        $provider->shouldReceive('ensure')->once()->andReturn(['dir' => $host, 'commit' => str_repeat('f', 40)]);
        config(['advisor_lab.paid_approval' => 'q_fixture_no_model', 'advisor_lab.approval_root' => $this->root.'/grants']);
        $runner = new class($provider) extends AdvisorRunner
        {
            public function capture(array $host, string $dir, bool $paid = false, ?int $laneId = null, ?int $timeout = null): array
            {
                File::put($dir.'/classes.log', "AdvisorFixture\\Subject\n");

                return ['errors' => [], 'turns' => [], 'cost_usd' => 0, 'paid_calls' => 0];
            }
        };
        $report = $runner->run($laneId, LabTest::fromRow($row));
        $this->assertFalse($report->isClean());
        $this->assertStringContainsString('Missing measured advisor candidate receipt', json_encode($report->toArray()));
        $this->assertArrayNotHasKey('used_packages', $report->detail);
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_installed_distribution_bytes_need_the_claimed_git_source_commit(): void
    {
        [$source, $commit] = $this->showcase();
        AdvisorCandidates::assertSource($source, $source, $commit, ['composer.json', 'composer.lock']);
        File::append($source.'/composer.json', "\n ");
        $this->expectExceptionMessage('source bytes differ');
        AdvisorCandidates::assertSource($source, $source, $commit, ['composer.json']);
    }

    public function test_an_untracked_or_missing_source_commit_cannot_attest_installed_code(): void
    {
        [$source, $commit] = $this->showcase();
        File::put($source.'/extra.php', '<?php /* untracked code */');
        try {
            AdvisorCandidates::assertSource($source, $source, $commit, ['extra.php']);
            $this->fail('Untracked installed code cannot be credited to a commit.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('source provenance is missing', $e->getMessage());
        }
        $this->expectExceptionMessage('source commit');
        AdvisorCandidates::assertSource($source, $source, str_repeat('e', 40), ['composer.json']);
    }

    public function test_a_cached_candidate_host_cannot_change_its_showcase_constraints_before_a_call(): void
    {
        $host = $this->derived('constraints');
        File::put($host.'/composer.json', '{"require":{}}');
        $this->assertRefusedBeforeCall($host, 'manifest or constraints changed');
    }

    public function test_a_provenance_receipt_write_failure_refuses_before_the_budget_or_transport(): void
    {
        $host = $this->derived('receipt-write');
        File::ensureDirectoryExists($host.'/candidate-provenance.jsonl');
        $program = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'require '.var_export($host.'/vendor/particle-academy/advisor-fixture/src/Subject.php', true).';'
            .'require '.var_export(base_path('lanes/advisor/broker-observer.php'), true).';'
            .'$observer=new AdvisorBrokerObserver('.var_export($host, true).',"laravel",true);'
            .'$call=(new ReflectionClass(\\Prism\\Harness\\Subagents\\CallReservation::class))->newInstanceWithoutConstructor();'
            .'$run=(new ReflectionClass(\\Prism\\Harness\\Subagents\\RunContext::class))->newInstanceWithoutConstructor();'
            .'try{$observer->reserving($call,$run);exit(90);}catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(23);}';
        $env = AdvisorHost::environment($host, false);
        $env['ADVISOR_LAB_HOST'] = $host;
        $process = new Process([PHP_BINARY, '-d', 'display_errors=0', '-r', $program], $host, $env, timeout: 30);
        $process->run();
        $this->assertSame(23, $process->getExitCode());
        $this->assertStringContainsString('Cannot preserve advisor loaded-code provenance', $process->getErrorOutput());
        $this->assertFileDoesNotExist($host.'/calls.jsonl');
    }

    public function test_loaded_path_containment_uses_the_platform_case_rules_and_a_directory_boundary(): void
    {
        $method = new ReflectionMethod(AdvisorProvenance::class, 'within');
        $this->assertFalse($method->invoke(null, '/tmp/root-other/Subject.php', '/tmp/root'));
        $this->assertSame(DIRECTORY_SEPARATOR === '\\', $method->invoke(null, '/tmp/Root/Subject.php', '/tmp/root'));
    }

    public function test_no_explicit_selection_is_plain_even_with_stale_and_irrelevant_installed_candidates(): void
    {
        $good = $this->candidate();
        File::put($this->root.'/selected.json', json_encode([
            'advisor-fixture' => $good,
            'stale-fixture' => ['kind' => 'host-path', 'name' => 'particle-academy/stale-fixture', 'commit' => str_repeat('c', 40), 'path' => $this->root.'/missing', 'artifact' => 'stale'],
            'unused-fixture' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/unused-fixture', 'commit' => str_repeat('d', 40)],
        ], JSON_THROW_ON_ERROR));
        try {
            $actual = AdvisorCandidates::selected();
        } catch (\Throwable $e) {
            $this->fail('Unselected candidates must not block the plain host: '.$e->getMessage());
        }
        $this->assertSame([], $actual);
        [$source, $head] = $this->showcase();
        $plain = $this->root.'/hosts/hosts/'.AdvisorHost::cacheKey($head, []);
        File::ensureDirectoryExists($plain.'/vendor');
        File::put($plain.'/vendor/autoload.php', '<?php');
        $marker = ['dir' => $plain, 'commit' => $head, 'key' => basename($plain)];
        File::put($plain.'/.advisor-host.json', json_encode($marker, JSON_THROW_ON_ERROR));
        $this->assertSame($marker, (new AdvisorHost($source, $this->root.'/hosts'))->ensure());
        $this->assertSame(['advisor-fixture', 'stale-fixture', 'unused-fixture'], array_column(AdvisorCandidates::notSelected([]), 'repo'));
        $this->assertSame([false, false, false], array_column(AdvisorCandidates::notSelected([]), 'selected'));
    }

    public function test_explicit_selection_ignores_stale_and_unused_candidates_and_names_missing_selections(): void
    {
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode([
            'advisor-fixture' => $entry,
            'stale-fixture' => ['kind' => 'host-path', 'name' => 'particle-academy/stale-fixture', 'commit' => str_repeat('c', 40), 'path' => $this->root.'/missing', 'artifact' => 'stale'],
            'unused-fixture' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/unused-fixture', 'commit' => str_repeat('d', 40)],
        ], JSON_THROW_ON_ERROR));
        try {
            $selected = AdvisorCandidates::selected(['advisor-fixture']);
        } catch (\Throwable $e) {
            $this->fail('Only the explicit candidate may be verified: '.$e->getMessage());
        }
        $this->assertSame(['advisor-fixture'], array_keys($selected));
        $this->assertSame($entry['commit'], $selected['advisor-fixture']['commit']);
        $this->expectExceptionMessage('Requested advisor candidate not-installed is not installed');
        AdvisorCandidates::selected(['not-installed']);
    }

    public function test_failed_host_preparation_does_not_consume_the_one_owner_approval(): void
    {
        Queue::fake();
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $row = $tests->approveAsAgent($row['id'], 'unit-test', 'Offline host failure fixture.');
        $lanes = (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => AdvisorPlan::REFERENCE]]);
        $run = (new LabRuns)->runLane($lanes[0]['id'], reviewPolicy: 'checks');
        $provider = \Mockery::mock(AdvisorHost::class);
        $provider->shouldReceive('ensure')->once()->andThrow(new RuntimeException('controlled host build failure'));
        config(['advisor_lab.paid_approval' => 'q_fixture_host_failure', 'advisor_lab.approval_root' => $this->root.'/grants']);
        $report = (new AdvisorRunner($provider))->run($run['lanes'][0]['id'], LabTest::fromRow($row));
        $this->assertFalse($report->isClean());
        $this->assertStringContainsString('controlled host build failure', json_encode($report->toArray()));
        $this->assertSame([], File::exists($this->root.'/grants') ? File::files($this->root.'/grants') : [], 'A host build failure must not consume the approval.');
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_advisor_candidate_names_are_explicit_repeatable_cli_options(): void
    {
        $command = Artisan::all()['lab:run'];
        $this->assertTrue($command->getDefinition()->hasOption('candidate'), 'lab:run must expose explicit --candidate selection.');
        $this->assertTrue($command->getDefinition()->getOption('candidate')->isArray());
    }

    public function test_candidate_update_keeps_an_already_satisfying_shared_dependency_locked(): void
    {
        [$source, $entry] = $this->showcaseWithShared('^1.0');
        try {
            $host = (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => $entry['commit']]);
        } catch (\Throwable $e) {
            $this->fail('A satisfying dependency must stay locked in a successful host: '.$e->getMessage());
        }
        $derived = json_decode(File::get($host['dir'].'/composer.lock'), true);
        $actual = array_values(array_filter($derived['packages'], static fn (array $p): bool => $p['name'] === 'fixture/shared'));
        $this->assertSame('1.0.0', $actual[0]['version'], 'The candidate already accepts the locked version; no unrelated update is needed.');
        $diff = json_decode(File::get($host['dir'].'/advisor-lock-diff.json'), true);
        $this->assertSame(['particle-academy/advisor-fixture'], array_column($diff, 'name'));
    }

    public function test_a_strictly_required_dependency_change_has_a_real_failed_old_state_solver_proof(): void
    {
        [$source, $entry] = $this->showcaseWithShared('^2.0');
        $host = (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => $entry['commit']]);
        $diff = json_decode(File::get($host['dir'].'/advisor-lock-diff.json'), true);
        $this->assertSame(['fixture/shared', 'particle-academy/advisor-fixture'], array_column($diff, 'name'));
        $this->assertSame('1.0.0', $diff[0]['before']['package']['version']);
        $this->assertSame('2.0.0', $diff[0]['after']['package']['version']);
        $this->assertStringContainsString('original state conflicts', $diff[0]['reason']);
        $log = File::get($host['dir'].'/lock-proofs/'.hash('sha256', 'fixture/shared').'/solve.log');
        $this->assertStringContainsString('Your requirements could not be resolved', $log);
        $this->assertStringContainsString('fixture/shared ^2.0', $log);
    }

    public function test_a_selected_candidate_absent_from_the_showcase_lock_refuses_before_composer(): void
    {
        [$source] = $this->showcase();
        $this->packageName = 'particle-academy/not-in-showcase';
        $this->repoName = 'not-in-showcase';
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode(['not-in-showcase' => $entry], JSON_THROW_ON_ERROR));
        try {
            (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['not-in-showcase' => $entry['commit']]);
            $this->fail('A selected unused package must be refused, not added to the host.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('particle-academy/not-in-showcase is not in the showcase runtime lock', $e->getMessage());
        }
        $this->assertFileDoesNotExist($source.'/vendor/autoload.php');
    }

    public function test_named_repository_lists_stay_lists_in_candidate_and_old_state_solves(): void
    {
        [$source, $entry] = $this->showcaseWithShared('^2.0');
        $manifest = json_decode(File::get($source.'/composer.json'), true);
        $original = [['name' => 'shared'] + $manifest['repositories']['shared'], ['packagist.org' => false]];
        $manifest['repositories'] = $original;
        File::put($source.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->git($source, ['add', '--', 'composer.json']);
        $this->git($source, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'ordered named repository list']);
        try {
            $host = (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => $entry['commit']]);
        } catch (RuntimeException $e) {
            $this->fail('Composer must accept the unchanged named repository list in both solves: '.$e->getMessage());
        }
        $derived = json_decode(File::get($host['dir'].'/composer.json'), true);
        $this->assertTrue(array_is_list($derived['repositories']));
        $this->assertSame($original, array_slice($derived['repositories'], 1));
        $probe = $host['dir'].'/lock-proofs/'.hash('sha256', 'fixture/shared');
        $constrained = json_decode(File::get($probe.'/composer.json'), true);
        $this->assertTrue(array_is_list($constrained['repositories']));
        $this->assertSame($original, array_slice($constrained['repositories'], 2));
        $this->assertSame(2, json_decode(File::get($probe.'/solve.json'), true)['native_exit']);
        $this->assertSame($original, json_decode(File::get($source.'/composer.json'), true)['repositories']);
        $this->assertFileDoesNotExist($source.'/vendor/autoload.php');
    }

    public function test_candidate_changes_after_run_selection_refuse_instead_of_silently_using_another_commit(): void
    {
        [$source] = $this->showcase();
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $entry], JSON_THROW_ON_ERROR));
        $this->expectExceptionMessage('changed after this run selected');
        (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => str_repeat('b', 40)]);
    }

    public function test_cli_missing_selection_refuses_before_creating_a_run_or_touching_spend(): void
    {
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $tests->approveAsAgent($row['id'], 'unit-test', 'Offline CLI refusal.');
        $this->artisan('lab:run', ['tests' => [$row['slug']], '--candidate' => ['not-installed'], '--review-policy' => 'checks'])->assertExitCode(1);
        $this->assertSame(0, DB::table('lab_runs')->count());
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_cli_selection_reaches_the_queued_run_and_no_option_stays_plain(): void
    {
        Queue::fake();
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $entry], JSON_THROW_ON_ERROR));
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $tests->approveAsAgent($row['id'], 'unit-test', 'Offline CLI selection.');
        $this->artisan('lab:run', ['tests' => [$row['slug']], '--candidate' => ['advisor-fixture', 'advisor-fixture'], '--review-policy' => 'checks'])->assertExitCode(1);
        $stored = DB::table('lab_runs')->first();
        $this->assertIsString($stored->advisor_candidates, 'CLI selection must persist before its JSON is decoded.');
        $this->assertSame(['advisor-fixture' => $entry['commit']], json_decode($stored->advisor_candidates, true));
        $plain = (new LabRuns)->queue($row['id'], null, '', 'checks');
        $this->assertSame([], $plain['advisor_candidates']);
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_selection_is_rejected_for_non_advisor_tests_before_a_run_is_allocated(): void
    {
        Queue::fake();
        $tests = new LabTests;
        $row = DB::table('lab_tests')->where('kind', '!=', 'advisor')->where('status', 'approved')->first();
        $this->assertNotNull($row);
        try {
            (new LabRuns)->queue($row->id, null, '', 'model', ['advisor-fixture']);
            $this->fail('Advisor selection cannot silently affect another instrument.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('only for advisor', $e->getMessage());
        }
        $this->assertSame(0, DB::table('lab_runs')->count());
    }

    public function test_runner_verifies_host_before_claim_then_records_selection_diff_and_unselected_inventory(): void
    {
        Queue::fake();
        $host = $this->derived('runner-selection');
        $runtime = $this->runtime($host);
        $runtime->mustRun();
        $proof = json_decode($runtime->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $registry = json_decode(File::get($this->root.'/selected.json'), true);
        $registry['unused-fixture'] = ['kind' => 'host-path', 'name' => 'particle-academy/unused-fixture', 'commit' => str_repeat('d', 40), 'path' => 'missing'];
        File::put($this->root.'/selected.json', json_encode($registry, JSON_THROW_ON_ERROR));
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $row = $tests->approveAsAgent($row['id'], 'unit-test', 'Offline fake capture; not an official paid result.');
        $run = (new LabRuns)->queue($row['id'], null, '', 'checks', ['advisor-fixture']);
        $laneId = $run['lanes'][0]['id'];
        $diff = [['name' => $this->packageName, 'reason' => 'selected candidate fixture']];
        File::put($host.'/advisor-lock-diff.json', json_encode($diff, JSON_THROW_ON_ERROR));
        $marker = json_decode(File::get($host.'/.advisor-host.json'), true);
        $marker['lock_diff_sha256'] = hash_file('sha256', $host.'/advisor-lock-diff.json');
        File::put($host.'/.advisor-host.json', json_encode($marker, JSON_THROW_ON_ERROR));
        config(['advisor_lab.paid_approval' => 'q_fixture_order', 'advisor_lab.approval_root' => $this->root.'/grants']);
        $provider = \Mockery::mock(AdvisorHost::class);
        $provider->shouldReceive('ensure')->once()->with(\Mockery::type('callable'), ['advisor-fixture' => $this->candidateSha])
            ->andReturnUsing(function () use ($host): array {
                $this->assertDirectoryDoesNotExist($this->root.'/grants', 'Host preparation must precede consuming the owner grant.');

                return ['dir' => $host, 'commit' => str_repeat('f', 40)];
            });
        $runner = new class($provider, $proof) extends AdvisorRunner
        {
            public function __construct(AdvisorHost $host, private readonly array $proof)
            {
                parent::__construct($host);
            }

            public function capture(array $host, string $dir, bool $paid = false, ?int $laneId = null, ?int $timeout = null): array
            {
                AdvisorPaidGrant::assertForRun((int) DB::table('lab_lanes')->where('id', $laneId)->value('run_id'));
                File::put($dir.'/simulated-paid-step', 'fake only; no provider transport');
                File::put($dir.'/classes.log', "AdvisorFixture\\Subject\n");

                return ['errors' => [], 'turns' => [], 'cost_usd' => 0, 'paid_calls' => 0, 'candidate_provenance' => $this->proof];
            }
        };
        $report = $runner->run($laneId, LabTest::fromRow($row));
        $this->assertSame(['advisor-fixture' => $this->candidateSha], $report->detail['candidate_selection']);
        $this->assertSame($diff, $report->detail['lock_diff']);
        $this->assertSame([], $report->detail['showcase_audit']['advisories']);
        $this->assertSame(['unused-fixture'], array_column($report->detail['not_selected_candidates'], 'repo'));
        $this->assertSame([false], array_column($report->detail['not_selected_candidates'], 'selected'));
        $this->assertFileExists($report->detail['run_dir'].'/simulated-paid-step');
        $this->assertSame($this->candidateSha, $report->detail['used_packages'][0]['reference']);
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_necessity_probe_distinguishes_a_satisfying_old_state_from_a_solver_process_error(): void
    {
        [$source, $entry] = $this->showcaseWithShared('^1.0');
        $host = (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => $entry['commit']]);
        $before = json_decode(File::get($host['dir'].'/showcase-composer.lock'), true);
        $old = array_values(array_filter($before['packages'], static fn (array $p): bool => $p['name'] === 'fixture/shared'))[0];
        $method = new ReflectionMethod(AdvisorHost::class, 'requiresChange');
        $this->assertFalse($method->invoke(new AdvisorHost, $host['dir'], AdvisorProvenance::installed($host['dir']), 'fixture/shared', $old));
        // PHP tries to open "update" as a script and exits1. An execution error
        // is never dependency-conflict evidence and must not allow movement.
        config(['lab.kit_site.composer' => PHP_BINARY]);
        $this->expectExceptionMessage('Cannot prove the advisor needs a lock change');
        $method->invoke(new AdvisorHost, $host['dir'], AdvisorProvenance::installed($host['dir']), 'fixture/shared', $old);
    }

    public function test_lock_delta_rejects_unrelated_or_dev_packages_even_if_a_probe_would_fail(): void
    {
        $candidate = ['name' => 'particle-academy/advisor-fixture', 'version' => '1.2.0'];
        foreach (['packages', 'packages-dev'] as $scope) {
            $old = ['packages' => [], 'packages-dev' => []];
            $old[$scope] = [['name' => 'fixture/unrelated', 'version' => '1.0.0']];
            $new = ['packages' => [$candidate], 'packages-dev' => []];
            $new[$scope][] = ['name' => 'fixture/unrelated', 'version' => '2.0.0'];
            try {
                AdvisorLockChanges::verify($old, $new, [['name' => $candidate['name']]], static fn (): bool => true);
                $this->fail('A failed solver probe does not excuse an unrelated lock move.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Unrelated advisor lock change: fixture/unrelated', $e->getMessage());
            }
        }
    }

    public function test_lock_provenance_receipts_cannot_be_changed_after_the_host_build(): void
    {
        foreach (['showcase-composer.lock', 'advisor-lock-diff.json', 'advisor-showcase-audit.json'] as $file) {
            $host = $this->derived('diff-'.basename($file));
            File::append($host.'/'.$file, "\n ");
            $this->assertRefusedBeforeCall($host, 'lock difference');
        }
    }

    public function test_lock_delta_refuses_unrelated_moves_even_inside_the_candidate_dependency_graph(): void
    {
        $this->assertTrue(class_exists(AdvisorLockChanges::class), 'Candidate host needs an enforced lock-delta policy.');
        $candidate = ['name' => 'particle-academy/advisor-fixture', 'version' => '1.2.0', 'require' => ['fixture/shared' => '^1.0']];
        $before = ['packages' => [['name' => 'fixture/shared', 'version' => '1.0.0']], 'packages-dev' => []];
        $after = ['packages' => [$candidate, ['name' => 'fixture/shared', 'version' => '1.1.0']], 'packages-dev' => []];
        $this->expectExceptionMessage('Unnecessary advisor lock change: fixture/shared');
        AdvisorLockChanges::verify($before, $after, ['advisor-fixture' => ['name' => $candidate['name']]], static fn (): bool => false);
    }

    public function test_a_verified_advisory_block_can_explain_an_otherwise_unrelated_runtime_update(): void
    {
        $candidate = ['name' => $this->packageName, 'version' => '1.2.0'];
        $before = ['packages' => [['name' => 'fixture/security', 'version' => '1.0.0']]];
        $after = ['packages' => [$candidate, ['name' => 'fixture/security', 'version' => '1.0.1']]];
        $calls = [];
        try {
            $diff = AdvisorLockChanges::verify($before, $after, [['name' => $this->packageName]],
                static function (string $name, ?array $old, array $ids = []) use (&$calls): bool {
                    $calls[] = [$name, $old['version'], $ids];

                    return $ids === ['PKSA-test-block-one'];
                }, ['fixture/security' => ['PKSA-test-block-one']]);
        } catch (RuntimeException $e) {
            $this->fail('An actual advisory-block proof must explain the security update: '.$e->getMessage());
        }
        $this->assertSame([['fixture/security', '1.0.0', ['PKSA-test-block-one']]], $calls);
        $this->assertSame(['fixture/security', $this->packageName], array_column($diff, 'name'));
        $this->assertSame(['PKSA-test-block-one'], $diff[0]['advisory_ids']);
        $this->assertStringContainsString('advisory block', $diff[0]['reason']);
    }

    public function test_an_audit_finding_without_a_solver_block_does_not_excuse_lock_drift(): void
    {
        $before = ['packages' => [['name' => 'fixture/security', 'version' => '1.0.0']]];
        $after = ['packages' => [['name' => 'fixture/security', 'version' => '1.0.1']]];
        $this->expectExceptionMessage('Unnecessary advisor lock change: fixture/security');
        AdvisorLockChanges::verify($before, $after, [['name' => $this->packageName]], static fn (): bool => false,
            ['fixture/security' => ['PKSA-test-block-one']]);
    }

    public function test_a_security_fix_dependency_needs_its_own_failed_old_state_solve(): void
    {
        $security = ['name' => 'fixture/security', 'version' => '1.0.1', 'require' => ['fixture/helper' => '^2.0']];
        $before = ['packages' => [['name' => 'fixture/security', 'version' => '1.0.0'], ['name' => 'fixture/helper', 'version' => '1.0.0']]];
        $after = ['packages' => [$security, ['name' => 'fixture/helper', 'version' => '2.0.0']]];
        $proofs = [];
        try {
            $diff = AdvisorLockChanges::verify($before, $after, [['name' => $this->packageName]],
                static function (string $name, ?array $old, array $ids = []) use (&$proofs): bool {
                    $proofs[$name] = $ids;

                    return true;
                }, ['fixture/security' => ['PKSA-test-block-one']]);
        } catch (RuntimeException $e) {
            $this->fail('A required dependency of a proven security fix must be allowed: '.$e->getMessage());
        }
        $this->assertSame(['fixture/helper', 'fixture/security'], array_column($diff, 'name'));
        $this->assertSame([], $proofs['fixture/helper']);
        $this->assertSame(['PKSA-test-block-one'], $proofs['fixture/security']);
        $this->assertStringContainsString('advisory fix dependency', $diff[0]['reason']);
        $this->expectExceptionMessage('Unnecessary advisor lock change: fixture/helper');
        AdvisorLockChanges::verify($before, $after, [['name' => $this->packageName]],
            static fn (string $name): bool => $name !== 'fixture/helper', ['fixture/security' => ['PKSA-test-block-one']]);
    }

    public function test_an_unchanged_or_unproven_advisory_root_cannot_license_a_dependency_update(): void
    {
        $security = ['name' => 'fixture/security', 'version' => '1.0.0', 'require' => ['fixture/helper' => '^1.0']];
        $before = ['packages' => [$security, ['name' => 'fixture/helper', 'version' => '1.0.0']]];
        $after = ['packages' => [$security, ['name' => 'fixture/helper', 'version' => '1.1.0']]];
        $this->expectExceptionMessage('Unrelated advisor lock change: fixture/helper');
        AdvisorLockChanges::verify($before, $after, [['name' => $this->packageName]], static fn (): bool => true,
            ['fixture/security' => ['PKSA-test-block-one']]);
    }

    public function test_advisory_findings_cannot_authorize_changes_to_dev_packages(): void
    {
        $before = ['packages-dev' => [['name' => 'fixture/security', 'version' => '1.0.0']]];
        $after = ['packages-dev' => [['name' => 'fixture/security', 'version' => '1.0.1']]];
        $this->expectExceptionMessage('Unrelated advisor lock change: fixture/security');
        AdvisorLockChanges::verify($before, $after, [['name' => $this->packageName]], static fn (): bool => true,
            ['fixture/security' => ['PKSA-test-block-one']]);
    }

    public function test_an_advisory_probe_requires_its_specific_block_not_an_unrelated_solver_error(): void
    {
        $host = $this->root.'/probe';
        $probe = $host.'/lock-proofs/'.hash('sha256', 'fixture/security');
        File::ensureDirectoryExists($probe);
        File::put($host.'/composer.json', '{"require":{"fixture/security":"^1.0"}}');
        File::put($host.'/composer.lock', '{"packages":[]}');
        config(['lab.kit_site.composer' => PHP_BINARY]);
        $method = new ReflectionMethod(AdvisorHost::class, 'requiresChange');
        $old = ['name' => 'fixture/security', 'version' => '1.0.0'];
        $prefix = 'Your requirements could not be resolved to an installable set of packages. ';
        foreach ([$prefix.'An unrelated package conflicts.', $prefix.'PKSA-test-block-one conflicts with another constraint.',
            $prefix.'Affected by security advisories (PKSA-different-block).',
            $prefix.'Another constraint names PKSA-test-block-one. Affected by security advisories (PKSA-different-block).'] as $output) {
            File::put($probe.'/update', '<?php fwrite(STDERR, '.var_export($output, true).'); exit(2);');
            $this->assertFalse($method->invoke(new AdvisorHost, $host, [['name' => $this->packageName]], 'fixture/security', $old, ['PKSA-test-block-one']), $output);
        }
        File::put($probe.'/update', '<?php fwrite(STDERR, '.var_export($prefix.'These were not loaded, because they are affected by security advisories (PKSA-test-block-one).', true).'); exit(2);');
        $this->assertTrue($method->invoke(new AdvisorHost, $host, [['name' => $this->packageName]], 'fixture/security', $old, ['PKSA-test-block-one']));
        $proof = json_decode(File::get($probe.'/solve.json'), true);
        $this->assertSame(['PKSA-test-block-one'], $proof['advisory_ids']);
        $this->assertTrue($proof['advisory_block']);
    }

    public function test_the_original_showcase_audit_is_saved_without_relaxing_its_policy(): void
    {
        [$source] = $this->showcase();
        $manifest = json_decode(File::get($source.'/composer.json'), true);
        $manifest['config']['audit'] = ['block-insecure' => true];
        File::put($source.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->git($source, ['add', '--', 'composer.json']);
        $this->git($source, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'retain advisory blocking']);
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $entry], JSON_THROW_ON_ERROR));
        $host = (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, ['advisor-fixture' => $entry['commit']]);
        $this->assertFileExists($host['dir'].'/advisor-showcase-audit.json');
        $audit = json_decode(File::get($host['dir'].'/advisor-showcase-audit.json'), true);
        $this->assertSame([], $audit['advisories']);
        $this->assertSame($host['showcase_lock_sha256'], $audit['locked_sha256']);
        $this->assertSame(hash_file('sha256', $host['dir'].'/advisor-showcase-audit.json'), $host['showcase_audit_sha256']);
        $this->assertSame($manifest['config'], json_decode(File::get($host['dir'].'/composer.json'), true)['config']);
    }

    public function test_malformed_or_inconsistent_audit_results_refuse_without_a_candidate_solve(): void
    {
        $host = $this->root.'/audit-failures';
        File::ensureDirectoryExists($host);
        File::put($host.'/showcase-composer.lock', '{"packages":[]}');
        config(['lab.kit_site.composer' => PHP_BINARY]);
        $method = new ReflectionMethod(AdvisorHost::class, 'audit');
        $entry = ['advisoryId' => 'PKSA-test-block-one', 'packageName' => 'fixture/security'];
        $cases = [[0, ['advisories' => ['fixture/security' => [$entry]]]], [1, ['advisories' => []]],
            [1, ['advisories' => ['fixture/security' => null]]], [1, ['advisories' => ['fixture/security' => ['bad-entry']]]],
            [1, ['advisories' => ['fixture/security' => [['advisoryId' => 'PKSA-test-block-one', 'packageName' => 'fixture/other']]]]],
            [1, ['advisories' => ['fixture/security' => [['advisoryId' => 'not-an-id', 'packageName' => 'fixture/security']]]]],
            [1, ['errors' => ['audit service unavailable']]]];
        foreach ($cases as [$exit, $result]) {
            File::put($host.'/audit', '<?php echo '.var_export(json_encode($result, JSON_THROW_ON_ERROR), true).'; exit('.$exit.');');
            $refused = false;
            try {
                $method->invoke(new AdvisorHost, $host);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('audit', $e->getMessage());
                $refused = true;
            }
            $this->assertTrue($refused, 'Invalid original audit evidence cannot permit candidate resolution.');
            $this->assertFileDoesNotExist($host.'/advisor-showcase-audit.json');
            $this->assertFileDoesNotExist($host.'/vendor/autoload.php');
        }
    }

    public function test_a_changed_original_audit_refuses_before_any_paid_call(): void
    {
        $host = $this->derived('changed-audit');
        File::put($host.'/advisor-showcase-audit.json', '{"advisories":{"fixture/unrelated":["made-up"]}}');
        $this->assertRefusedBeforeCall($host, 'lock difference');
    }

    public function test_a_queued_advisor_run_persists_only_explicit_candidate_commits(): void
    {
        Queue::fake();
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $entry], JSON_THROW_ON_ERROR));
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $row = $tests->approveAsAgent($row['id'], 'unit-test', 'Offline selection persistence fixture.');
        (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => AdvisorPlan::REFERENCE]]);
        $run = (new LabRuns)->queue($row['id'], null, '', 'checks', ['advisor-fixture']);
        $stored = DB::table('lab_runs')->find($run['id']);
        $this->assertSame(['advisor-fixture' => $entry['commit']], json_decode($stored->advisor_candidates ?? '[]', true));
    }

    public function test_three_selected_candidates_are_installed_snapshotted_and_each_required_before_a_paid_call(): void
    {
        Queue::fake();
        [$source] = $this->showcase();
        $registry = [];
        $manifest = json_decode(File::get($source.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(File::get($source.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $manifest['require'] = [];
        $lock['packages'] = [];
        foreach (['one' => 'a', 'two' => 'b', 'three' => 'c'] as $suffix => $hex) {
            $this->repoName = 'advisor-'.$suffix;
            $this->packageName = 'particle-academy/'.$this->repoName;
            $entry = $this->candidate(str_repeat($hex, 40));
            $package = json_decode(File::get($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            $package['autoload']['psr-4'] = ['Advisor'.ucfirst($suffix).'\\' => 'src/'];
            File::put($entry['path'].'/composer.json', json_encode($package, JSON_THROW_ON_ERROR));
            File::put($entry['path'].'/src/Subject.php', '<?php namespace Advisor'.ucfirst($suffix).'; final class Subject {}');
            $entry = $this->attest($entry, 'three candidate '.$suffix);
            $registry[$this->repoName] = $entry;
            $manifest['require'][$entry['name']] = '^1.0';
            $lock['packages'][] = ['name' => $entry['name'], 'version' => '1.0.0', 'type' => 'library',
                'dist' => ['type' => 'zip', 'url' => 'https://fixture.invalid/never-download.zip', 'reference' => str_repeat('d', 40)]];
        }
        File::put($this->root.'/selected.json', json_encode($registry, JSON_THROW_ON_ERROR));
        File::put($source.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        File::put($source.'/composer.lock', json_encode($lock, JSON_THROW_ON_ERROR));
        $this->git($source, ['add', '--', 'composer.json', 'composer.lock']);
        $this->git($source, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'three candidate baseline']);
        $selection = array_map(static fn (array $entry): string => $entry['commit'], $registry);
        ksort($selection);
        $host = (new AdvisorHost($source, $this->root.'/hosts'))->ensure(null, $selection);
        $this->assertSame($selection, array_map(static fn (array $entry): string => $entry['commit'], AdvisorProvenance::installed($host['dir'])));
        $this->assertSame(3, count(json_decode(File::get($host['dir'].'/advisor-lock-diff.json'), true, flags: JSON_THROW_ON_ERROR)));
        $loads = [];
        foreach ($registry as $repo => $entry) {
            $loads[$repo] = 'require '.var_export($host['dir'].'/vendor/'.$entry['name'].'/src/Subject.php', true).';';
        }
        foreach ($registry as $missing => $entry) {
            $program = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
                .'require '.var_export(base_path('lanes/advisor/broker-observer.php'), true).';'
                .implode('', array_diff_key($loads, [$missing => true]))
                .'$observer=new AdvisorBrokerObserver('.var_export($host['dir'], true).',"laravel",true);'
                .'$call=(new ReflectionClass(\\Prism\\Harness\\Subagents\\CallReservation::class))->newInstanceWithoutConstructor();'
                .'$run=(new ReflectionClass(\\Prism\\Harness\\Subagents\\RunContext::class))->newInstanceWithoutConstructor();'
                .'try{$observer->reserving($call,$run);exit(90);}catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(23);}';
            $env = AdvisorHost::environment($host['dir'], false);
            $env['ADVISOR_LAB_HOST'] = $host['dir'];
            $process = new Process([PHP_BINARY, '-r', $program], $host['dir'], $env, timeout: 30);
            $process->run();
            $this->assertSame(23, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            $this->assertStringContainsString('has not loaded selected '.$entry['name'].' at '.$entry['commit'], $process->getErrorOutput());
            $this->assertFileDoesNotExist($host['dir'].'/calls.jsonl');
            $this->assertFileDoesNotExist($host['dir'].'/candidate-provenance.jsonl');
        }
        $process = $this->runtime($host['dir'], implode('', $loads));
        $process->mustRun();
        $proof = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(3, count($proof));
        $used = UsedPackages::projectUsage($host['dir'], array_column($registry, 'name'))['used'];
        $this->assertSame(3, count($used));
        foreach ($registry as $entry) {
            $this->assertSame($entry['commit'], $proof[$entry['name']]['commit']);
            $actual = array_values(array_filter($used, static fn (array $p): bool => $p['name'] === $entry['name']));
            $this->assertSame([$entry['commit']], array_column($actual, 'reference'));
        }
        AdvisorProvenance::assertReceipt($host['dir'], $proof, $used);
        foreach ($proof as $missing => $_) {
            try {
                AdvisorProvenance::assertReceipt($host['dir'], array_diff_key($proof, [$missing => true]), $used);
                $this->fail('Every selected candidate needs measured provenance.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Missing measured advisor candidate receipt for '.$missing, $e->getMessage());
            }
        }
        $tests = new LabTests;
        $row = $tests->findBySlug('showcase-advisor-chat-v1');
        $row = $tests->approveAsAgent($row['id'], 'unit-test', 'Offline three-candidate selection fixture; no paid calls.');
        (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => AdvisorPlan::REFERENCE]]);
        $run = (new LabRuns)->queue($row['id'], null, '', 'checks', array_keys($selection));
        $this->assertSame($selection, json_decode(DB::table('lab_runs')->find($run['id'])->advisor_candidates, true, flags: JSON_THROW_ON_ERROR));
        $laneId = $run['lanes'][0]['id'];
        $report = new KitSiteReport(LabTest::fromRow($row), Verdict::pass('Offline controlled three-candidate fixture.'),
            ['project_dir' => $host['dir'], 'loaded' => array_column($registry, 'name'), 'used_packages' => $used, 'candidate_provenance' => $proof],
            ['instrument' => AdvisorPlan::KIND], AdvisorPlan::KIND);
        $this->mock(AdvisorRunner::class, static fn ($mock) => $mock->shouldReceive('run')->once()->andReturn($report));
        (new RunLaneJob($laneId))->handle();
        $lane = DB::table('lab_lanes')->find($laneId);
        $this->assertSame('clean', $lane->status, (string) $lane->error);
        $this->assertSame($used, json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    private function derived(string $label): string
    {
        $entry = $this->candidate();
        File::put($this->root.'/selected.json', json_encode([$this->repoName => $entry], JSON_THROW_ON_ERROR));
        $records = AdvisorCandidates::selected([$this->repoName]);
        $record = $records[$this->repoName];
        $host = $this->root.'/derived-'.$label;
        File::ensureDirectoryExists($host.'/vendor/composer');
        File::copyDirectory($entry['path'], $host.'/vendor/'.$entry['name']);
        $p = ['name' => $entry['name'], 'version' => $entry['version'], 'dist' => ['type' => 'path', 'url' => $record['path'], 'reference' => $entry['commit']], 'autoload' => ['psr-4' => ['AdvisorFixture\\' => 'src/']]];
        File::put($host.'/composer.lock', json_encode(['packages' => [$p]], JSON_THROW_ON_ERROR));
        File::copy($host.'/composer.lock', $host.'/showcase-composer.lock');
        File::put($host.'/advisor-lock-diff.json', '[]');
        File::put($host.'/advisor-showcase-audit.json', '{"native_exit":0,"advisories":[]}');
        File::put($host.'/vendor/composer/installed.json', json_encode(['packages' => [$p]], JSON_THROW_ON_ERROR));
        File::put($host.'/lab-candidates.json', json_encode($records, JSON_THROW_ON_ERROR));
        File::put($host.'/composer.json', json_encode(['require' => [$entry['name'] => '^1.0']], JSON_THROW_ON_ERROR));
        File::put($host.'/.advisor-host.json', json_encode(['commit' => str_repeat('f', 40), 'key' => AdvisorHost::cacheKey(str_repeat('f', 40), $records), 'candidates' => $records,
            'showcase_lock_sha256' => hash_file('sha256', $host.'/showcase-composer.lock'), 'derived_lock_sha256' => hash_file('sha256', $host.'/composer.lock'),
            'lock_diff_sha256' => hash_file('sha256', $host.'/advisor-lock-diff.json'),
            'showcase_audit_sha256' => hash_file('sha256', $host.'/advisor-showcase-audit.json'),
            'manifest_sha256' => hash_file('sha256', $host.'/composer.json')], JSON_THROW_ON_ERROR));

        return $host;
    }

    private function showcaseWithShared(string $required): array
    {
        [$source] = $this->showcase();
        $entry = $this->candidate();
        $manifest = json_decode(File::get($entry['path'].'/composer.json'), true);
        $manifest['require'] = ['fixture/shared' => $required];
        File::put($entry['path'].'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $entry = $this->attest($entry, 'shared dependency');
        File::put($this->root.'/selected.json', json_encode(['advisor-fixture' => $entry], JSON_THROW_ON_ERROR));
        $dependency = $this->root.'/dependency';
        File::ensureDirectoryExists($dependency);
        File::put($dependency.'/composer.json', '{"name":"fixture/shared"}');
        $shared = static fn (string $version): array => ['name' => 'fixture/shared', 'version' => $version, 'type' => 'library', 'dist' => ['type' => 'path', 'url' => $dependency, 'reference' => str_repeat('e', 40)], 'transport-options' => ['symlink' => false]];
        $showcase = json_decode(File::get($source.'/composer.json'), true);
        $showcase['require']['fixture/shared'] = '^1.0 || ^2.0';
        $showcase['repositories'] = ['shared' => ['type' => 'package', 'package' => [$shared('1.0.0'), $shared('1.1.0'), $shared('2.0.0')]], 'packagist.org' => false];
        File::put($source.'/composer.json', json_encode($showcase, JSON_THROW_ON_ERROR));
        $lock = json_decode(File::get($source.'/composer.lock'), true);
        $lock['packages'][] = $shared('1.0.0');
        File::put($source.'/composer.lock', json_encode($lock, JSON_THROW_ON_ERROR));
        $this->git($source, ['add', '--', 'composer.json', 'composer.lock']);
        $this->git($source, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'shared dependency baseline']);

        return [$source, $entry];
    }

    /** Real observer; the fake ledger always stops before budget transport or a model call. */
    private function lateMlmObserver(string $host, bool $mutate = false): Process
    {
        $program = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'eval(\'namespace App\\\\Support\\\\Advisor; class AdvisorSpendLedger { public int $calls=0; public function reserving($call,$run):void {$this->calls++;throw new \\\\RuntimeException("fixture ledger stop");} }\');'
            .'$app=new \\Illuminate\\Container\\Container; \\Illuminate\\Container\\Container::setInstance($app);'
            .'$ledger=new \\App\\Support\\Advisor\\AdvisorSpendLedger; $app->instance(\\App\\Support\\Advisor\\AdvisorSpendLedger::class,$ledger);'
            .'require '.var_export(base_path('lanes/advisor/broker-observer.php'), true).';'
            .'$observer=new AdvisorBrokerObserver('.var_export($host, true).',"laravel",false);'
            .'$run=(new ReflectionClass(\\Prism\\Harness\\Subagents\\RunContext::class))->newInstanceWithoutConstructor();'
            .'$call=new \\Prism\\Harness\\Subagents\\CallReservation("first","fixture","fixture",0.1,"text");'
            .'try{$observer->reserving($call,$run);exit(90);}catch(Throwable $e){if($e->getMessage()!=="fixture ledger stop"){fwrite(STDERR,$e->getMessage());exit(23);}}';
        if ($mutate) {
            $program .= 'file_put_contents('.var_export($host.'/vendor/'.$this->packageName.'/src/Subject.php', true).'," /* changed unloaded bytes */",FILE_APPEND);'
                .'$call=new \\Prism\\Harness\\Subagents\\CallReservation("second","fixture","fixture",0.1,"text");'
                .'try{$observer->reserving($call,$run);exit(91);}catch(Throwable $e){if(!str_contains($e->getMessage(),"installed code bytes")){fwrite(STDERR,$e->getMessage());exit(24);}}';
        }
        $program .= 'echo json_encode(["ledger_calls"=>$ledger->calls],JSON_THROW_ON_ERROR);';
        $env = AdvisorHost::environment($host, false);
        $env['ADVISOR_LAB_HOST'] = $host;

        return new Process([PHP_BINARY, '-r', $program], $host, $env, timeout: 30);
    }

    private function runtime(string $host, ?string $load = null): Process
    {
        $load ??= 'require '.var_export($host.'/vendor/'.$this->packageName.'/src/Subject.php', true).';';
        $program = 'require '.var_export(app_path('Lab/Advisor/AdvisorProvenance.php'), true).';'.$load
            .'try { $proof=\\App\\Lab\\Advisor\\AdvisorProvenance::loaded('.var_export($host, true).');'
            .'file_put_contents('.var_export($host.'/simulated-paid-call', true).',"called"); echo json_encode($proof,JSON_THROW_ON_ERROR); }'
            .'catch(Throwable $e) {fwrite(STDERR,$e->getMessage());exit(23);}';

        return new Process([PHP_BINARY, '-r', $program], $host, AdvisorHost::environment($host, false), timeout: 30);
    }

    private function assertRefusedBeforeCall(string $host, string $reason, ?string $load = null): void
    {
        $process = $this->runtime($host, $load);
        $process->run();
        $this->assertSame(23, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString($reason, $process->getErrorOutput());
        $this->assertFileDoesNotExist($host.'/simulated-paid-call');
    }

    private function candidate(string $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', string $version = '1.2.0'): array
    {
        $path = $this->root.'/candidates/'.$commit;
        File::ensureDirectoryExists($path.'/src');
        File::put($path.'/composer.json', json_encode(['name' => $this->packageName, 'version' => $version,
            'autoload' => ['psr-4' => ['AdvisorFixture\\' => 'src/']]], JSON_THROW_ON_ERROR));
        File::put($path.'/src/Subject.php', '<?php namespace AdvisorFixture; final class Subject { public const VALUE = "candidate"; }');
        File::put($path.'/CHANGELOG.md', "## {$version}\n");
        $entry = ['ecosystem' => 'packagist', 'kind' => 'host-path', 'name' => $this->packageName,
            'commit' => $commit, 'path' => $path, 'version' => $version];
        $entry = $this->attest($entry, $commit);

        return $entry;
    }

    private function attest(array $entry, string $label): array
    {
        $source = $this->root.'/sources/'.$this->repoName;
        File::ensureDirectoryExists($source);
        if (! is_dir($source.'/.git')) {
            $this->git($source, ['init', '-q', '-b', 'main']);
        }
        File::copyDirectory($entry['path'], $source);
        $this->git($source, ['add', '--', '.']);
        $this->git($source, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '--allow-empty', '-q', '-m', $label]);
        $entry['commit'] = trim($this->git($source, ['rev-parse', 'HEAD']));
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);
        $this->candidateSha = $entry['commit'];
        config(['advisor_lab.package_repos' => $this->root.'/sources']);

        return $entry;
    }

    private function showcase(string $constraint = '^1.0'): array
    {
        $source = $this->root.'/showcase';
        File::ensureDirectoryExists($source);
        File::put($source.'/composer.json', json_encode(['name' => 'fixture/showcase', 'require' => ['particle-academy/advisor-fixture' => $constraint], 'repositories' => ['packagist.org' => false]], JSON_THROW_ON_ERROR));
        File::put($source.'/composer.lock', json_encode(['content-hash' => str_repeat('0', 32), 'packages' => [
            ['name' => 'particle-academy/advisor-fixture', 'version' => '1.0.0', 'type' => 'library',
                'dist' => ['type' => 'zip', 'url' => 'https://fixture.invalid/never-download.zip', 'reference' => str_repeat('b', 40)]],
        ], 'packages-dev' => [], 'aliases' => [], 'minimum-stability' => 'stable', 'stability-flags' => new \stdClass,
            'prefer-stable' => false, 'prefer-lowest' => false, 'platform' => new \stdClass, 'platform-dev' => new \stdClass, 'plugin-api-version' => '2.9.0'], JSON_THROW_ON_ERROR));
        $this->git($source, ['init', '-q', '-b', 'main']);
        $this->git($source, ['add', '--', 'composer.json', 'composer.lock']);
        $this->git($source, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'showcase fixture']);

        return [$source, trim($this->git($source, ['rev-parse', 'HEAD']))];
    }

    private function git(string $source, array $args): string
    {
        $process = new Process(['git', '--git-dir='.$source.'/.git', '--work-tree='.$source, ...$args], $source, CertificateGit::environmentFor($source), timeout: 30);
        $process->mustRun();

        return $process->getOutput();
    }
}
