<?php

declare(strict_types=1);

/*
| The fancy-seo benchmark's client leg: the served host fetched over real HTTP
| the way a crawler, a social scraper and an LLM bot fetch it: no cookies, the
| first byte only, no JavaScript.
|
|   php lanes/laravel-host/fancy-seo/live.php <job.json>          (cwd: the lab)
|
| Every answer is recorded verbatim (status, content type, body).
| Observations only: FancySeoChecks parses the HTML, XML and text itself.
|
| The served robots response is retained as an observation. The package's
| robots route is judged through the host's kernel in-process; package docs
| are not inferred from the starter kit's static file.
*/

require __DIR__.'/../common/client.php';

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);

lab_live($job, static function () use ($job, $doc): array {
    $crawler = new LabClient($job['base'], ['User-Agent' => 'Mozilla/5.0 (compatible; LabCrawler/1.0)']);
    $get = static function (string $path, string $accept) use ($crawler): array {
        $r = $crawler->request('GET', $path, null, ['Accept' => $accept]);

        return ['status' => $r['status'], 'type' => $r['type'], 'body' => $r['body']];
    };
    $html = 'text/html,application/xhtml+xml';
    $alpha = $doc['live']['pages'][0]['slug'];
    $draft = $doc['live']['pages'][2]['slug'];

    $out = ['fetched_at' => time(), 'pages' => [
        'guide' => $get('/lab-seo/guides/'.$alpha, $html),
        'draft' => $get('/lab-seo/guides/'.$draft, $html),
        'layered' => $get('/lab-seo/layered', $html),
        'hostile' => $get('/lab-seo/hostile', $html),
        'admin' => $get('/lab-seo/admin/dashboard', $html),
        'private' => $get('/lab-seo/private', $html),
    ], 'files' => [
        'sitemap' => $get('/sitemap.xml', 'application/xml,text/xml'),
        'robots' => $get('/robots.txt', 'text/plain'),
        'llms' => $get('/llms.txt', 'text/markdown,text/plain'),
        'llms_full' => $get('/llms-full.txt', 'text/markdown,text/plain'),
        'security' => $get('/.well-known/security.txt', 'text/plain'),
        'security_root' => $get('/security.txt', 'text/plain'),
        'humans' => $get('/humans.txt', 'text/plain'),
    ], 'markdown' => [
        'guide' => $get('/lab-seo/guides/'.$alpha.'.md', 'text/markdown'),
        'draft' => $get('/lab-seo/guides/'.$draft.'.md', 'text/markdown'),
        'unknown' => $get('/lab-seo/no-such-page.md', 'text/markdown'),
        'host_route' => $get('/lab-seo/changelog.md', 'text/markdown'),
    ], 'findings' => []];

    return $out;
});
