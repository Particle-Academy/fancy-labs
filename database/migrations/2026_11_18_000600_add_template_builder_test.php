<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\Template\TemplateBriefs;
use App\Lab\Template\TemplateRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-18, for @particle-academy/fancy-template-ui 0.1.0 (the document
| builder, owner-approved q_52d2323e): template-builder-v1, the first lab test
| covering fancy-template-ui, as a `template` site test with the zero-paid
| template-builder-v1 lane. A headless browser builds a quote template in the
| builder; the exact preview is checked page for page against a direct
| fancy-template + fine-print render. Without it the strict certificate gate
| (owner, 2026-11-10) refuses every release of the builder.
|
| Same audited path as 2026_11_18_000400 (draft, request): an agent approves it
| afterwards with `lab:agent-approve` under q_0c6611d8 (agents may approve
| zero-paid tests). Adds rows only. Idempotent: a slug that exists is skipped,
| which also covers a database where 000400 (now reading each brief's own
| reference) already created it.
*/
return new class extends Migration
{
    public const AUTHOR = 'template-lane';

    public const SLUG = 'template-builder-v1';

    public function up(): void
    {
        if (DB::table('lab_tests')->where('slug', self::SLUG)->exists()) {
            return;
        }
        $b = TemplateBriefs::find(self::SLUG);
        $tests = new LabTests;
        $draft = $tests->draft(new TestSpec(
            lab: TestSpec::LAB_SITES,
            title: $b['title'],
            brief: $b['brief'],
            structural: $b['structural'],
            semantic: $b['semantic'],
            kind: TemplateRunner::KIND,
        ), self::AUTHOR);

        DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => self::SLUG]);
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $b['reference']]]);
        $tests->requestApproval($draft['id']);
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->where('slug', self::SLUG)->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
