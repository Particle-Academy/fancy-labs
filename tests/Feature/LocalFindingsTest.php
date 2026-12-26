<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\KnownRed;
use App\Lab\Records\FindingsRecord;
use App\Support\LocalDeploymentData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

final class LocalFindingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unconfigured_public_clone_has_no_deployment_findings(): void
    {
        config(['local_deployment.data.kit_site_findings' => []]);
        $this->assertSame([], KnownRed::findings());
        $this->get('/sites/findings')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('findings', 0)->where('markdown', null));
    }

    public function test_a_private_local_file_supplies_the_same_findings_and_prose(): void
    {
        $path = storage_path('framework/testing/local-findings-'.bin2hex(random_bytes(5)).'.json');
        $record = ['id' => 'fixture-missing', 'package' => 'fixture-package', 'cause' => 'missing_feature',
            'gap' => 'Synthetic fixture finding', 'checks' => [['check' => 'fixture-check']]];
        $markdown = '# Synthetic local findings';
        File::put($path, json_encode(['kit_site_findings' => ['records' => [$record], 'markdown' => $markdown]], JSON_THROW_ON_ERROR));
        try {
            config(['local_deployment.data' => LocalDeploymentData::read($path)]);
            $this->assertSame(['fixture-missing' => $record], KnownRed::findings());
            $this->get('/sites/findings')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->has('findings', 1)->where('findings.0.id', 'fixture-missing')->where('markdown', $markdown));
        } finally {
            File::delete($path);
        }
    }

    public function test_changing_local_guidance_does_not_rewrite_historical_marks(): void
    {
        config(['local_deployment.data.kit_site_findings.records' => [
            ['id' => 'fixture-missing', 'package' => 'fixture-package', 'cause' => 'missing_feature',
                'gap' => 'Synthetic fixture finding', 'checks' => [['check' => 'fixture-check']]],
        ]]);
        $testId = (int) DB::table('lab_tests')->value('id');
        (new KnownRed)->mark($testId, 'fixture-missing', 'Synthetic historical mark');
        $before = DB::table('lab_known_red')->get()->map(fn (object $row): array => (array) $row)->all();
        $events = DB::table('lab_known_red_events')->get()->map(fn (object $row): array => (array) $row)->all();
        config(['local_deployment.data.kit_site_findings' => []]);
        (new FindingsRecord)->present();
        $this->assertSame($before, DB::table('lab_known_red')->get()->map(fn (object $row): array => (array) $row)->all());
        $this->assertSame($events, DB::table('lab_known_red_events')->get()->map(fn (object $row): array => (array) $row)->all());
    }

    public function test_malformed_local_records_refuse_instead_of_silently_losing_findings(): void
    {
        config(['local_deployment.data.kit_site_findings.records' => 'not an array']);
        $this->expectException(RuntimeException::class);
        KnownRed::findings();
    }
}
