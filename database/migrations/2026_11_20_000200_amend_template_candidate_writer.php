<?php

declare(strict_types=1);

use App\Lab\Template\TemplateBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OLD = 'written by the released fine-print';

    private const NEW = 'written by the fine-print candidate when installed, otherwise its released version';

    public function up(): void
    {
        DB::transaction(function (): void {
            $tests = new LabTests;
            foreach (TemplateBriefs::all() as $brief) {
                $current = $tests->findBySlug($brief['slug']);
                if ($current === null) {
                    throw new RuntimeException('A template test is missing; review the lab state before amending.');
                }
                if ($current['structural'] === $brief['structural']) {
                    continue;
                }
                if (substr_count($brief['structural'], self::NEW) !== 1
                    || $current['structural'] !== str_replace(self::NEW, self::OLD, $brief['structural'])) {
                    throw new RuntimeException('The template test has different authored expectations; review them before amending.');
                }
                $old = LabTests::specOf($current);
                $spec = new TestSpec(lab: $old->lab, title: $old->title, brief: $old->brief, structural: $brief['structural'], semantic: $old->semantic,
                    kind: $old->kind, mustUseKinds: $old->mustUseKinds, expectsPause: $old->expectsPause, referenceIds: $old->referenceIds, input: $old->input);
                $revised = $tests->amend($current['id'], $spec,
                    'Template hosts must load the fine-print candidate when installed. Wording approved by fancy in the recorded maintainer review. Rendering checks unchanged.');
                $tests->requestApproval($revised['id']);
            }
        });
    }

    public function down(): void
    {
        // Keep the authored revisions and their audit history.
    }
};
