<?php

declare(strict_types=1);

namespace Tests\Feature\Attention;

use App\Lab\Attention\OwnerAttention;
use App\Lab\Certify\Benchmarks;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

/**
 * A "Needs you?" banner at the top of every lab page (owner, 2026-11-15: he
 * could not tell "whether he needs to do anything").
 *
 * It is computed from real state and is one of three things: nothing needs
 * you, you need to do <these>, or the lab could not check. The third exists so
 * that a source that failed to read never reads as "nothing needs you": a check
 * that could not look is not a check that found nothing.
 */
final class NeedsYouBannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['council.owners' => ['owner@example.test']]);
        $this->withoutVite();
        Queue::fake();
        // Migrations can seed a draft that really is awaiting the owner (the
        // cowork-node-v1 test is); each test starts from a lab where none is.
        DB::table('lab_tests')->where('status', LabTests::STATUS_AWAITING)->update(['status' => LabTests::STATUS_DRAFT]);
    }

    /** @return array<string,mixed> */
    private function bannerOn(string $path): array
    {
        $needs = null;
        $this->get($path)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$needs): void {
            $needs = $page->toArray()['props']['needsYou'] ?? null;
        });
        $this->assertIsArray($needs, "{$path} carries no needsYou prop, so it has no banner");

        return $needs;
    }

    private function calibration(string $state, array $over = []): int
    {
        return DB::table('judging_calibrations')->insertGetId($over + [
            'judges' => json_encode(['haiku-5-5' => ['id' => 'haiku-5-5', 'model' => 'claude-haiku-5-5']]), 'reference_panel' => '[]', 'variants' => '{"default":"x"}',
            'repeats' => 1, 'point_ids' => '[]', 'gateway' => 'harness', 'approval_question' => 'q_'.Str::random(8), 'approval_answer' => 'msg_x',
            'cap_usd' => 10, 'state' => $state, 'thresholds' => '{"agreement":0.8,"repeat_sd":0.5,"detection":0.9,"false_drop":0.1}',
            'criteria' => '["C6"]', 'created_at' => now(), 'finished_at' => $state === 'running' ? null : now(),
        ]);
    }

    public function test_every_page_kind_says_nothing_needs_you_when_nothing_does(): void
    {
        foreach (['/', '/docs', '/sites', '/judging', '/records', '/records/certificates', '/sites/saved'] as $path) {
            $needs = $this->bannerOn($path);
            $this->assertSame('clear', $needs['state'], $path.': '.json_encode($needs));
            $this->assertSame('Nothing needs you here.', $needs['sentence']);
            $this->assertSame([], $needs['items']);
        }
    }

    public function test_a_test_awaiting_approval_asks_for_the_approval_with_a_link(): void
    {
        $id = DB::table('lab_tests')->where('status', 'approved')->value('id');
        DB::table('lab_tests')->where('id', $id)->update(['status' => LabTests::STATUS_AWAITING]);
        $title = DB::table('lab_tests')->where('id', $id)->value('title');

        $needs = $this->bannerOn('/judging');

        $this->assertSame('needs', $needs['state']);
        $this->assertStringStartsWith('You need to: ', $needs['sentence']);
        $item = collect($needs['items'])->firstWhere('kind', 'tests');
        $this->assertNotNull($item);
        $this->assertSame("/tests/{$id}", $item['href']);
        $this->assertStringContainsString($title, $item['text']);
    }

    public function test_a_rejected_key_with_nothing_after_it_is_a_credential_to_fix(): void
    {
        $id = $this->calibration('stopped_auth');

        $item = collect($this->bannerOn('/records')['items'])->firstWhere('kind', 'credentials');

        $this->assertNotNull($item);
        $this->assertSame('/judging#calibration-'.$id, $item['href']);
    }

    public function test_a_stopped_calibration_that_was_resumed_needs_nothing(): void
    {
        $first = $this->calibration('stopped');
        $this->calibration('finished', ['resumes_id' => $first, 'approval_question' => null, 'approval_answer' => null, 'selection' => '{"C6":{"selected":null,"failed":{},"note":""}}']);

        $this->assertSame('clear', $this->bannerOn('/judging')['state']);
    }

    public function test_a_stopped_paid_calibration_with_nothing_after_it_needs_an_approval(): void
    {
        $id = $this->calibration('stopped');

        $item = collect($this->bannerOn('/judging')['items'])->firstWhere('kind', 'paid');

        $this->assertNotNull($item);
        $this->assertStringContainsString("calibration {$id}", $item['text']);
    }

    public function test_a_run_stuck_running_for_hours_is_flagged(): void
    {
        $test = DB::table('lab_tests')->where('status', 'approved')->first();
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test->id, 'lab' => $test->lab, 'digest' => $test->digest, 'lane_order' => '[]',
            'state' => 'running', 'started_at' => now()->subHours(7), 'created_at' => now()->subHours(7), 'updated_at' => now()->subHours(7)]);

        $item = collect($this->bannerOn('/')['items'])->firstWhere('kind', 'release');

        $this->assertNotNull($item);
        $this->assertSame("/runs/{$run}", $item['href']);
        $this->assertStringContainsString('7 hours', $item['text']);
    }

    public function test_a_benchmark_test_whose_latest_run_failed_blocks_a_release(): void
    {
        $test = (new LabTests)->findBySlug('saas-landing-kit-v1');
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1']], reviewPolicy: 'checks');
        DB::table('lab_runs')->where('id', $run['id'])->update(['state' => 'done', 'finished_at' => now()]);
        DB::table('lab_lanes')->where('run_id', $run['id'])->update(['status' => 'failed']);
        (new Benchmarks)->save('needs-you-bench', 'A bench', [$test['id']], ['react-fancy']);

        $item = collect($this->bannerOn('/')['items'])->first(fn ($i) => $i['kind'] === 'release' && $i['href'] === "/tests/{$test['id']}");

        $this->assertNotNull($item, json_encode($this->bannerOn('/')));
        $this->assertStringContainsString('react-fancy', $item['text']);
    }

    public function test_a_failed_test_in_a_benchmark_that_names_no_package_blocks_no_release(): void
    {
        $test = (new LabTests)->findBySlug('saas-landing-kit-v1');
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1']], reviewPolicy: 'checks');
        DB::table('lab_runs')->where('id', $run['id'])->update(['state' => 'done', 'finished_at' => now()]);
        DB::table('lab_lanes')->where('run_id', $run['id'])->update(['status' => 'failed']);
        (new Benchmarks)->save('no-package-bench', 'A bench with no package', [$test['id']], []);

        $this->assertNull(collect($this->bannerOn('/')['items'])->firstWhere('href', "/tests/{$test['id']}"));
    }

    public function test_a_source_that_cannot_be_read_says_couldnt_check_and_never_nothing_needs_you(): void
    {
        $this->app->bind(OwnerAttention::class, fn () => new OwnerAttention(['tests' => static fn (): array => throw new RuntimeException('no table')]));

        $needs = $this->bannerOn('/');

        $this->assertSame('unknown', $needs['state']);
        $this->assertStringStartsWith("Couldn't check", $needs['sentence']);
        $this->assertStringNotContainsString('Nothing needs you', $needs['sentence']);
        $this->assertSame(['tests awaiting approval'], $needs['unchecked']);
    }

    public function test_the_layout_draws_the_banner_with_react_fancy_on_every_page(): void
    {
        $layout = (string) file_get_contents(resource_path('js/layouts/LabLayout.tsx'));
        $banner = (string) file_get_contents(resource_path('js/components/NeedsYouBanner.tsx'));

        $this->assertStringContainsString('<NeedsYouBanner', $layout);
        $this->assertStringContainsString("from '@particle-academy/react-fancy'", $banner);
        $this->assertStringContainsString('<Callout', $banner);
        $this->assertStringContainsString('needsYou', $banner);
    }
}
