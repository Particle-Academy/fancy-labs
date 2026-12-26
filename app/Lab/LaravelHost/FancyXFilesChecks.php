<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use DateTimeImmutable;
use Throwable;

/** Independent expectations over recorded HTTP, never a fixture's pass flag. */
final class FancyXFilesChecks implements PackageChecks
{
    public const REPO = 'fancy-x-files';

    public const STEPS = ['robots', 'protected-paths', 'security', 'llms', 'sitemap', 'line-breaks', 'hostile-matcher', 'host-boots', 'versions'];

    public static function steps(): array
    {
        return self::STEPS;
    }

    public static function passSummary(): string
    {
        return 'the selected PHP package serves all four well-known files over real Laravel HTTP, keeps protected paths denied, normalizes single-line fields without injected directives, and answers hostile robots patterns correctly within the recorded budget.';
    }

    public static function evaluate(array $run): array
    {
        $doc = LaravelHostScenarios::load(self::REPO);
        $book = new StepBook(self::STEPS, []);
        $live = (array) ($run['live'] ?? []);
        $base = rtrim((string) ($run['base'] ?? ''), '/');
        if ($book->unknownWhenInvisible($run, array_slice(self::STEPS, 0, 7))) {
            $files = [];
            foreach (['robots' => 'text/plain', 'security' => 'text/plain', 'llms' => 'text/markdown', 'sitemap' => 'application/xml'] as $step => $media) {
                $response = $book->live($step, $step, $live['files'][$step] ?? null);
                if ($response !== null) {
                    $book->is($step, 'HTTP', $response['status'] ?? null, 200, 'the package route answers successfully');
                    $book->is($step, 'media type', strtolower(trim(explode(';', (string) ($response['type'] ?? ''))[0])), $media, 'the file has its documented media type');
                    $files[$step] = (string) ($response['body'] ?? '');
                }
            }
            $robots = FancySeoChecks::robotsGroups($files['robots'] ?? '');
            $book->is('robots', 'groups', array_keys($robots['groups']), ['*', 'ResearchBot'], 'wildcard and named groups are served');
            $book->is('robots', 'sitemap', $robots['sitemap'], $base.'/sitemap.xml', 'the absolute sitemap directive is served');
            foreach (['*', 'ResearchBot'] as $agent) {
                foreach (['Disallow: /admin', 'Disallow: /internal'] as $rule) {
                    $book->is('robots', $agent.' '.$rule, in_array($rule, $robots['groups'][$agent] ?? [], true), true, 'every group keeps the protected rule');
                }
            }
            foreach (['*', 'ResearchBot', 'UnknownCrawler'] as $agent) {
                foreach (['/admin', '/admin/users', '/internal', '/internal/key', '/docs'] as $path) {
                    if (($answer = self::answer($book, 'protected-paths', $agent.' '.$path, $live['protected'][$agent][$path] ?? null)) !== null) {
                        $book->is('protected-paths', $agent.' '.$path, $answer['allowed'] ?? null, $path === '/docs', 'protected paths are denied, while the public guide remains allowed');
                    }
                }
            }
            $security = $files['security'] ?? '';
            foreach (['Contact: mailto:security@example.test', 'Canonical: '.$base.'/.well-known/security.txt', 'Preferred-Languages: en'] as $line) {
                $book->is('security', $line, in_array($line, preg_split('/\R/', $security) ?: [], true), true, 'the configured RFC 9116 field is present');
            }
            $expires = null;
            try {
                if (preg_match('/^Expires: (.+)$/m', $security, $match) === 1) {
                    $expires = (new DateTimeImmutable(trim($match[1])))->getTimestamp();
                }
            } catch (Throwable) {
            }
            $at = $live['fetched_at'] ?? null;
            $book->is('security', 'expiry', is_int($at) && $expires !== null && $expires > $at && $expires < $at + 32 * 86400, true, 'a real future expiry is served');
            foreach (['# Lab Well Known', '> Real candidate HTTP host', '## Guides', '- [First guide]('.$base.'/docs?one=1&two=2): Published guide'] as $line) {
                $book->is('llms', $line, in_array($line, preg_split('/\R/', $files['llms'] ?? '') ?: [], true), true, 'the Markdown index contains the public absolute guide');
            }
            $book->is('sitemap', 'URL set', FancySeoChecks::sitemap($files['sitemap'] ?? ''), [
                [$base.'/docs?one=1&two=2', '0.8', 'weekly', '2026-12-21'], [$base.'/about', null, null, null],
            ], 'namespaced XML contains exactly the two public URLs, with escaped query parameters');
            foreach ($doc['live']['newline_fields'] as $field) {
                foreach (array_keys($doc['live']['breaks']) as $break) {
                    if (($answer = self::answer($book, 'line-breaks', $field.' '.$break, $live['lines'][$field][$break] ?? null)) !== null) {
                        $body = (string) ($answer['body'] ?? '');
                        $book->is('line-breaks', $field.' '.$break, str_contains($body, 'alpha Injected: yes'), true, 'a single-line value is normalized to a space');
                        $book->is('line-breaks', $field.' '.$break, preg_match('/(?:^|\R)Injected:/u', $body), 0, 'no injected directive becomes a separate line');
                    }
                }
            }
            $limit = $run['matcher_budget_ms'] ?? null;
            foreach ($doc['live']['policies'] as $id => $case) {
                if (($answer = self::answer($book, 'hostile-matcher', $id, $live['policies'][$id] ?? null)) !== null) {
                    $book->is('hostile-matcher', $id, $answer['allowed'] ?? null, $case['allowed'], 'the hostile pattern has the independently specified result');
                    $elapsed = $answer['elapsed_ms'] ?? null;
                    $book->is('hostile-matcher', $id.' duration', is_numeric($elapsed) && is_finite((float) $elapsed) && $elapsed >= 0
                        && is_int($limit) && $limit > 0 && $elapsed < $limit, true, 'the matcher finishes within the recorded configured budget');
                }
            }
        }
        $book->hostBoots($run);
        $book->versions($run, self::REPO);

        return $book->result(StepBook::errors($run));
    }

    private static function answer(StepBook $book, string $step, string $id, mixed $observation): ?array
    {
        $row = $book->live($step, $id, $observation);
        if ($row === null) {
            return null;
        }
        $book->is($step, $id.' HTTP', $row['status'] ?? null, 200, 'the real HTTP probe succeeds');
        if (! is_array($row['answer'] ?? null)) {
            $book->problem($step, $id.': no JSON observation arrived');

            return null;
        }

        return $row['answer'];
    }
}
