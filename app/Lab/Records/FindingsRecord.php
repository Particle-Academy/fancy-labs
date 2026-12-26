<?php

declare(strict_types=1);

namespace App\Lab\Records;

use App\Lab\Certify\KnownRed;
use Illuminate\Support\Facades\DB;

/** Current local findings, retained marks and audit events, without a public dataset. */
final class FindingsRecord
{
    /** @return array<string,mixed> */
    public function present(): array
    {
        $titles = DB::table('lab_tests')->pluck('title', 'id')->all();
        $known = array_values(array_map(static fn (array $k): array => $k + ['test_title' => $titles[$k['test_id']] ?? null], (new KnownRed)->all()));
        $events = DB::table('lab_known_red_events')->orderByDesc('id')->get()->map(static fn (object $e): array => [
            'test_id' => (int) $e->test_id, 'finding_id' => $e->finding_id, 'action' => $e->action, 'actor' => $e->actor,
            'reason' => $e->reason, 'created_at' => $e->created_at,
        ])->all();

        $markedBy = [];
        foreach ($known as $k) {
            $markedBy[$k['finding_id']][] = $k['test_id'];
        }

        $findings = array_values(array_map(static fn (array $f): array => [
            'id' => $f['id'], 'package' => $f['package'], 'cause' => $f['cause'], 'gap' => $f['gap'],
            'checks' => array_values($f['checks'] ?? []), 'known_red_tests' => $markedBy[$f['id']] ?? [],
        ], KnownRed::findings()));

        $markdown = config('local_deployment.data.kit_site_findings.markdown');
        if ($markdown !== null && ! is_string($markdown)) {
            throw new \RuntimeException('Local findings prose must be a string.');
        }

        return [
            'findings' => $findings,
            'known_red' => $known,
            'known_red_events' => $events,
            'markdown' => $markdown,
            'sources' => ['local deployment findings'],
        ];
    }
}
