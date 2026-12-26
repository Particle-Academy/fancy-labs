<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CanonicalJson;
use App\Lab\Certify\PythonCoverageCorrections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\PythonCorrectionFixturePolicy;
use Tests\TestCase;

final class CanonicalBindingAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_invented_policy_fixture_keeps_the_portable_report_and_used_bindings(): void
    {
        $packet = json_decode(file_get_contents(base_path('docs/coverage/python-canonical-2026-11-20.json')), true, flags: JSON_THROW_ON_ERROR);
        $reader = PythonCorrectionFixturePolicy::historical();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $packet['originalRegistrySha256']);
        $this->assertCount(3, $reader->records());
        $this->assertCount(3, $reader->bindings());
        foreach ($reader->bindings() as $binding) {
            $approved = collect($packet['proposedBindings'])->firstWhere('event', $binding['event_id']);
            $event = collect($reader->records())->firstWhere('id', $binding['event_id']);
            $this->assertSame(CanonicalJson::SCHEMA, $binding['schema']);
            $this->assertNotSame($approved['sourceEventCanonicalSha256'], $binding['event_sha256'], 'invented fixture reviewers cannot masquerade as the original private approval');
            $this->assertSame(CanonicalJson::hashValue($event), $binding['event_sha256']);
            $this->assertSame($approved['report']['canonicalFingerprint'], $binding['report_sha256']);
            $this->assertSame($approved['used']['canonicalFingerprint'], $binding['used_sha256']);
            $this->assertSame('msg_d56a225b-6c73-4afe-aa99-15c2b69c3c39', $binding['approval']['message_id']);
        }
    }

    public function test_plan_json_exposes_the_canonical_approval_separately_from_original_events(): void
    {
        $reader = PythonCorrectionFixturePolicy::historical();
        $this->app->instance(PythonCoverageCorrections::class, $reader);
        $this->assertSame(1, Artisan::call('lab:certify', ['package' => 'holy-sheet-py', 'version' => '0.14.1', 'commit' => '86a9bc7403395deac4911315435cf590cc5a2572', '--plan' => true, '--json' => true]));
        $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('python_canonical_bindings', $plan);
        $this->assertSame($reader->records('holy-sheet-py'), $plan['python_corrections']);
        $this->assertSame($reader->bindings('holy-sheet-py'), $plan['python_canonical_bindings']);
        $this->assertFalse($plan['signed']);
        $this->assertFalse($plan['published']);
    }

    public function test_certificate_page_has_a_separate_canonical_binding_audit_payload(): void
    {
        // This checks the server's audit props; real assets have a separate build/smoke.
        $this->withoutVite();
        $reader = PythonCorrectionFixturePolicy::historical();
        $this->app->instance(PythonCoverageCorrections::class, $reader);
        $this->get('/records/certificates')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Records/Certificates')->where('python_canonical_bindings', $reader->bindings()));
    }

    public function test_text_plan_names_the_separate_canonical_approval(): void
    {
        $this->app->instance(PythonCoverageCorrections::class, PythonCorrectionFixturePolicy::historical());
        $this->assertSame(1, Artisan::call('lab:certify', ['package' => 'holy-sheet-py', 'version' => '0.14.1', 'commit' => '86a9bc7403395deac4911315435cf590cc5a2572', '--plan' => true]));
        $text = Artisan::output();
        $this->assertStringContainsString('Canonical JSON bindings', $text);
        $this->assertStringContainsString('msg_d56a225b-6c73-4afe-aa99-15c2b69c3c39', $text);
    }
}
