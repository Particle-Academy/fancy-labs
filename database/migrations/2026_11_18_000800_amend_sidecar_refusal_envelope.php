<?php

declare(strict_types=1);

use App\Lab\Sidecar\SidecarBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Keep the approved 0.1.0 words and runs; request approval for the 0.2.0 envelope. */
return new class extends Migration
{
    private const LEGACY_REFUSAL = '- missing, tampered, wrong-audience, expired, replayed: 401 with reason missing, bad_signature, wrong_audience, expired and replayed respectively, in the JSON body and in WWW-Authenticate, with Cache-Control no-store; the sidecar handler never ran and NO body byte had reached the application when the response started, although every one of these requests carried a body; the sidecar log names the reason.';

    public function up(): void
    {
        DB::transaction(function (): void {
            $tests = new LabTests;
            foreach (SidecarBriefs::all() as $brief) {
                $current = $tests->findBySlug($brief['slug']);
                if ($current === null || $current['structural'] === $brief['structural']) {
                    continue;
                }
                $paragraphs = array_values(array_filter(explode("\n", $brief['structural']), static fn (string $line): bool => str_starts_with($line, '- missing, tampered,')));
                if (count($paragraphs) !== 1 || $current['structural'] !== str_replace($paragraphs[0], self::LEGACY_REFUSAL, $brief['structural'])) {
                    throw new RuntimeException("{$brief['slug']} has different authored expectations; review them before amending.");
                }
                $old = LabTests::specOf($current);
                $spec = new TestSpec(
                    lab: $old->lab, title: $old->title, brief: $old->brief, structural: $brief['structural'], semantic: $old->semantic,
                    kind: $old->kind, mustUseKinds: $old->mustUseKinds, expectsPause: $old->expectsPause,
                    referenceIds: $old->referenceIds, input: $old->input,
                );
                $revised = $tests->amend($current['id'], $spec,
                    'fancy-service-token 0.2.0 moves the refusal reason to WWW-Authenticate and returns the Fancy error envelope.');
                $tests->requestApproval($revised['id']);
            }
        });
    }

    public function down(): void
    {
        // Authored revisions and their audit history are retained on rollback.
    }
};
