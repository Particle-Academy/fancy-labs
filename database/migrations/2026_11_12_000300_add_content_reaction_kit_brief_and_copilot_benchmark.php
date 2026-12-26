<?php

declare(strict_types=1);

use App\Lab\Certify\Benchmarks;
use App\Lab\KitSite\CopilotBriefs;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitCopilotRunner;
use App\Lab\KitSite\KitSiteRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-12, for react-fancy's ContentReaction and agent-integrations'
| registerContentReactionBridge:
|
| 1. `community-blog-kit-v1` (database/data/site_kit_briefs.php), a NEW kit brief
|    rather than an amendment of an existing one: no approved brief has a post
|    or comments, and giving one reactions would change words the owner's
|    runs were judged against. Approved with the zero-paid kit-v1 lane and
|    added to `charlotte-full-kit`. The other fifteen are not touched.
| 2. The `human-plus-copilot` benchmark (plan section 6), first slice: each brief
|    in database/data/copilot_briefs.php as an approved `copilot` site test with
|    the zero-paid copilot-v1 lane. It declares no packages: what it covers is
|    derived from what its runs loaded.
|
| Through LabTests (draft, request, approve), the lab's audited path, as every
| authored test is; the lab acts as the owner (owner's ruling for this project).
| Idempotent: on a fresh database migration 2026_11_10_000300 already seeds the
| new kit brief, and this only ensures its membership.
*/
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        $benchmarks = new Benchmarks;

        $kitId = $this->ensure($tests, KitBriefs::find('community-blog-kit-v1'), 'site', KitSiteRunner::REFERENCE);
        $full = $benchmarks->find('charlotte-full-kit');
        if ($full !== null && ! in_array($kitId, $full['tests'], true)) {
            $benchmarks->save('charlotte-full-kit', $full['title'], [...$full['tests'], $kitId], $full['packages'], $full['description']);
        }

        $ids = [];
        foreach (CopilotBriefs::all() as $b) {
            $ids[] = $this->ensure($tests, $b, 'copilot', KitCopilotRunner::REFERENCE);
        }
        $benchmarks->save('human-plus-copilot', 'Human+ copilot: an agent drives the kit over MCP bridges', $ids, [],
            'A scripted MCP client connects to a kit site through agent-integrations\' own relay and drives the surfaces the page mounts through their bridges, in a real headless browser. Every step checks the tool result, the rendered state and the AgentActivity stream. Zero paid; it certifies the packages its runs loaded.');
    }

    public function down(): void
    {
        DB::table('lab_benchmark_tests')->whereIn('benchmark_id', DB::table('lab_benchmarks')->where('slug', 'human-plus-copilot')->pluck('id'))->delete();
        DB::table('lab_benchmarks')->where('slug', 'human-plus-copilot')->delete();
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(CopilotBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
        // The kit brief stays: 2026_11_10_000300 seeds it on a fresh database too.
    }

    /** @param array<string,mixed> $b */
    private function ensure(LabTests $tests, array $b, string $kind, string $reference): int
    {
        $existing = DB::table('lab_tests')->where('slug', $b['slug'])->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        $draft = $tests->draft(new TestSpec(
            lab: TestSpec::LAB_SITES,
            title: $b['title'],
            brief: $b['brief'],
            structural: $b['structural'],
            semantic: $b['semantic'],
            kind: $kind,
        ), 'builtin');

        DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $reference]]);
        $tests->requestApproval($draft['id']);
        $tests->approve($draft['id']);

        return (int) $draft['id'];
    }
};
