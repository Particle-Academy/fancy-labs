<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CertificatePublisher;
use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\LabExemption;
use App\Lab\Certify\LabKeys;
use App\Lab\Certify\MaintenanceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\LabCertificateRemote;
use Tests\TestCase;

/**
 * `lab:maintenance-exception` signs and publishes, for ONE package, version and
 * commit on a maintenance line, a record saying which package checks passed and
 * that no lab test ran, at `<package>/<version>.maintenance.json`.
 */
final class LabMaintenanceExceptionTest extends TestCase
{
    use RefreshDatabase;

    private const COMMIT = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    private const PATH = 'react-fancy/4.19.2.maintenance.json';

    private LabCertificateRemote $remote;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();

        $pair = sodium_crypto_sign_keypair();
        $this->publicKey = sodium_crypto_sign_publickey($pair);
        $this->remote = new LabCertificateRemote(storage_path('framework/testing/lab-maintenance-'.bin2hex(random_bytes(4))));
        $keyFile = $this->remote->root.'/lab-cert-keys.json';
        LabKeys::forSingleKey($this->publicKey)->write($keyFile);

        config([
            'lab.certify.secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'lab.certify.keys_path' => $keyFile,
        ]);
    }

    protected function tearDown(): void
    {
        $this->remote->remove();

        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function arguments(array $over = []): array
    {
        return array_replace([
            'package' => 'react-fancy',
            'version' => '4.19.2',
            'commit' => self::COMMIT,
            '--line' => '0.4',
            '--reason' => 'Backport of the sanitiser fix.',
            '--check' => ['vitest: 184 passed', 'tsc: clean'],
        ], $over);
    }

    public function test_it_publishes_a_signed_record_that_says_no_lab_test_ran(): void
    {
        $this->artisan('lab:maintenance-exception', $this->arguments())
            ->expectsOutputToContain('no lab test ran')
            ->assertSuccessful();

        $record = $this->remote->publishedFile(self::PATH);
        $this->assertNotNull($record, 'the record did not reach the remote');
        $this->assertTrue(CertificateSigner::verify($record, $this->publicKey));
        $this->assertNull(LabKeys::fromConfig()->refusal($record));

        $keys = array_keys($record);
        sort($keys);
        $this->assertSame(['checks', 'commit', 'issued_at', 'key_id', 'kind', 'lab_commit', 'lab_tests', 'line', 'package', 'reason', 'signature', 'v', 'version'], $keys);
        $this->assertSame(1, $record['v']);
        $this->assertSame('maintenance-exception', $record['kind']);
        $this->assertSame('react-fancy', $record['package']);
        $this->assertSame('4.19.2', $record['version']);
        $this->assertSame(self::COMMIT, $record['commit']);
        $this->assertSame('0.4', $record['line']);
        $this->assertSame('Backport of the sanitiser fix.', $record['reason']);
        $this->assertSame(['vitest: 184 passed', 'tsc: clean'], $record['checks']);
        $this->assertSame(0, $record['lab_tests']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $record['lab_commit']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $record['issued_at']);

        $this->assertNull($this->remote->published('react-fancy', '4.19.2'), 'nothing may appear where a certificate goes');
    }

    public function test_line_5_signs_a_react_fancy_5_patch(): void
    {
        $this->artisan('lab:maintenance-exception', $this->arguments(['--line' => '5', 'version' => '5.72.1']))->assertSuccessful();

        $record = $this->remote->publishedFile('react-fancy/5.72.1.maintenance.json');
        $this->assertSame('5', $record['line']);
        $this->assertSame(0, $record['lab_tests']);
    }

    /** @return array<string, array{0:array<string,mixed>, 1:string}> */
    public static function badInput(): array
    {
        return [
            'a path as the package' => [['package' => '../etc'], 'repo name'],
            'a registry name' => [['package' => '@particle-academy/react-fancy'], 'repo name'],
            'a package with a trailing newline' => [['package' => "react-fancy\n"], 'repo name'],
            'a v prefix' => [['version' => 'v4.19.2'], 'x.y.z'],
            'two parts' => [['version' => '4.19'], 'x.y.z'],
            // 1.2.3-rc.maintenance.json would be both a certificate and a record path.
            'a prerelease' => [['version' => '4.19.2-rc.1'], 'x.y.z'],
            'a version with a trailing newline' => [['version' => "4.19.2\n"], 'x.y.z'],
            'a short commit' => [['commit' => 'a1b2c3d'], '40-character'],
            'a ref' => [['commit' => 'main'], '40-character'],
            'a commit with a trailing newline' => [['commit' => self::COMMIT."\n"], '40-character'],
            'no line' => [['--line' => null], 'maintenance line'],
            'another line' => [['--line' => '0.5'], 'maintenance line'],
            'line 6' => [['--line' => '6', 'version' => '6.0.1'], 'maintenance line'],
            'line 5 for another package' => [['--line' => '5', 'package' => 'fancy-code', 'version' => '5.72.1'], 'react-fancy 5.x only'],
            'line 5 for version 4' => [['--line' => '5'], 'react-fancy 5.x only'],
            'line 5 for version 6' => [['--line' => '5', 'version' => '6.0.1'], 'react-fancy 5.x only'],
            'line 5 for version 50' => [['--line' => '5', 'version' => '50.0.0'], 'react-fancy 5.x only'],
            'an empty reason' => [['--reason' => '   '], 'reason'],
            'no reason' => [['--reason' => null], 'reason'],
            'a multi-line reason' => [['--reason' => "one\ntwo"], 'control'],
            'an escape in the reason' => [['--reason' => "a\x1b[2Jb"], 'control'],
            'a bidi override in the reason' => [['--reason' => "a\u{202E}b"], 'control'],
            'a line separator in the reason' => [['--reason' => "a\u{2028}b"], 'control'],
            'invalid UTF-8 in the reason' => [['--reason' => "a\xFFb"], 'UTF-8'],
            'an overlong reason' => [['--reason' => str_repeat('a', 1001)], 'at most'],
            'no checks' => [['--check' => []], '--check'],
            'a blank check among real ones' => [['--check' => ['vitest: 184 passed', ' ']], 'check'],
            'a control character in a check' => [['--check' => ["vitest:\t184"]], 'control'],
            'an overlong check' => [['--check' => [str_repeat('a', 201)]], 'at most'],
            'too many checks' => [['--check' => array_fill(0, 51, 'ok')], 'at most'],
        ];
    }

    #[DataProvider('badInput')]
    public function test_it_refuses_bad_input_before_touching_the_remote(array $over, string $says): void
    {
        $this->artisan('lab:maintenance-exception', $this->arguments($over))
            ->expectsOutputToContain($says)
            ->assertFailed();

        $this->assertSame(1, $this->remote->count());
        $this->assertDirectoryDoesNotExist($this->remote->clone, 'refused input must not even clone');
    }

    public function test_it_refuses_without_a_signing_key_before_touching_the_remote(): void
    {
        config(['lab.certify.secret_key' => '']);

        $this->artisan('lab:maintenance-exception', $this->arguments())
            ->expectsOutputToContain('LAB_CERT_SECRET_KEY')
            ->assertFailed();

        $this->assertDirectoryDoesNotExist($this->remote->clone);
    }

    public function test_the_lines_are_a_config_list(): void
    {
        $this->assertSame(['0.4', '5'], config('lab.certify.maintenance_lines'));

        config(['lab.certify.maintenance_lines' => ['0.5']]);
        $this->artisan('lab:maintenance-exception', $this->arguments())->assertFailed();
        $this->artisan('lab:maintenance-exception', $this->arguments(['--line' => '0.5']))->assertSuccessful();

        config(['lab.certify.maintenance_lines' => []]);
        $this->artisan('lab:maintenance-exception', $this->arguments(['--line' => '0.5']))->assertFailed();
    }

    public function test_a_version_with_a_record_for_another_commit_is_refused_and_the_same_commit_may_be_refreshed(): void
    {
        $this->artisan('lab:maintenance-exception', $this->arguments())->assertSuccessful();

        $this->artisan('lab:maintenance-exception', $this->arguments(['commit' => str_repeat('b', 40)]))
            ->expectsOutputToContain('already holds')
            ->assertFailed();
        $this->assertSame(self::COMMIT, $this->remote->publishedFile(self::PATH)['commit']);

        $this->artisan('lab:maintenance-exception', $this->arguments(['--check' => ['vitest: 185 passed']]))->assertSuccessful();
        $this->assertSame(['vitest: 185 passed'], $this->remote->publishedFile(self::PATH)['checks']);
    }

    public function test_an_unreadable_existing_record_is_refused_not_overwritten(): void
    {
        $this->remote->pushFile(self::PATH, 'not json');

        $this->artisan('lab:maintenance-exception', $this->arguments())
            ->expectsOutputToContain('already holds')
            ->assertFailed();

        $this->assertSame(2, $this->remote->count());
    }

    public function test_a_version_that_has_a_certificate_is_refused(): void
    {
        // Whatever it says, even for the same commit: the certificate decides.
        $this->remote->pushFile('react-fancy/4.19.2.json', json_encode(['package' => 'react-fancy', 'version' => '4.19.2', 'commit' => self::COMMIT]));

        $this->artisan('lab:maintenance-exception', $this->arguments())
            ->expectsOutputToContain('already has a lab certificate')
            ->assertFailed();

        $this->assertNull($this->remote->publishedFile(self::PATH));
    }

    public function test_a_failed_push_refuses_and_leaves_nothing_behind(): void
    {
        $this->remote->rejectPushes();

        $this->artisan('lab:maintenance-exception', $this->arguments())
            ->expectsOutputToContain('NOT published')
            ->assertFailed();

        $this->assertNull($this->remote->publishedFile(self::PATH));
        $this->assertFileDoesNotExist($this->remote->clone.'/'.self::PATH);
    }

    public function test_no_record_kind_can_be_taken_for_another(): void
    {
        $signer = CertificateSigner::fromConfig();
        $keys = LabKeys::fromConfig();
        $at = '2026-12-24T00:00:00Z';
        $lab = str_repeat('d', 40);

        $maintenance = $signer->sign(MaintenanceException::record('react-fancy', '4.19.2', self::COMMIT, '0.4', 'why', ['vitest: 1 passed'], $lab, $at));
        $exemption = $signer->sign(LabExemption::record('react-fancy', 'why', false, $lab, $at));
        $certificate = $signer->sign(['v' => 1, 'package' => 'react-fancy', 'version' => '4.19.2', 'commit' => self::COMMIT,
            'tests' => [['id' => 'test-1', 'run_id' => 1, 'result' => 'pass']], 'issued_at' => $at, 'lab_commit' => $lab]);

        $this->assertNull(MaintenanceException::refusal($maintenance, 'react-fancy', '4.19.2', $keys));
        $this->assertSame('not an exemption', LabExemption::refusal($maintenance, 'react-fancy', $keys));
        $this->assertSame('not a maintenance exception', MaintenanceException::refusal($exemption, 'react-fancy', '4.19.2', $keys));
        $this->assertSame('not a maintenance exception', MaintenanceException::refusal($certificate, 'react-fancy', '4.19.2', $keys));

        // And no publish method files one kind where another belongs.
        $publisher = CertificatePublisher::fromConfig();
        foreach ([
            'maintenance as a certificate' => fn () => $publisher->publish($maintenance, json_encode($maintenance)),
            'maintenance as an exemption' => fn () => $publisher->publishExemption($maintenance, json_encode($maintenance)),
            'an exemption as maintenance' => fn () => $publisher->publishMaintenanceException($exemption, json_encode($exemption)),
            'a certificate as maintenance' => fn () => $publisher->publishMaintenanceException($certificate, json_encode($certificate)),
        ] as $case => $publish) {
            try {
                $publish();
                $this->fail("{$case} was published");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Refusing to publish', $e->getMessage(), $case);
            }
        }
        $this->assertSame(1, $this->remote->count());
    }

    public function test_the_certificates_page_lists_it_apart_from_certificates_and_exemptions(): void
    {
        $this->artisan('lab:maintenance-exception', $this->arguments())->assertSuccessful();
        // The same record altered after signing, filed under another version.
        $forged = ['version' => '4.19.3'] + $this->remote->publishedFile(self::PATH);
        $this->remote->pushFile('react-fancy/4.19.3.maintenance.json', json_encode($forged));
        CertificatePublisher::fromConfig()->refresh();

        $props = $this->get('/records/certificates')->assertOk()->viewData('page')['props'];

        $this->assertSame([], $props['certificates'], 'a maintenance exception must never be shown as a certificate');
        $this->assertSame([], $props['exemptions']);
        $rows = collect($props['maintenance_exceptions'])->keyBy('version');
        $this->assertCount(2, $rows);
        $this->assertNull($rows['4.19.2']['refusal']);
        $this->assertSame(self::COMMIT, $rows['4.19.2']['commit']);
        $this->assertSame(['vitest: 184 passed', 'tsc: clean'], $rows['4.19.2']['checks']);
        $this->assertStringContainsString('signature', $rows['4.19.3']['refusal']);
    }
}
