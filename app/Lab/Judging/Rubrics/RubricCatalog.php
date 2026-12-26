<?php

declare(strict_types=1);

namespace App\Lab\Judging\Rubrics;

use App\Lab\Judging\Stats\Scale;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The rubrics in database/data/judging_rubrics.php, validated, digested and
 * frozen per (id, version, variant).
 *
 * Two runs are comparable only if they used the same rubric text (research 7.7),
 * so a version's digest is recorded the first time it is used and a later edit
 * under the same number is refused rather than silently changing what every old
 * score meant.
 */
final class RubricCatalog
{
    private const METHODS = ['checklist', 'flows', 'lcp', 'judged'];

    /** @var array<string, array<string,mixed>> */
    private array $data;

    public function __construct(?array $data = null)
    {
        $this->data = $data ?? require database_path('data/judging_rubrics.php');
    }

    /** @return list<string> */
    public function variants(string $id, ?int $version = null): array
    {
        return array_keys($this->raw($id, $version)['variants']);
    }

    /** @return list<int> every version of a rubric, oldest first */
    public function versions(string $id): array
    {
        $versions = array_map('intval', array_keys($this->data[$id]['versions'] ?? throw new RuntimeException("No rubric '{$id}'.")));
        sort($versions);

        return $versions;
    }

    /** A version, or the rubric's default when none is named. */
    public function get(string $id, string $variant, ?int $version = null): Rubric
    {
        $raw = $this->raw($id, $version);
        if (! isset($raw['variants'][$variant])) {
            throw new RuntimeException("Rubric {$id} has no variant '{$variant}'.");
        }
        $criteria = [];
        foreach ($raw['criteria'] as $cid => $c) {
            foreach (['name', 'weight', 'method', 'unit', 'source'] as $field) {
                if (! isset($c[$field]) || $c[$field] === '') {
                    throw new RuntimeException("Rubric {$id} criterion {$cid} has no {$field}.");
                }
            }
            if (! in_array($c['method'], self::METHODS, true) || ! in_array($c['unit'], ['route', 'site'], true)) {
                throw new RuntimeException("Rubric {$id} criterion {$cid} has an unknown method or unit.");
            }
            $criteria[$cid] = ['name' => (string) $c['name'], 'weight' => (float) $c['weight'], 'method' => $c['method'], 'unit' => $c['unit'], 'source' => (string) $c['source']];
        }
        if (abs(array_sum(array_column($criteria, 'weight')) - 1.0) > 1e-6) {
            throw new RuntimeException("Rubric {$id}'s default weights must sum to 1.");
        }
        if (array_map('floatval', $raw['scale']) !== Scale::LEVELS) {
            throw new RuntimeException("Rubric {$id} must use the five anchored levels.");
        }
        $phrasing = [];
        foreach ($criteria as $cid => $c) {
            if (! in_array($c['method'], ['judged', 'checklist'], true)) {
                continue;
            }
            $p = $raw['variants'][$variant][$cid] ?? null;
            if (! is_array($p) || trim((string) ($p['question'] ?? '')) === '') {
                throw new RuntimeException("Rubric {$id} variant {$variant} does not phrase {$cid}.");
            }
            if ($c['method'] === 'judged' && ! isset($p['levels']) && ! isset($p['deductions'])) {
                throw new RuntimeException("Rubric {$id} variant {$variant} gives {$cid} neither anchors nor deductions.");
            }
            $phrasing[$cid] = $p;
        }
        $definition = ['id' => $id, 'version' => (int) $raw['version'], 'variant' => $variant, 'scale' => Scale::LEVELS, 'criteria' => $criteria, 'phrasing' => $phrasing];
        $digest = hash('sha256', json_encode($definition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return new Rubric($id, (int) $raw['version'], $variant, Scale::LEVELS, $criteria, $phrasing, $digest);
    }

    /** Record the version's digest the first time; refuse a different text under the same number. */
    public function freeze(string $id, string $variant, ?int $version = null): Rubric
    {
        $rubric = $this->get($id, $variant, $version);
        $row = DB::table('judging_rubric_versions')->where(['rubric_id' => $id, 'version' => $rubric->version, 'variant' => $variant])->first();
        if ($row === null) {
            DB::table('judging_rubric_versions')->insert([
                'rubric_id' => $id, 'version' => $rubric->version, 'variant' => $variant, 'digest' => $rubric->digest,
                'definition' => json_encode($rubric->definition(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        } elseif ($row->digest !== $rubric->digest) {
            throw new RuntimeException("Rubric {$id} v{$rubric->version} ({$variant}) was frozen as {$row->digest} and now reads {$rubric->digest}. A used version cannot change: bump its version.");
        }

        return $rubric;
    }

    /** @return array<string,mixed> */
    private function raw(string $id, ?int $version = null): array
    {
        $rubric = $this->data[$id] ?? throw new RuntimeException("No rubric '{$id}'.");
        $version ??= (int) ($rubric['default'] ?? throw new RuntimeException("Rubric {$id} names no default version."));
        $raw = $rubric['versions'][$version] ?? throw new RuntimeException("Rubric {$id} has no version {$version}.");
        if ((int) $raw['version'] !== $version) {
            throw new RuntimeException("Rubric {$id} version {$version} declares itself version {$raw['version']}.");
        }

        return $raw;
    }
}
