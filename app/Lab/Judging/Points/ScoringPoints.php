<?php

declare(strict_types=1);

namespace App\Lab\Judging\Points;

use App\Lab\Judging\Artifacts\ArtifactPack;
use App\Lab\Judging\Artifacts\KitSiteCollector;
use App\Lab\Judging\Artifacts\SiteCollector;
use App\Lab\Judging\Checklist\ChecklistStore;
use App\Lab\Judging\Checklist\ItemEvaluator;
use App\Lab\Judging\Gates\GateEvaluator;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * A scoring point: one site's artifacts at one moment, with its gates decided
 * and its executable checklist items evaluated. Zero paid: no model is called
 * to make one. Judges score a point later, in their own passes.
 */
final class ScoringPoints
{
    public function __construct(private readonly ?SiteCollector $collector = null, private readonly ChecklistStore $checklists = new ChecklistStore) {}

    /**
     * @param  array<string,mixed>  $site  site.json (+ media)
     * @param  array{kind:string, lane_id?:?int, round?:int, defect_site_id?:?int, builder_model?:?string}  $subject
     */
    public function create(string $briefSlug, array $site, array $subject, ?callable $say = null): array
    {
        $brief = KitBriefs::find($briefSlug);
        $checklist = $this->checklists->freeze($briefSlug);
        $kind = $subject['kind'];
        if (! in_array($kind, ['lane', 'reference', 'defect'], true)) {
            throw new RuntimeException("Unknown scoring subject '{$kind}'.");
        }
        $round = (int) ($subject['round'] ?? 0);
        $dir = rtrim((string) config('judging.artifacts_root'), '/').'/points/'.$briefSlug.'/'.$kind.'-'.($subject['lane_id'] ?? $subject['defect_site_id'] ?? 'ref').'-r'.$round.'-'.bin2hex(random_bytes(4));

        $collected = ($this->collector ?? app(SiteCollector::class))->collect($site, $brief, $dir, $say);
        $gates = GateEvaluator::evaluate($collected['collection'], $collected['inspection'], $collected['measures'], $site,
            KitSiteCollector::briefedRoutes($brief), KitReferenceSites::nodeTypes());
        File::put($dir.'/gates.json', json_encode($gates, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $pack = new ArtifactPack($dir, $collected['measures'], $gates);
        $items = [];
        foreach ($checklist['items'] as $item) {
            if ($item['kind'] === 'executable') {
                $items[] = ItemEvaluator::evaluate($item, $collected['inspection'], $pack);
            }
        }
        $siteDigest = hash('sha256', json_encode(array_diff_key($site, ['media' => true]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $id = DB::table('judging_points')->insertGetId([
            'subject_kind' => $kind, 'lane_id' => $subject['lane_id'] ?? null, 'round' => $round,
            'defect_site_id' => $subject['defect_site_id'] ?? null, 'brief_slug' => $briefSlug,
            'builder_model' => $subject['builder_model'] ?? null, 'artifact_dir' => $dir,
            'artifact_hashes' => json_encode($pack->hashes(), JSON_THROW_ON_ERROR),
            'gates' => json_encode($gates, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'measures' => json_encode(self::summary($collected['measures'], $collected['collection']), JSON_THROW_ON_ERROR),
            'site_digest' => $siteDigest, 'created_at' => now(),
        ]);

        return $this->get($id);
    }

    public function get(int $id): array
    {
        $row = DB::table('judging_points')->find($id) ?? throw new RuntimeException("No scoring point {$id}.");
        $measures = is_file($row->artifact_dir.'/measures.json') ? (json_decode((string) file_get_contents($row->artifact_dir.'/measures.json'), true) ?? []) : [];

        return [
            'id' => (int) $row->id, 'kind' => $row->subject_kind, 'lane_id' => $row->lane_id === null ? null : (int) $row->lane_id,
            'round' => (int) $row->round, 'defect_site_id' => $row->defect_site_id === null ? null : (int) $row->defect_site_id,
            'brief' => $row->brief_slug, 'builder_model' => $row->builder_model, 'dir' => $row->artifact_dir,
            'hashes' => json_decode($row->artifact_hashes, true), 'gates' => json_decode($row->gates, true),
            'items' => json_decode($row->items, true), 'summary' => json_decode($row->measures, true),
            'measures' => $measures, 'site_digest' => $row->site_digest,
        ];
    }

    public function pack(array $point): ArtifactPack
    {
        return new ArtifactPack($point['dir'], $point['measures'], $point['gates']);
    }

    public function inspection(array $point): array
    {
        return is_file($point['dir'].'/inspection.json') ? (json_decode((string) file_get_contents($point['dir'].'/inspection.json'), true) ?? []) : [];
    }

    /** The lane's latest point at a round, if any. */
    public function forLane(int $laneId, int $round): ?array
    {
        $id = DB::table('judging_points')->where(['subject_kind' => 'lane', 'lane_id' => $laneId, 'round' => $round])->orderByDesc('id')->value('id');

        return $id === null ? null : $this->get((int) $id);
    }

    /** @return array<string,mixed> */
    private static function summary(array $measures, array $collection): array
    {
        $lcp = array_values(array_filter(array_map(static fn ($r) => $r['vitals']['lcp_ms'] ?? null, $measures['routes'] ?? []), static fn ($v) => $v !== null));
        $cls = array_values(array_filter(array_map(static fn ($r) => $r['vitals']['cls'] ?? null, $measures['routes'] ?? []), static fn ($v) => $v !== null));
        sort($lcp);

        return ['served' => $collection['served'] ?? false, 'routes' => count($measures['routes'] ?? []),
            'lcp_ms_median' => $lcp === [] ? null : $lcp[intdiv(count($lcp), 2)], 'cls_max' => $cls === [] ? null : max($cls),
            'validator' => $measures['validator'] ?? null];
    }
}
