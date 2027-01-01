<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Reviewed legacy-observation corrections; never writes rows or artifacts. */
final class PythonCoverageCorrections
{
    private readonly array $records;

    private readonly array $bindings;

    private array $bindingByEvent = [];

    private readonly bool $deploymentPolicy;

    private ?array $missingDeploymentRecords = null;

    public function __construct(?array $records = null, ?array $bindings = null, ?array $reviewers = null)
    {
        $this->deploymentPolicy = $records === null;
        if (($records === null) !== ($bindings === null)) {
            throw new RuntimeException('Fixture Python correction policy requires explicit event and binding lists.');
        }
        $this->records = $records ?? require dirname(__DIR__, 3).'/database/data/python_coverage_corrections.php';
        $this->bindings = $bindings ?? require dirname(__DIR__, 3).'/database/data/python_coverage_canonical_bindings.php';
        $reviewers ??= (array) config('local_deployment.data.python_coverage.reviewers', []);
        if (! array_is_list($this->records)) {
            throw new RuntimeException('Python correction events must be an append-only list.');
        }
        $ids = $targets = [];
        foreach ($this->records as $record) {
            if (! is_array($record) || ! is_string($record['id'] ?? null) || preg_match('/^python-[a-z0-9-]{1,120}$/', $record['id']) !== 1 || isset($ids[$record['id']])) {
                throw new RuntimeException('Python correction has an invalid or duplicate event id.');
            }
            $ids[$record['id']] = true;
            foreach (['test_id', 'revision', 'run_id', 'lane_id'] as $field) {
                if (! is_int($record[$field] ?? null) || $record[$field] < 1) {
                    throw new RuntimeException('Python correction must name one exact test revision and lane.');
                }
            }
            foreach (['digest', 'report_sha256', 'used_sha256', 'evidence_sha256', 'original_python_sha256'] as $field) {
                if (! is_string($record[$field] ?? null) || preg_match('/^[0-9a-f]{64}$/', $record[$field]) !== 1) {
                    throw new RuntimeException('Python correction has missing evidence fingerprints.');
                }
            }
            $package = $record['package'] ?? [];
            $keys = is_array($package) ? array_keys($package) : [];
            sort($keys);
            if ($keys !== ['ecosystem', 'name', 'reference', 'repo', 'version'] || $package['ecosystem'] !== 'pypi'
                || ! is_string($package['repo']) || preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/', $package['repo']) !== 1
                || ! is_string($package['name']) || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $package['name']) !== 1
                || ! is_string($package['version']) || $package['version'] === ''
                || ($package['reference'] !== null && (! is_string($package['reference']) || preg_match('/^[0-9a-f]{40}$/', $package['reference']) !== 1))) {
                throw new RuntimeException('Python correction must name one complete Python package tuple.');
            }
            $target = $record['lane_id'].':'.CanonicalJson::hashValue($package);
            if (isset($targets[$target])) {
                throw new RuntimeException('Python correction duplicates an observation.');
            }
            $targets[$target] = true;
            $approval = $record['approval'] ?? [];
            if (! is_string($approval['from'] ?? null) || ! isset($reviewers[$approval['from']]) || ($approval['address'] ?? null) !== $reviewers[$approval['from']]
                || ! is_string($approval['message_id'] ?? null) || preg_match('/^msg_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $approval['message_id']) !== 1
                || ! is_string($record['reason'] ?? null) || strlen($record['reason']) < 20) {
                throw new RuntimeException('Python correction lacks its individual reviewed approval.');
            }
        }
        if (! array_is_list($this->bindings)) {
            throw new RuntimeException('Python canonical bindings must be an append-only list.');
        }
        $bindingIds = [];
        foreach ($this->bindings as $binding) {
            $keys = is_array($binding) ? array_keys($binding) : [];
            sort($keys);
            if (! is_array($binding) || ! is_string($binding['id'] ?? null)
                || $keys !== ['approval', 'event_id', 'event_sha256', 'id', 'report_sha256', 'schema', 'used_sha256']
                || preg_match('/^canonical-python-[a-z0-9-]{1,140}$/D', $binding['id']) !== 1
                || isset($bindingIds[$binding['id']]) || ! is_string($binding['event_id'] ?? null) || ! isset($ids[$binding['event_id']])
                || isset($this->bindingByEvent[$binding['event_id']]) || ($binding['schema'] ?? null) !== CanonicalJson::SCHEMA) {
                throw new RuntimeException('Python canonical binding registry has an invalid, duplicate, orphan or unknown-schema entry.');
            }
            foreach (['event_sha256', 'report_sha256', 'used_sha256'] as $field) {
                if (! is_string($binding[$field] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $binding[$field]) !== 1) {
                    throw new RuntimeException('Python canonical binding lacks an exact fingerprint.');
                }
            }
            $approval = $binding['approval'] ?? [];
            if (! is_string($approval['from'] ?? null) || ! isset($reviewers[$approval['from']]) || ($approval['address'] ?? null) !== $reviewers[$approval['from']]
                || ! is_string($approval['message_id'] ?? null) || preg_match('/^msg_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $approval['message_id']) !== 1) {
                throw new RuntimeException('Python canonical binding lacks its reviewed approval.');
            }
            $bindingIds[$binding['id']] = true;
            $this->bindingByEvent[$binding['event_id']] = $binding;
        }
    }

    public function records(?string $package = null): array
    {
        return array_values(array_filter($this->records, static fn (array $r): bool => $package === null || $r['package']['repo'] === $package));
    }

    /**
     * The corrections whose evidence is this run. Certifying their package reads
     * the run, its lane and its import artifact again, however old they are, so a
     * run named here is never deleted. Read from the public packet as well: it
     * names the same runs where the deployment policy is not installed.
     *
     * @return list<string>
     */
    public static function citing(object $run): array
    {
        $root = dirname(__DIR__, 3);
        $packet = json_decode((string) file_get_contents($root.'/docs/coverage/python-setup-2026-11-20.json'), true, flags: JSON_THROW_ON_ERROR);
        $ids = [];
        foreach ([...(array) require $root.'/database/data/python_coverage_corrections.php', ...$packet['items']] as $target) {
            if ((int) ($target['run_id'] ?? 0) === (int) $run->id && ($target['digest'] ?? null) === $run->digest) {
                $ids[(string) $target['id']] = true;
            }
        }

        return array_keys($ids);
    }

    public function bindings(?string $package = null): array
    {
        $ids = array_column($this->records($package), 'id');

        return array_values(array_filter($this->bindings, static fn (array $b): bool => in_array($b['event_id'], $ids, true)));
    }

    /** Called with the reviewed deployment base: existing events are immutable. */
    public static function assertAppendOnly(array $before, array $after): void
    {
        if (count($after) < count($before)) {
            throw new RuntimeException('Python correction history cannot be removed.');
        }
        foreach ($before as $index => $event) {
            if ($event !== $after[$index]) {
                throw new RuntimeException('Python correction history cannot be changed or reordered.');
            }
        }
    }

    /** Legacy audit hash retained for the original approval bundle; never a binding fallback. */
    public static function fingerprint(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function bindingFor(array $record): array
    {
        $binding = $this->bindingByEvent[$record['id']] ?? null;
        if ($binding === null || $binding['event_sha256'] !== CanonicalJson::hashValue($record)) {
            throw new RuntimeException('Python correction canonical binding is missing or its approved event changed; certification refused.');
        }

        return $binding;
    }

    /** Bound raw JSON before allocating a decoded report or stored-use tree. */
    private function canonicalBinding(array $record, object $row, ?array $used = null): void
    {
        $binding = $this->bindingFor($record);
        if (! is_string($row->report ?? null) || ! is_string($row->used ?? null)
            || $binding['report_sha256'] !== CanonicalJson::hashJson($row->report)
            || $binding['used_sha256'] !== CanonicalJson::hashJson($row->used)
            || ($used !== null && $binding['used_sha256'] !== CanonicalJson::hashValue($used))) {
            throw new RuntimeException('Python historical correction bindings changed; certification refused.');
        }
    }

    /** A plan consumes only corrections of its own package's observations. */
    public function assertBindings(?string $package = null): void
    {
        $this->assertLocalPolicy($package);
        foreach ($this->records($package) as $record) {
            $this->assertRecord($record);
        }
    }

    /** Every event is checked, including when an unrelated package can certify. */
    public function health(): array
    {
        $events = [];
        foreach ($this->missingDeploymentRecords() as $target) {
            $events[] = ['id' => $target['id'], 'package' => $target['package']['repo'], 'ok' => false,
                'problem' => 'Historical correction requires its original local deployment policy; certification refused.'];
        }
        foreach ($this->records as $record) {
            $problem = null;
            try {
                $this->assertRecord($record);
            } catch (PythonCorrectionRefusal $e) {
                $problem = $e->getMessage();
            }
            $events[] = ['id' => $record['id'], 'package' => $record['package']['repo'], 'ok' => $problem === null, 'problem' => $problem];
        }

        return ['ok' => ! in_array(false, array_column($events, 'ok'), true), 'events' => $events];
    }

    private function assertRecord(array $record): void
    {
        try {
            $row = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
                ->join('lab_tests', 'lab_tests.id', '=', 'lab_runs.test_id')->where('lab_lanes.id', $record['lane_id'])
                ->select('lab_lanes.id as lane_id', 'lab_lanes.run_id', 'lab_lanes.report', 'lab_lanes.used', 'lab_tests.id as test_id',
                    'lab_tests.revision', 'lab_tests.digest', 'lab_runs.digest as run_digest')->first();
            if ($row === null || $row->used === null || $row->digest !== $row->run_digest) {
                throw new RuntimeException('Python correction target is missing or its historical revision changed; certification refused.');
            }
            $this->canonicalBinding($record, $row);
            $used = json_decode($row->used, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($used) || ! array_is_list($used)) {
                throw new RuntimeException('Python correction has no original stored use evidence.');
            }
            $this->apply(['id' => $row->test_id, 'revision' => $row->revision, 'digest' => $row->digest], $row, $used, $record['package']['repo']);
            // Derive the artifact path from the configured lab root and integer
            // lane id, never from a filename or path in the historical report.
            $file = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$record['lane_id'].'/http-guard-fastapi-loaded.json';
            if (! is_file($file) || hash_file('sha256', $file) !== $record['original_python_sha256']) {
                throw new RuntimeException('Python correction original artifact is missing or changed; certification refused.');
            }
            $report = json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
            if (json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) != ($report['loaded_python'] ?? null)) {
                throw new RuntimeException('Python correction artifact differs from its persisted import evidence.');
            }
        } catch (Throwable $e) {
            $detail = $e instanceof RuntimeException ? $e->getMessage() : 'The original correction evidence could not be read.';
            throw new PythonCorrectionRefusal($record['id'].' ('.$record['package']['repo'].'): '.$detail, previous: $e);
        }
    }

    public function apply(array $test, object $row, array $used, ?string $package = null): array
    {
        $this->assertLocalPolicy($package);
        $out = $used;
        foreach ($this->records($package) as $record) {
            if ($record['lane_id'] !== (int) $row->lane_id) {
                continue;
            }
            $this->canonicalBinding($record, $row, $used);
            $report = is_string($row->report) ? json_decode($row->report, true, flags: JSON_THROW_ON_ERROR) : null;
            $python = $report['loaded_python'] ?? $report['coverage']['python'] ?? null;
            if (! is_array($python) || ! is_array($python['distributions'] ?? null) || array_key_exists('schema', $python)) {
                throw new RuntimeException('A legacy Python correction cannot erase modern or missing execution evidence.');
            }
            if ($record['test_id'] !== (int) $test['id'] || $record['revision'] !== (int) $test['revision'] || $record['digest'] !== $test['digest']
                || $record['run_id'] !== (int) $row->run_id) {
                throw new RuntimeException('Python historical correction bindings changed; certification refused.');
            }
            $tuple = CanonicalJson::hashValue($record['package']);
            $imports = array_filter($python['distributions'], static fn (mixed $d): bool => is_array($d)
                && ($d['name'] ?? null) === $record['package']['name'] && ($d['version'] ?? null) === $record['package']['version']
                && ($d['commit'] ?? null) === $record['package']['reference']);
            if (count($imports) !== 1) {
                throw new RuntimeException('Python correction tuple is absent or ambiguous in its original import evidence.');
            }
            $matches = array_filter($used, static fn (array $entry): bool => CanonicalJson::hashValue($entry) === $tuple);
            if (count($matches) !== 1) {
                throw new RuntimeException('Python historical correction no longer identifies exactly one observation.');
            }
            $out = array_values(array_filter($out, static fn (array $entry): bool => CanonicalJson::hashValue($entry) !== $tuple));
        }

        return $out;
    }

    private function assertLocalPolicy(?string $package): void
    {
        foreach ($this->missingDeploymentRecords() as $target) {
            if ($package === null || $target['package']['repo'] === $package) {
                throw new PythonCorrectionRefusal('Historical correction requires its original local deployment policy; certification refused.');
            }
        }
    }

    /** Exact portable target identities remain public; reviewer identities do not. */
    private function missingDeploymentRecords(): array
    {
        if (! $this->deploymentPolicy) {
            return [];
        }
        if ($this->missingDeploymentRecords !== null) {
            return $this->missingDeploymentRecords;
        }
        $packet = json_decode(file_get_contents(dirname(__DIR__, 3).'/docs/coverage/python-setup-2026-11-20.json'), true, flags: JSON_THROW_ON_ERROR);
        $present = array_column($this->records, 'id');
        $missing = [];
        foreach ($packet['items'] as $target) {
            if (in_array($target['id'], $present, true)) {
                continue;
            }
            $exists = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
                ->join('lab_tests', 'lab_tests.id', '=', 'lab_runs.test_id')
                ->where('lab_lanes.id', $target['lane_id'])->where('lab_runs.id', $target['run_id'])
                ->where('lab_tests.id', $target['test_id'])->where('lab_tests.revision', $target['revision'])
                ->where('lab_tests.digest', $target['digest'])->where('lab_runs.digest', $target['digest'])->exists();
            if ($exists) {
                $missing[] = $target;
            }
        }

        return $this->missingDeploymentRecords = $missing;
    }
}
