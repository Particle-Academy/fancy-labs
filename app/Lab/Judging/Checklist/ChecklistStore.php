<?php

declare(strict_types=1);

namespace App\Lab\Judging\Checklist;

use App\Lab\KitSite\KitBriefs;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Frozen brief checklists. Derived ONCE per brief; a later change to the brief
 * does not move a frozen checklist, because every score made against it would
 * silently change meaning. A new version is an explicit act.
 */
final class ChecklistStore
{
    /** @param array<string,mixed>|null $brief overrides the brief file (a changed brief) */
    public function freeze(string $slug, ?array $brief = null, bool $newVersion = false): array
    {
        $current = $this->current($slug);
        if ($current !== null && ! $newVersion) {
            return $current;
        }
        $brief ??= KitBriefs::find($slug);
        $items = BriefChecklist::derive($brief);
        $digest = self::digest($items);
        if ($current !== null && $current['digest'] === $digest) {
            return $current;
        }
        DB::table('judging_checklists')->insert([
            'brief_slug' => $slug, 'version' => ($current['version'] ?? 0) + 1,
            'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'digest' => $digest, 'derivation' => BriefChecklist::DERIVATION, 'created_at' => now(),
        ]);

        return $this->current($slug) ?? throw new RuntimeException('The checklist was not stored.');
    }

    public function current(string $slug): ?array
    {
        $row = DB::table('judging_checklists')->where('brief_slug', $slug)->orderByDesc('version')->first();

        return $row === null ? null : self::row($row);
    }

    public function byDigest(string $digest): ?array
    {
        $row = DB::table('judging_checklists')->where('digest', $digest)->first();

        return $row === null ? null : self::row($row);
    }

    public function markReviewed(string $slug, int $version, string $by): void
    {
        $n = DB::table('judging_checklists')->where(['brief_slug' => $slug, 'version' => $version])->whereNull('reviewed_by')
            ->update(['reviewed_by' => $by, 'reviewed_at' => now()]);
        if ($n !== 1) {
            throw new RuntimeException("No unreviewed checklist {$slug} v{$version}.");
        }
    }

    /** @param list<array<string,mixed>> $items */
    public static function digest(array $items): string
    {
        return hash('sha256', json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function row(object $row): array
    {
        return ['slug' => $row->brief_slug, 'version' => (int) $row->version, 'items' => json_decode($row->items, true),
            'digest' => $row->digest, 'derivation' => $row->derivation, 'reviewed_by' => $row->reviewed_by, 'reviewed_at' => $row->reviewed_at];
    }
}
