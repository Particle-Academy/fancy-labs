<?php

declare(strict_types=1);

namespace Tests\Feature\Records;

use App\Lab\Records\CliSurfaces;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The drift guard for the owner's rule (2026-11-12): "the ui needs to be in sync
 * with whatever you do via cli". The next `lab:*`, `judging:*` or `council:*`
 * command, and the next kind of file a run writes, cannot ship without saying
 * which page shows it: CliSurfaces is the explicit map, and this fails when it
 * is incomplete, stale, or names a page that does not exist.
 */
final class CliSurfacesTest extends TestCase
{
    /** @return list<string> */
    private function commands(): array
    {
        $names = array_values(array_filter(array_keys(Artisan::all()), static function (string $name): bool {
            foreach (CliSurfaces::PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    return true;
                }
            }

            return false;
        }));
        sort($names);

        return $names;
    }

    /** @return list<string> every GET route's URI */
    private function getRoutes(): array
    {
        $uris = [];
        foreach (Route::getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true)) {
                $uris[] = $route->uri();
            }
        }

        return $uris;
    }

    public function test_every_command_has_a_surface_or_says_why_not(): void
    {
        $commands = $this->commands();

        // The instrument, checked: a scan that found nothing would pass.
        $this->assertGreaterThan(30, count($commands), 'found only '.count($commands).' lab/judging/council commands');

        $missing = array_values(array_diff($commands, array_keys(CliSurfaces::COMMANDS)));
        $this->assertSame([], $missing, 'These commands have no entry in App\Lab\Records\CliSurfaces::COMMANDS. Build the page that shows what they do, then register it.');
    }

    public function test_no_entry_names_a_command_that_no_longer_exists(): void
    {
        $stale = array_values(array_diff(array_keys(CliSurfaces::COMMANDS), $this->commands()));
        $this->assertSame([], $stale, 'Stale CliSurfaces entries: an entry for nothing is a claim nobody checks.');
    }

    public function test_every_entry_either_names_pages_or_gives_a_reason(): void
    {
        foreach (CliSurfaces::COMMANDS as $command => $entry) {
            $pages = $entry['pages'] ?? null;
            $none = $entry['none'] ?? null;
            $this->assertTrue(($pages !== null) !== ($none !== null), "{$command}: exactly one of pages or none");
            if ($pages !== null) {
                $this->assertNotEmpty($pages, $command);
                $this->assertNotSame('', trim((string) ($entry['shows'] ?? '')), "{$command}: say what the page shows");
            } else {
                $this->assertGreaterThan(40, strlen((string) $none), "{$command}: a reason, not a shrug");
            }
        }
    }

    public function test_every_page_named_is_a_registered_get_route(): void
    {
        $routes = $this->getRoutes();
        $named = [];
        foreach (CliSurfaces::COMMANDS as $entry) {
            $named = [...$named, ...($entry['pages'] ?? [])];
        }
        foreach (CliSurfaces::ARTIFACTS as $where) {
            $named[] = $where['page'];
        }

        $this->assertNotEmpty($named);
        $unknown = array_values(array_diff(array_unique($named), $routes));
        $this->assertSame([], $unknown, 'CliSurfaces names pages that are not GET routes.');
    }

    /** @return list<string> */
    private function writerLiterals(): array
    {
        $found = [];
        $visited = 0;
        foreach (CliSurfaces::WRITERS as $dir) {
            $root = base_path($dir);
            if (is_file($root)) {
                $files = [new \SplFileInfo($root)];
            } else {
                $this->assertDirectoryExists($root, "writer source {$dir} is gone: update CliSurfaces::WRITERS");
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            }
            foreach ($files as $file) {
                if (! preg_match('/\.(php|mjs)$/', $file->getFilename()) || str_contains($file->getPathname(), 'node_modules')) {
                    continue;
                }
                $visited++;
                preg_match_all(CliSurfaces::LITERAL, (string) file_get_contents($file->getPathname()), $m);
                foreach ($m[1] as $literal) {
                    $found[CliSurfaces::normalise($literal)] = true;
                }
            }
        }
        $this->assertGreaterThan(20, $visited, "the writer scan visited only {$visited} files");

        return array_keys($found);
    }

    public function test_every_file_name_a_writer_uses_is_an_artifact_type_or_declared_not_one(): void
    {
        $names = $this->writerLiterals();
        $this->assertGreaterThan(20, count($names), 'the writer scan found almost no file names');

        $unknown = array_values(array_filter($names, static fn (string $n): bool => ! CliSurfaces::recognisesName($n) && ! array_key_exists($n, CliSurfaces::NOT_ARTIFACTS)));
        sort($unknown);

        $this->assertSame([], $unknown, 'A run writer names a file no CliSurfaces::ARTIFACTS type recognises. Give it a surface (or say in NOT_ARTIFACTS why it is not an artifact).');
    }

    public function test_no_not_artifact_entry_is_stale(): void
    {
        $stale = array_values(array_diff(array_keys(CliSurfaces::NOT_ARTIFACTS), $this->writerLiterals()));
        $this->assertSame([], $stale, 'NOT_ARTIFACTS lists names no writer uses any more.');
    }

    public function test_the_scan_catches_a_new_artifact(): void
    {
        // The instrument, proven: a writer line for a file nobody registered
        // matches the literal pattern, normalises, and is NOT recognised.
        $line = "File::put(\$runDir.'/lighthouse-report.json', \$json);";
        $this->assertSame(1, preg_match(CliSurfaces::LITERAL, $line, $m));
        $this->assertSame('lighthouse-report.json', CliSurfaces::normalise($m[1]));
        $this->assertFalse(CliSurfaces::recognisesName('lighthouse-report.json'));

        $template = 'const file = join(dir, `${slug}-${width}.webm`);';
        $this->assertSame(0, preg_match(CliSurfaces::LITERAL, $template), 'not an artifact extension: the pattern must say which extensions it watches');

        // ...and the shapes it does recognise.
        $this->assertTrue(CliSurfaces::recognisesName('*-*.png'));
        $this->assertSame('*.ssr.html', CliSurfaces::normalise('/${slug}.ssr.html'));
        $this->assertSame('*-result.json', CliSurfaces::normalise('/{$name}-result.json'));
    }

    public function test_classification_covers_what_real_runs_write(): void
    {
        // The shapes a kit lane and a scoring point actually leave on disk
        // (measured on flabs.gen, lane 491, lane 530 and point 19, 2026-11-12).
        $kit = ['screenshots/home-375.png', 'screenshots/copilot-1280.png', 'inspect-result.json', 'copilot-result.json', 'inspect-job.json', 'copilot-job.json',
            'site.json', 'media/abc.webp', 'ssr-coverage.json', 'relay-coverage.json', 'ssr-coverage/coverage-1-2-0.json', 'relay-coverage/coverage-1-2-0.json',
            'inspect.log', 'copilot.log', 'php-server.log', 'ssr-server.log', 'php-server.log.meta.json', 'ssr-server.log.meta.json', 'server-pump-error.json', 'classes.log', 'site.sqlite'];
        foreach ($kit as $path) {
            $this->assertNotNull(CliSurfaces::classify('kit-run', $path), "kit-run: {$path}");
        }
        $point = ['captures/home-375.png', 'captures/home-focus.png', 'inspector-screenshots/home-768.png', 'html/home.html', 'html/home.ssr.html', 'gates.json',
            'gates-result.json', 'gates-job.json', 'gates.log', 'inspection.json', 'inspect-result.json', 'inspect-job.json', 'inspect.log', 'measures.json',
            'serve/site.json', 'serve/php-server.log', 'serve/ssr-server.log', 'serve/php-server.log.meta.json', 'serve/ssr-server.log.meta.json', 'serve/server-pump-error.json', 'serve/classes.log', 'serve/site.sqlite', 'serve/ssr-coverage/coverage-1.json', 'serve/media/x.webp'];
        foreach ($point as $path) {
            $this->assertNotNull(CliSurfaces::classify('judging-point', $path), "judging-point: {$path}");
        }
        $this->assertSame('ssr-html', CliSurfaces::classify('judging-point', 'html/home.ssr.html')['type'], 'SSR HTML is its own type, not rendered HTML');
        $this->assertNull(CliSurfaces::classify('kit-run', '../.env'));
        $this->assertNull(CliSurfaces::classify('kit-run', '.meta.json'), 'A concatenated suffix is not a standalone artifact.');
        $this->assertNull(CliSurfaces::classify('judging-point', 'serve/.meta.json'));
        $this->assertNull(CliSurfaces::classify('kit-run', 'screenshots/../../x.png'), 'a star never crosses a slash');
    }
}
