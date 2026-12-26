<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Judging\Artifacts\KitSiteCollector;
use App\Lab\Judging\Artifacts\SiteCollector;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use Illuminate\Support\Facades\File;

/**
 * Lays down a real artifact directory (PNG bytes, HTML, results) from fixture
 * evidence for every route the site serves, without a host or a browser.
 * `$mutate` edits the evidence before it is written, so a test can stage a
 * regression or a fixed change request.
 */
final class FakeSiteCollector implements SiteCollector
{
    /** @var list<array{site:array, dir:string}> */
    public array $calls = [];

    /** @param (callable(array &$evidence, array $site): void)|null $mutate */
    public function __construct(private $mutate = null, private readonly string $extraText = '') {}

    public function collect(array $site, array $brief, string $dir, ?callable $say = null): array
    {
        $this->calls[] = ['site' => $site, 'dir' => $dir];
        File::ensureDirectoryExists($dir.'/captures');
        File::ensureDirectoryExists($dir.'/html');
        $routes = KitSiteCollector::routes($site, $brief);
        $template = JudgingFixtures::measures()['routes'][0];
        $measures = JudgingFixtures::measures();
        $measures['routes'] = [];
        $inspection = ['pages' => [], 'acceptance' => [], 'errors' => []];
        $text = [];
        foreach ($site['pages'] as $page) {
            $text[$page['route']] = KitReferenceSites::text($page['doc']);
        }
        foreach ($routes as $i => $route) {
            $slug = $route === '/' ? 'home' : trim(preg_replace('/[^a-z0-9]+/i', '_', $route) ?? '', '_');
            $r = $template;
            $r['route'] = $route;
            $r['slug'] = $slug;
            $r['ssr']['seo']['title'] = "Title {$slug}";
            $r['ssr']['seo']['description'] = "Description {$slug}";
            $r['ssr']['seo']['canonical'] = "http://127.0.0.1:9{$route}";
            $r['ssr']['file'] = "html/{$slug}.ssr.html";
            $r['rendered']['file'] = "html/{$slug}.html";
            $r['links'] = array_map(static fn ($p) => ['href' => $p['route'], 'inNav' => true, 'path' => $p['route']], $site['pages']);
            $r['captures'] = [];
            foreach ([375, 768, 1280] as $w) {
                $r['captures'][$w] = "captures/{$slug}-{$w}.png";
            }
            foreach (['rest', 'hover', 'focus'] as $k) {
                $r['interaction'][$k] = "captures/{$slug}-{$k}.png";
            }
            $measures['routes'][] = $r;
            foreach ([375, 768, 1280] as $w) {
                $inspection['pages'][] = ['route' => $route, 'width' => $w, 'checks' => JudgingFixtures::inspection()['pages'][0]['checks']];
            }
        }
        $measures['site']['links'] = array_map(static fn ($p) => ['path' => $p['route'], 'status' => 200], $site['pages']);
        $measures['site']['sitemap'] = ['status' => 200, 'paths' => array_column($site['pages'], 'route')];
        foreach (KitBriefs::acceptance($brief) as $a) {
            $inspection['acceptance'][] = ['id' => $a['id'], 'type' => $a['type'], 'pass' => true, 'detail' => 'fixture'];
        }
        $evidence = ['collection' => ['served' => true, 'error' => null], 'inspection' => $inspection, 'measures' => $measures, 'text' => $text];
        if ($this->mutate !== null) {
            ($this->mutate)($evidence, $site);
        }
        foreach ($evidence['measures']['routes'] as $r) {
            $body = '<!doctype html><html lang="en"><head><title>'.$r['ssr']['seo']['title'].'</title></head><body><nav></nav><h1>'.$r['slug'].'</h1><p>'
                .htmlspecialchars(($evidence['text'][$r['route']] ?? '').' '.$this->extraText).'</p></body></html>';
            File::put($dir.'/'.$r['rendered']['file'], $body);
            File::put($dir.'/'.$r['ssr']['file'], $body);
            foreach ([...array_values($r['captures']), ...array_values(array_intersect_key($r['interaction'], array_flip(['rest', 'hover', 'focus'])))] as $png) {
                File::put($dir.'/'.$png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==').$r['slug'].$png);
            }
        }
        File::put($dir.'/inspection.json', json_encode($evidence['inspection']));
        File::put($dir.'/measures.json', json_encode($evidence['measures']));
        unset($evidence['text']);

        return $evidence;
    }
}
