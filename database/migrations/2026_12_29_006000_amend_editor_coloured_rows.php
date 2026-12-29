<?php

declare(strict_types=1);

use App\Lab\CodeEditor\CodeEditorBrief;
use App\Lab\CodeEditor\CodeEditorRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $tests = new LabTests;
            $current = $tests->findBySlug(CodeEditorRunner::REFERENCE);
            $updated = $this->spec(CodeEditorBrief::get());
            if ($current === null || $current['digest'] === $updated->digest()) {
                return;
            }
            if ($current['status'] !== LabTests::STATUS_APPROVED || $current['digest'] !== $this->spec(CodeEditorBrief::gutter())->digest()) {
                throw new RuntimeException('The editor has different authored expectations; review before amending coloured rows.');
            }
            $revision = $tests->amend($current['id'], $updated, 'Add independent native-row checks for actual syntax-coloured text and highlight bands at CSS zoom 1, 0.9 and 1.1.');
            $tests->requestApproval($revision['id']);
        });
    }

    private function spec(array $brief): TestSpec
    {
        return new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
            structural: $brief['structural'], semantic: $brief['semantic'], kind: CodeEditorRunner::KIND);
    }

    public function down(): void
    {
        // Keep approved words, digests, runs and the amendment audit intact.
    }
};
