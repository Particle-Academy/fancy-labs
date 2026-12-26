<?php

declare(strict_types=1);

namespace App\Lab\Screens;

use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\DB;

/** GC coordination uses the existing fixture-build and candidate-transaction locks. */
final class ScreensRetention
{
    public static function owns(string $path): bool
    {
        $root = ScreensPackages::availableRoot();
        if ($root === null) {
            return false;
        }
        $normal = static fn (string $value): string => PHP_OS_FAMILY === 'Windows' ? strtolower(SafePaths::norm($value)) : SafePaths::norm($value);

        return str_starts_with($normal($path), rtrim($normal($root), '/').'/');
    }

    public static function locks(): array
    {
        return [rtrim(ScreensPackages::root(), '/\\').'/fixture.lock', (string) config('lab.certify.candidates').'.lock'];
    }

    /** Check again under both locks immediately before deletion, not only in the preview. */
    public static function reason(string $path): ?string
    {
        $unfinished = DB::table('lab_runs as r')->join('lab_tests as t', 't.id', '=', 'r.test_id')
            ->where('t.kind', ScreensRunner::KIND)
            ->where(static function ($query): void {
                $query->whereNotIn('r.state', ['done', 'failed', 'cancelled'])->orWhereNull('r.finished_at')
                    ->orWhereExists(static function ($lanes): void {
                        $lanes->selectRaw('1')->from('lab_lanes as l')->whereColumn('l.run_id', 'r.id')
                            ->where(static fn ($active) => $active->whereIn('l.status', ['queued', 'running'])->orWhereNull('l.finished_at'));
                    });
            })->exists();
        if ($unfinished) {
            return 'an unfinished Screens run may still use this retained fixture or candidate';
        }
        $file = (string) config('lab.certify.candidates');
        if (! is_file($file)) {
            return null;
        }
        $record = json_decode((string) file_get_contents($file), true);
        if (! is_array($record)) {
            return 'the candidate registry cannot be read, so Screens artifacts are preserved';
        }
        $named = false;
        $path = strtolower(SafePaths::norm($path));
        array_walk_recursive($record, static function ($value) use ($path, &$named): void {
            if (is_string($value) && (str_contains($value, '/') || str_contains($value, '\\'))) {
                $value = strtolower(SafePaths::norm($value));
                $named = $named || $value === $path || str_starts_with($value, $path.'/') || str_starts_with($path, $value.'/');
            }
        });

        return $named ? 'the current candidate record names this artifact' : null;
    }
}
