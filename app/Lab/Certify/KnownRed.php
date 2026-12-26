<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\LabOwners;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * KNOWN-RED briefs (owner's ruling, 2026-11-11).
 *
 * - A brief may be marked known-red ONLY against a recorded finding
 *   (private local deployment data) whose cause is a feature that does
 *   not exist yet (`missing_feature`). A defect is a bug to fix and a blocker
 *   waits on a decision; neither excuses a red brief.
 * - A known-red brief never certifies anything.
 * - It blocks ONLY its finding's own package (S11 blocks fancy-cms), until it
 *   passes.
 * - For every other package, including ones it loaded, it does not block while
 *   every failure its latest run recorded matches that finding's checks
 *   (unexplained()). Any other failing check blocks every package.
 * - A brief NOT marked known-red that loaded the package being released must
 *   pass outright (LabCertification).
 * - Every mark and unmark is audited, with the lab acting as the owner.
 */
final class KnownRed
{
    /** @return array<string, array<string,mixed>> */
    public static function findings(): array
    {
        $records = config('local_deployment.data.kit_site_findings.records', []);
        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException('Local findings records must be a list.');
        }
        $findings = [];
        foreach ($records as $finding) {
            if (! is_array($finding)) {
                throw new RuntimeException('Every local finding must be an object.');
            }
            foreach (['id', 'package', 'cause', 'gap'] as $field) {
                if (! is_string($finding[$field] ?? null) || trim($finding[$field]) === '') {
                    throw new RuntimeException('A local finding has an invalid '.$field.'.');
                }
            }
            if (isset($findings[$finding['id']]) || ! is_array($finding['checks'] ?? null) || ! array_is_list($finding['checks'])) {
                throw new RuntimeException('Local findings need unique ids and a check list.');
            }
            foreach ($finding['checks'] as $check) {
                if (! is_array($check) || ! is_string($check['check'] ?? null) || trim($check['check']) === '') {
                    throw new RuntimeException('A local finding has an invalid check.');
                }
                if (isset($check['detail']) && (! is_array($check['detail']) || ! array_is_list($check['detail'])
                    || array_filter($check['detail'], static fn (mixed $item): bool => ! is_string($item)) !== [])) {
                    throw new RuntimeException('Local finding details must be a list of strings.');
                }
            }
            $findings[$finding['id']] = $finding;
        }

        return $findings;
    }

    /** Who marks: the lab, acting as the owner (there is no sign-in; every request acts as the owner). */
    public static function actor(): string
    {
        $email = LabOwners::owner()?->email;

        return 'lab, acting as the owner'.($email ? " ({$email})" : '');
    }

    public function mark(int $testId, string $findingId, string $reason): array
    {
        $finding = self::findings()[$findingId] ?? throw new RuntimeException("No recorded finding {$findingId} (private local deployment data).");
        if ($finding['cause'] !== 'missing_feature') {
            throw new RuntimeException("Finding {$findingId} is a {$finding['cause']}, and only a feature that does not exist yet can make a brief known-red.");
        }
        if (! DB::table('lab_tests')->where('id', $testId)->exists()) {
            throw new RuntimeException("No test {$testId}.");
        }
        if (trim($reason) === '') {
            throw new RuntimeException('A known-red mark needs a reason.');
        }

        DB::transaction(function () use ($testId, $findingId, $reason): void {
            DB::table('lab_known_red')->updateOrInsert(['test_id' => $testId], [
                'finding_id' => $findingId, 'reason' => $reason, 'marked_by' => self::actor(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($testId, $findingId, 'mark', $reason);
        });

        return (array) $this->find($testId);
    }

    public function unmark(int $testId, string $reason): void
    {
        $current = $this->find($testId) ?? throw new RuntimeException("Test {$testId} is not marked known-red.");
        if (trim($reason) === '') {
            throw new RuntimeException('Unmarking needs a reason.');
        }

        DB::transaction(function () use ($testId, $current, $reason): void {
            DB::table('lab_known_red')->where('test_id', $testId)->delete();
            $this->audit($testId, $current['finding_id'], 'unmark', $reason);
        });
    }

    /** @return array{test_id:int, finding_id:string, reason:string, marked_by:string}|null */
    public function find(int $testId): ?array
    {
        $row = DB::table('lab_known_red')->where('test_id', $testId)->first();

        return $row === null ? null : ['test_id' => (int) $row->test_id, 'finding_id' => (string) $row->finding_id, 'reason' => (string) $row->reason, 'marked_by' => (string) $row->marked_by];
    }

    /** @return array<int, array{test_id:int, finding_id:string, reason:string, marked_by:string}> keyed by test id */
    public function all(): array
    {
        $out = [];
        foreach (DB::table('lab_known_red')->orderBy('test_id')->get() as $row) {
            $out[(int) $row->test_id] = ['test_id' => (int) $row->test_id, 'finding_id' => (string) $row->finding_id, 'reason' => (string) $row->reason, 'marked_by' => (string) $row->marked_by];
        }

        return $out;
    }

    /**
     * The failures a finding does NOT explain. Empty means every failure is
     * one of the finding's own checks.
     *
     * @param  list<array<string,mixed>>  $failures
     * @return list<array<string,mixed>>
     */
    public static function unexplained(string $findingId, array $failures): array
    {
        $checks = self::findings()[$findingId]['checks'] ?? [];

        return array_values(array_filter($failures, static function (array $failure) use ($checks): bool {
            foreach ($checks as $check) {
                if (($failure['check'] ?? null) !== $check['check']) {
                    continue;
                }
                foreach ($check['detail'] ?? [] as $needle) {
                    if (! str_contains((string) ($failure['detail'] ?? ''), $needle)) {
                        continue 2;
                    }
                }

                return false;
            }

            return true;
        }));
    }

    /** A revision keeps its predecessor's mark (and the audit stays with the old id). */
    public static function carryTo(int $fromTestId, int $toTestId): void
    {
        DB::table('lab_known_red')->where('test_id', $fromTestId)->update(['test_id' => $toTestId, 'updated_at' => now()]);
    }

    private function audit(int $testId, string $findingId, string $action, string $reason): void
    {
        DB::table('lab_known_red_events')->insert([
            'test_id' => $testId, 'finding_id' => $findingId, 'action' => $action, 'actor' => self::actor(), 'reason' => $reason, 'created_at' => now(),
        ]);
    }
}
