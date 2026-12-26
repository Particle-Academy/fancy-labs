<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use DOMDocument;
use DOMElement;
use Throwable;

/**
 * Judges one fancy-seo capture: particle-academy/fancy-seo in a real host (the
 * starter kit, the candidate, the host half in lanes/laravel-host/fancy-seo/host),
 * fetched over HTTP as a crawler fetches it, plus in-process scenarios.
 *
 * The HTML, the sitemap XML and the text files are parsed HERE, from the bytes
 * the served host answered. Expectations are hand-written from what fancy-seo
 * documents (its AGENTS.md, README and CHANGELOG), the sitemaps.org protocol,
 * RFC 9116 and llmstxt.org; the fixture's constants are in scenarios.json.
 */
final class FancySeoChecks implements PackageChecks
{
    public const REPO = 'fancy-seo';

    public const STEPS = ['head', 'json-ld', 'noindex', 'sitemap', 'sitemap-contract', 'robots', 'llms', 'well-known', 'markdown', 'validate', 'host-boots', 'versions'];

    /** Steps whose evidence comes (wholly or partly) from the served host. */
    private const LIVE = ['head', 'json-ld', 'noindex', 'sitemap', 'llms', 'well-known', 'markdown'];

    public static function steps(): array
    {
        return self::STEPS;
    }

    public static function passSummary(): string
    {
        return 'every page carries its server-rendered head on the first byte with the documented layer precedence and escaping, JSON-LD accumulates and cannot break out of its script, noindex routes say so, the sitemap lists exactly what the host publishes and nothing robots.txt disallows, a provider that returns its URLs fails loudly, robots.txt welcomes the AI crawlers, llms.txt, security.txt, humans.txt and per-page Markdown answer as documented, and fancy-seo:validate flags the planted mistakes.';
    }

    public static function evaluate(array $run): array
    {
        $doc = LaravelHostScenarios::load(self::REPO);
        $fx = $doc['live'];
        $book = new StepBook(self::STEPS, (array) ($run['inproc']['scenarios'] ?? []));
        $live = (array) ($run['live'] ?? []);
        $visible = $book->unknownWhenInvisible($run, self::LIVE);
        $base = rtrim((string) ($run['base'] ?? ''), '/');
        [$alpha, $beta, $draft] = $fx['pages'];
        $page = static fn (string $key): mixed => $live['pages'][$key] ?? null;
        $file = static fn (string $key): mixed => $live['files'][$key] ?? null;

        // ---------------------------------------------------------------- head
        $s = 'head';
        if ($visible) {
            if (($r = $book->live($s, 'guide', $page('guide'))) !== null) {
                $h = self::head((string) ($r['body'] ?? ''));
                $canonical = $base.'/lab-seo/guides/'.$alpha['slug'];
                $image = $base.'/images/guides/'.$alpha['slug'].'.png';
                $book->is($s, 'guide', $r['status'] ?? null, 200, 'the guide page answers');
                $want = [
                    'title' => $alpha['title'], 'description' => $alpha['summary'], 'canonical' => $canonical, 'keywords' => 'lab, seo, host',
                    'theme-color' => '#0f172a', 'og:type' => 'article', 'og:site_name' => $fx['site_name'], 'og:title' => $alpha['title'],
                    'og:description' => $alpha['summary'], 'og:url' => $canonical, 'og:image' => $image, 'og:image:alt' => 'Lab SEO Site card',
                    'og:image:width' => '1200', 'og:image:height' => '630', 'og:image:type' => 'image/png', 'og:locale' => 'en_US',
                    'twitter:card' => 'summary_large_image', 'twitter:site' => '@labseo', 'twitter:title' => $alpha['title'],
                    'twitter:description' => $alpha['summary'], 'twitter:image' => $image, 'twitter:image:alt' => 'Lab SEO Site card',
                    'llms' => $base.'/llms.txt',
                ];
                foreach ($want as $key => $value) {
                    $book->is($s, "guide {$key}", $h[$key] ?? null, $value, 'the head on the first byte, from the route resolver over the defaults, with absolute URLs');
                }
            }
            if (($r = $book->live($s, 'layered', $page('layered'))) !== null) {
                $h = self::head((string) ($r['body'] ?? ''));
                $book->is($s, 'layered title', $h['title'] ?? null, 'Controller title wins', 'a controller\'s FancySeo::for() beats the route resolver');
                $book->is($s, 'layered description', $h['description'] ?? null, 'The route resolver\'s description of the layered page, long enough for the linter.',
                    'what the controller did not set comes from the route resolver');
                $book->is($s, 'layered og:type', $h['og:type'] ?? null, 'website', 'what neither layer set comes from the defaults');
                $book->is($s, 'layered keywords', $h['keywords'] ?? null, 'lab, seo, host', 'the catch-all resolver applies too');
            }
            if (($r = $book->live($s, 'hostile', $page('hostile'))) !== null) {
                $body = (string) ($r['body'] ?? '');
                $h = self::head($body);
                $book->is($s, 'hostile title', $h['title'] ?? null, $fx['hostile']['title'], 'a hostile title is escaped, not stripped: the browser shows exactly the string');
                $book->is($s, 'hostile description', $h['description'] ?? null, $fx['hostile']['description'], 'a hostile description is escaped into its attribute');
                foreach (['<script>alert(1)', '<script>alert(2)'] as $needle) {
                    if (str_contains($body, $needle)) {
                        $book->problem($s, "hostile: the raw HTML carries an executable {$needle}");
                    }
                }
            }
            if (($r = $book->live($s, 'draft', $page('draft'))) !== null) {
                $book->is($s, 'draft', $r['status'] ?? null, 404, 'an unpublished page is not served');
            }
        }

        // ------------------------------------------------------------- json-ld
        $s = 'json-ld';
        if ($visible) {
            foreach (['guide' => ['WebSite', 'Article'], 'layered' => ['WebSite', 'BreadcrumbList', 'Article'], 'hostile' => ['WebSite', 'WebPage']] as $key => $types) {
                if (($r = $book->live($s, $key, $page($key))) === null) {
                    continue;
                }
                $body = (string) ($r['body'] ?? '');
                $nodes = self::head($body)['ld'] ?? [];
                $parsed = array_map(static fn (array $n): mixed => json_decode($n['text'], true), $nodes);
                if (in_array(null, $parsed, true)) {
                    $book->problem($s, "{$key}: a JSON-LD script does not parse as JSON");
                }
                $book->is($s, "{$key} types", array_map(static fn (mixed $n): mixed => is_array($n) ? ($n['@type'] ?? null) : null, $parsed), $types,
                    'JSON-LD accumulates defaults, then the route, then the controller, in that order');
                foreach ($nodes as $i => $n) {
                    if (($n['nonce'] ?? null) !== $fx['nonce']) {
                        $book->problem($s, "{$key}: JSON-LD script #{$i} has no CSP nonce (got ".StepBook::short($n['nonce'] ?? null).'), so a strict CSP drops it');
                    }
                }
                if ($key === 'guide') {
                    $article = $parsed[1] ?? [];
                    $book->is($s, 'guide Article', [$article['headline'] ?? null, $article['url'] ?? null], [$alpha['title'], $base.'/lab-seo/guides/'.$alpha['slug']],
                        'the route\'s Article names the page');
                }
                if ($key === 'hostile') {
                    if (str_contains($body, '<script>alert(3)')) {
                        $book->problem($s, 'hostile: a JSON-LD value broke out of its <script> (the raw HTML carries <script>alert(3))');
                    }
                    $book->is($s, 'hostile name', is_array($parsed[1] ?? null) ? ($parsed[1]['name'] ?? null) : null, $fx['hostile']['json_ld_name'],
                        'the hostile value survives intact inside the JSON');
                }
            }
        }

        // ------------------------------------------------------------- noindex
        $s = 'noindex';
        if ($visible) {
            foreach (['admin' => 'noindex, nofollow', 'private' => 'noindex, nofollow', 'guide' => 'index, follow, max-image-preview:large'] as $key => $robots) {
                if (($r = $book->live($s, $key, $page($key))) !== null) {
                    $book->is($s, $key, self::head((string) ($r['body'] ?? ''))['robots'] ?? null, $robots, match ($key) {
                        'admin' => 'a route matching noindexRoutes([\'lab.admin.*\']) is noindex',
                        'private' => 'a payload with noindex => true is noindex',
                        default => 'an ordinary page keeps the configured robots',
                    });
                }
            }
        }

        // ------------------------------------------------------------- sitemap
        $s = 'sitemap';
        if ($visible && ($r = $book->live($s, 'sitemap', $file('sitemap'))) !== null) {
            $book->is($s, 'sitemap', $r['status'] ?? null, 200, '/sitemap.xml answers');
            if (! str_starts_with((string) ($r['type'] ?? ''), 'application/xml')) {
                $book->problem($s, 'sitemap: served as '.StepBook::short($r['type'] ?? null).', not application/xml');
            }
            $entries = self::sitemap((string) ($r['body'] ?? ''));
            if ($entries === null) {
                $book->problem($s, 'sitemap: not a well-formed sitemaps.org urlset');
            } else {
                $book->is($s, 'sitemap entries', $entries, [
                    [$base.'/', '1.0', 'daily', null],
                    [$base.'/lab-seo/guides/'.$alpha['slug'], '0.8', 'weekly', $alpha['updated_on']],
                    [$base.'/lab-seo/guides/'.$beta['slug'], '0.8', 'weekly', null],
                    [$base.'/administrator/handbook', '0.5', 'weekly', null],
                ], 'exactly what the host published, absolute, in order; never /admin/reports or /login (robots-disallowed), never the draft, and /administrator is not /admin');
            }
        }

        // ---------------------------------------------------- sitemap-contract
        $s = 'sitemap-contract';
        if (($o = $book->obs($s, 'contract-returns-list')) !== null) {
            $threw = (string) ($o['threw'] ?? '');
            if (! str_starts_with($threw, 'LogicException: Sitemap provider #1 returned 2 URL(s)') || ! str_contains($threw, 'addMany')) {
                $book->problem($s, 'contract-returns-list: a provider that returned its URLs instead of adding them did not fail loudly, naming the fix (got '.StepBook::short($o['threw'] ?? null).')');
            }
        }
        foreach (['contract-returns-builder' => ['http://localhost/x'], 'contract-adds-nothing' => [], 'contract-adds-and-returns' => ['http://localhost/y']] as $id => $want) {
            if (($o = $book->obs($s, $id)) !== null) {
                $book->is($s, $id, array_key_exists('threw', $o) ? $o['threw'] : 'absent', null, 'a provider that is not the returns-a-list mistake must not throw');
                $book->is($s, $id, $o['urls'] ?? 'absent', $want, 'what the provider ADDED, and only that, is listed');
            }
        }
        if (($o = $book->obs($s, 'contract-served')) !== null && ($o['status'] ?? null) !== 500) {
            $book->problem($s, 'contract-served: /sitemap.xml with a provider that returned its URLs answered '.StepBook::short($o['status'] ?? null).', not a loud 500 (a 200 empty urlset is the silent outage 0.6.0 fixed)');
        }

        // -------------------------------------------------------------- robots
        $s = 'robots';
        if (($o = $book->obs($s, 'robots-kernel')) !== null) {
            $book->is($s, 'robots-kernel', $o['status'] ?? null, 200, 'the package\'s /robots.txt answers through the host\'s kernel');
            $book->is($s, 'robots-kernel', $o['type'] ?? null, 'text/plain; charset=utf-8', 'as plain text');
            $groups = self::robotsGroups((string) ($o['body'] ?? ''));
            $disallow = array_map(static fn (string $p): string => 'Disallow: '.$p, $fx['disallow']);
            foreach (['*', ...$fx['ai_bots']] as $agent) {
                $book->is($s, "robots {$agent}", $groups['groups'][$agent] ?? null, ['Allow: /', ...$disallow], "User-agent {$agent} is allowed everything but the configured paths");
            }
            $book->is($s, 'robots Sitemap', $groups['sitemap'] ?? null, $o['base'].'/sitemap.xml', 'the Sitemap line is the absolute sitemap URL');
            if (! str_contains((string) ($o['body'] ?? ''), '# LLM index: '.$o['base'].'/llms.txt')) {
                $book->problem($s, 'robots-kernel: with llms.txt registered, robots.txt does not point at it');
            }
        }

        // ---------------------------------------------------------------- llms
        $s = 'llms';
        if ($visible) {
            if (($r = $book->live($s, 'llms', $file('llms'))) !== null) {
                $body = (string) ($r['body'] ?? '');
                $book->is($s, 'llms', [$r['status'] ?? null, $r['type'] ?? null], [200, 'text/markdown; charset=utf-8'], '/llms.txt is Markdown');
                $book->is($s, 'llms', strtok($body, "\n"), '# Lab SEO Site', 'an llmstxt.org index opens with the site\'s H1');
                foreach ([$alpha, $beta] as $p) {
                    if (! str_contains($body, '- ['.$p['title'].']('.$base.'/lab-seo/guides/'.$p['slug'].'): '.$p['summary'])) {
                        $book->problem($s, "llms: no absolute link line for {$p['slug']}");
                    }
                }
                if (str_contains($body, $draft['slug'])) {
                    $book->problem($s, 'llms: the draft is listed');
                }
            }
            if (($r = $book->live($s, 'llms_full', $file('llms_full'))) !== null) {
                $body = (string) ($r['body'] ?? '');
                $book->is($s, 'llms_full', [$r['status'] ?? null, $r['type'] ?? null], [200, 'text/markdown; charset=utf-8'], '/llms-full.txt is Markdown');
                if (! str_contains($body, $alpha['body']) || ! str_contains($body, $beta['body']) || str_contains($body, $draft['body'])) {
                    $book->problem($s, 'llms_full: the full text is not exactly the published pages\' bodies');
                }
            }
        }
        if (($o = $book->obs($s, 'llms-unregistered')) !== null) {
            $book->is($s, 'llms-unregistered', [$o['llms']['status'] ?? null, $o['llms_full']['status'] ?? null], [404, 404], 'with no builder registered, both files are 404');
            if (str_contains((string) ($o['robots']['body'] ?? ''), '# LLM index')) {
                $book->problem($s, 'llms-unregistered: robots.txt points crawlers at an llms.txt that is a 404');
            }
        }

        // ---------------------------------------------------------- well-known
        $s = 'well-known';
        if ($visible) {
            if (($r = $book->live($s, 'security', $file('security'))) !== null) {
                $fields = self::fields((string) ($r['body'] ?? ''));
                $book->is($s, 'security', $r['status'] ?? null, 200, '/.well-known/security.txt answers when a contact is configured');
                $book->is($s, 'security Contact', $fields['Contact'] ?? null, $fx['security_contact'], 'RFC 9116: the configured contact');
                $book->is($s, 'security Canonical', $fields['Canonical'] ?? null, $base.'/.well-known/security.txt', 'RFC 9116: its own absolute URL');
                $book->is($s, 'security Preferred-Languages', $fields['Preferred-Languages'] ?? null, 'en', 'the configured languages');
                $expires = null;
                try {
                    $expires = isset($fields['Expires']) ? (new \DateTimeImmutable($fields['Expires']))->getTimestamp() : null;
                } catch (Throwable) {
                }
                $at = (int) ($live['fetched_at'] ?? 0);
                if ($expires === null || $expires <= $at || $expires > $at + 367 * 86400) {
                    $book->problem($s, 'security: Expires is missing, past, or more than a year out ('.StepBook::short($fields['Expires'] ?? null).'); RFC 9116 requires a future date, recommended under a year');
                }
            }
            if (($r = $book->live($s, 'security_root', $file('security_root'))) !== null) {
                $book->is($s, 'security_root', [$r['status'] ?? null, $r['body'] ?? null], [200, $file('security')['body'] ?? 'unset'], '/security.txt serves the same file');
            }
            if (($r = $book->live($s, 'humans', $file('humans'))) !== null) {
                $book->is($s, 'humans', $r['status'] ?? null, 200, '/humans.txt answers');
                if (! str_contains((string) ($r['body'] ?? ''), $fx['site_name'].' — '.$base)) {
                    $book->problem($s, 'humans: the colophon does not name the site at its absolute URL');
                }
            }
        }
        if (($o = $book->obs($s, 'security-no-contact')) !== null) {
            $book->is($s, 'security-no-contact', [$o['well_known'] ?? null, $o['root'] ?? null], [404, 404], 'with no contact configured, security.txt is a 404, never a file without a Contact');
        }

        // ------------------------------------------------------------ markdown
        $s = 'markdown';
        if ($visible) {
            if (($r = $book->live($s, 'guide.md', $live['markdown']['guide'] ?? null)) !== null) {
                $book->is($s, 'guide.md', [$r['status'] ?? null, $r['type'] ?? null, $r['body'] ?? null],
                    [200, 'text/markdown; charset=utf-8', '# '.$alpha['title']."\n\n".$alpha['body']."\n"], 'a page\'s Markdown is what the renderer returned, as text/markdown');
            }
            foreach (['draft' => 'the draft\'s .md', 'unknown' => 'a path the renderer does not know'] as $key => $what) {
                if (($r = $book->live($s, $key.'.md', $live['markdown'][$key] ?? null)) !== null) {
                    $book->is($s, $key.'.md', $r['status'] ?? null, 404, "{$what} is a 404 (the renderer returned null)");
                }
            }
            if (($r = $book->live($s, 'host .md route', $live['markdown']['host_route'] ?? null)) !== null) {
                $book->is($s, 'host .md route', [$r['status'] ?? null, $r['body'] ?? null], [200, "# Host changelog\n"], 'the {path}.md catch-all does not shadow the host\'s own .md route');
            }
        }
        if (($o = $book->obs($s, 'markdown-unregistered')) !== null) {
            $book->is($s, 'markdown-unregistered', $o['status'] ?? null, 404, 'with no renderer registered, every .md is a 404');
        }

        // ------------------------------------------------------------ validate
        $s = 'validate';
        if (($o = $book->obs($s, 'validate-json')) !== null) {
            $book->is($s, 'validate-json', $o['parsed'] ?? null, true, '--format=json prints JSON');
            $book->is($s, 'validate-json', $o['exit'] ?? null, 1, 'errors exit non-zero, so CI fails');
            $found = [];
            foreach ((array) ($o['findings'] ?? []) as $f) {
                $found[(string) ($f['route'] ?? '')][] = ($f['severity'] ?? '').': '.($f['message'] ?? '');
            }
            $dup = 'error: Duplicate <title> "Duplicated validate title" shared by 2 routes';
            foreach ([
                'lab.validate.relative' => 'error: Canonical is not absolute: /relative-only',
                'lab.validate.dup-one' => $dup,
                'lab.validate.dup-two' => $dup,
                'lab.validate.notitle' => 'error: Missing <title>',
                'lab.validate.badld' => 'error: JSON-LD node #1 is missing @context or @type',
            ] as $route => $message) {
                if (! in_array($message, $found[$route] ?? [], true)) {
                    $book->problem($s, "validate-json: {$route} was not flagged \"{$message}\" (got ".StepBook::short($found[$route] ?? []).')');
                }
            }
            foreach (['lab.admin.validate-hidden' => 'a noindex route is skipped', 'lab.layered' => 'the host\'s clean page has nothing to flag'] as $route => $why) {
                if (isset($found[$route])) {
                    $book->problem($s, "validate-json: {$route}: {$why} (got ".StepBook::short($found[$route]).')');
                }
            }
        }

        $book->hostBoots($run);
        $book->versions($run, self::REPO);

        return $book->result(StepBook::errors($run));
    }

    /**
     * The head as a crawler reads it: title, each meta by name or property,
     * canonical and the llms.txt alternate, and every JSON-LD script with its nonce.
     *
     * @return array<string,mixed>
     */
    public static function head(string $html): array
    {
        if ($html === '') {
            return [];
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $out = ['ld' => []];
        $title = $dom->getElementsByTagName('title')->item(0);
        if ($title !== null) {
            $out['title'] = $title->textContent;
        }
        foreach ($dom->getElementsByTagName('meta') as $meta) {
            /** @var DOMElement $meta */
            $key = $meta->getAttribute('property') ?: $meta->getAttribute('name');
            if ($key !== '' && ! array_key_exists($key, $out)) {
                $out[$key] = $meta->getAttribute('content');
            }
        }
        foreach ($dom->getElementsByTagName('link') as $link) {
            /** @var DOMElement $link */
            if ($link->getAttribute('rel') === 'canonical') {
                $out['canonical'] ??= $link->getAttribute('href');
            }
            if ($link->getAttribute('rel') === 'alternate' && $link->getAttribute('title') === 'llms.txt') {
                $out['llms'] ??= $link->getAttribute('href');
            }
        }
        foreach ($dom->getElementsByTagName('script') as $script) {
            /** @var DOMElement $script */
            if ($script->getAttribute('type') === 'application/ld+json') {
                $out['ld'][] = ['text' => $script->textContent, 'nonce' => $script->hasAttribute('nonce') ? $script->getAttribute('nonce') : null];
            }
        }

        return $out;
    }

    /** A sitemaps.org urlset as [loc, priority, changefreq, lastmod] rows, or null when it is not one. @return list<list<?string>>|null */
    public static function sitemap(string $xml): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($doc === false || $doc->getName() !== 'urlset' || ($doc->getNamespaces()[''] ?? null) !== 'http://www.sitemaps.org/schemas/sitemap/0.9') {
            return null;
        }
        $rows = [];
        foreach ($doc->children('http://www.sitemaps.org/schemas/sitemap/0.9') as $url) {
            $rows[] = [(string) $url->loc, isset($url->priority) ? (string) $url->priority : null, isset($url->changefreq) ? (string) $url->changefreq : null,
                isset($url->lastmod) ? (string) $url->lastmod : null];
        }

        return $rows;
    }

    /** robots.txt as its User-agent groups (agent => rule lines) and its Sitemap line. @return array{groups: array<string, list<string>>, sitemap: ?string} */
    public static function robotsGroups(string $text): array
    {
        $groups = [];
        $agent = null;
        $sitemap = null;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                $agent = $line === '' ? null : $agent;

                continue;
            }
            if (str_starts_with($line, 'User-agent:')) {
                $agent = trim(substr($line, 11));
                $groups[$agent] = [];
            } elseif (str_starts_with($line, 'Sitemap:')) {
                $sitemap = trim(substr($line, 8));
            } elseif ($agent !== null) {
                $groups[$agent][] = $line;
            }
        }

        return ['groups' => $groups, 'sitemap' => $sitemap];
    }

    /** `Field: value` lines (RFC 9116). @return array<string,string> */
    private static function fields(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^([A-Za-z-]+):\s*(.+)$/', $line, $m) === 1) {
                $out[$m[1]] ??= trim($m[2]);
            }
        }

        return $out;
    }
}
