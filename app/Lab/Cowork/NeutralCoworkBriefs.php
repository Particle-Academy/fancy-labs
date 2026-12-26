<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** A public wording change creates an audited revision, never rewrites history. */
final class NeutralCoworkBriefs
{
    public static function revise(): void
    {
        $replacements = config('local_deployment.data.terminology', []);
        if (! is_array($replacements)) {
            throw new RuntimeException('Local terminology replacements must be a map.');
        }
        foreach ($replacements as $from => $to) {
            if (! is_string($from) || $from === '' || ! is_string($to)) {
                throw new RuntimeException('Local terminology replacements must contain non-empty source strings and string replacements.');
            }
        }
        DB::transaction(static function () use ($replacements): void {
            $tests = new LabTests;
            foreach ([...CoworkBriefs::all(), ...CoworkBriefs::node(), ...CoworkBriefs::python()] as $brief) {
                $current = $tests->findBySlug($brief['slug']);
                if ($current === null) {
                    continue;
                }
                $definition = $original = array_intersect_key($current, array_flip(['title', 'brief', 'structural', 'semantic']));
                foreach ($definition as $field => $words) {
                    $definition[$field] = strtr($words, $replacements);
                }
                if ($definition === $original) {
                    continue;
                }
                $spec = new TestSpec(lab: TestSpec::LAB_SITES, title: $definition['title'], brief: $definition['brief'],
                    structural: $definition['structural'], semantic: $definition['semantic'], kind: 'cowork');
                if ($current['digest'] === $spec->digest()) {
                    continue;
                }
                if ($current['status'] !== LabTests::STATUS_APPROVED) {
                    throw new RuntimeException('A pending co-work revision needs review before the neutral wording can be amended.');
                }
                $new = $tests->amend((int) $current['id'], $spec, 'Use neutral mirrored co-work terminology; all scenarios, checks and limits remain unchanged.');
                $tests->requestApproval((int) $new['id']);
            }
        });
    }
}
