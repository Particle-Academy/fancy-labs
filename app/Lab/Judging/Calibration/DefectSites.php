<?php

declare(strict_types=1);

namespace App\Lab\Judging\Calibration;

use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Seeded-defect sites as audited lab data: who made it, why, from which
 * reference (by digest), exactly what changed, and the resulting site. Rows are
 * append-only; the same defect at the same severity on the same reference is
 * made once.
 */
final class DefectSites
{
    public function create(string $briefSlug, string $defect, string $severity, string $by, string $reason): array
    {
        if (trim($by) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('A seeded defect records who made it and why.');
        }
        $brief = KitBriefs::find($briefSlug);
        $reference = KitReferenceSites::site($brief);
        $refDigest = self::digest($reference);
        $existing = DB::table('judging_defect_sites')->where(['brief_slug' => $briefSlug, 'defect_id' => $defect, 'severity' => $severity, 'reference_digest' => $refDigest])->value('id');
        if ($existing !== null) {
            return $this->get((int) $existing);
        }
        ['site' => $site, 'change' => $change] = DefectLibrary::apply($defect, $severity, $reference, $brief);
        [$kind, $target] = DefectLibrary::DEFECTS[$defect]['target'];
        $id = DB::table('judging_defect_sites')->insertGetId([
            'brief_slug' => $briefSlug, 'defect_id' => $defect, 'severity' => $severity, 'target_kind' => $kind, 'target_id' => $target,
            'reference_digest' => $refDigest, 'site_digest' => self::digest($site),
            'site' => json_encode($site, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'change' => json_encode($change, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_by' => $by, 'reason' => $reason, 'created_at' => now(),
        ]);

        return $this->get($id);
    }

    public function get(int $id): array
    {
        $row = DB::table('judging_defect_sites')->find($id) ?? throw new RuntimeException("No defect site {$id}.");
        $site = json_decode($row->site, true);
        // site.json's `forms` is an object even when empty; JSON decoding to an
        // array would hand the host a list.
        $site['forms'] = (object) ($site['forms'] ?? []);

        return ['id' => (int) $row->id, 'brief' => $row->brief_slug, 'defect' => $row->defect_id, 'severity' => $row->severity,
            'target_kind' => $row->target_kind, 'target_id' => $row->target_id, 'reference_digest' => $row->reference_digest,
            'site_digest' => $row->site_digest, 'site' => $site, 'change' => json_decode($row->change, true),
            'created_by' => $row->created_by, 'reason' => $row->reason, 'created_at' => $row->created_at];
    }

    public static function digest(array $site): string
    {
        return hash('sha256', json_encode(array_diff_key($site, ['media' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
