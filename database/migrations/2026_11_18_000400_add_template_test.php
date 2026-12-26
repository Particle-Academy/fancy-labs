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
| 2026-11-18, for fancy-template 0.5.0 ($spread and the editor envelope key,
| document builder phase 0): template-quote-v1, the first lab test covering
| fancy-template, as a `template` site test with the zero-paid template-v1
| lane. Until now no benchmark covered fancy-template, so the strict
| certificate gate (owner, 2026-11-10) refused every release of it.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves it afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `template-lane`. Adds rows only, no table. Idempotent: a slug that exists is
| skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'template-lane';

    public function up(): void
    {
        foreach (TemplateBriefs::all() as $b) {
            if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
                continue;
            }

            $tests = new LabTests;
            $draft = $tests->draft(new TestSpec(
                lab: TestSpec::LAB_SITES,
                title: $b['title'],
                brief: $b['brief'],
                structural: $b['structural'],
                semantic: $b['semantic'],
                kind: TemplateRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            // Each brief names its own reference (template-v1, template-builder-v1).
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $b['reference'] ?? TemplateRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(TemplateBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
