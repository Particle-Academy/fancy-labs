<?php

declare(strict_types=1);

namespace App\Lab\GitAdapter;

/**
 * Judges one `git-adapter` capture (GitAdapterRunner::capture): what each
 * twin of one provider's adapter (TypeScript `js`, PHP `php`) returned or threw
 * for every scenario, how long each call took, and every request the fake
 * provider server received.
 *
 * Every expectation comes from lanes/git-adapter/scenarios.json, written by
 * hand from the provider's REST shape and the fancy-git contract; nothing is
 * captured from an adapter and replayed as the expectation.
 *
 * Each scenario belongs to ONE check (its `check`), which judges its outcome
 * and its request counts. Two checks also look across scenarios: the time
 * bound applies to every `bounded` scenario, and parity to every scenario not
 * marked `"parity": false`. Each step records which twin failed it, so a
 * defect in one twin is never charged to the other.
 *
 * A scenario a twin never answered fails its check ("never observed"), so a
 * capture that lost a twin cannot pass.
 */
final class GitAdapterChecks
{
    public const TWINS = ['js', 'php'];

    public const STEPS = [
        'verdicts', 'pagination-completeness', 'no-silent-truncation', 'error-mapping', 'retry-semantics',
        'redos-time-bounds', 'base-url-routing', 'cross-twin-parity', 'versions',
    ];

    /** The adapter package each twin must report having loaded. */
    public const PACKAGE = [
        'github' => ['js' => '@particle-academy/fancy-git-github', 'php' => 'particle-academy/fancy-git-github'],
        'gitlab' => ['js' => '@particle-academy/fancy-git-gitlab', 'php' => 'particle-academy/fancy-git-gitlab'],
        'bitbucket' => ['js' => '@particle-academy/fancy-git-bitbucket', 'php' => 'particle-academy/fancy-git-bitbucket'],
    ];

    /**
     * @param  array<string,mixed>  $run
     * @param  list<string>  $twins  the twins judged; parity needs both
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string}>, findings: list<array{check:string, twin:string, scenario:?string, text:string}>}
     */
    public static function evaluate(array $run, string $provider, array $twins = self::TWINS): array
    {
        // Captures before scenario versioning used the preserved v1 document.
        // New captures must carry the document version their children received.
        $version = array_key_exists('scenario_version', $run) ? $run['scenario_version'] : 1;
        if (! is_int($version) || ! in_array($version, [1, GitAdapterScenarios::CURRENT], true)) {
            throw new \RuntimeException('Unsupported git-adapter scenario version.');
        }
        $spec = GitAdapterScenarios::provider($provider, $version);
        $doc = GitAdapterScenarios::load($version);
        $bound = (int) $doc['bound_ms'];
        $origin = (string) ($run['origin'] ?? 'https://127.0.0.1:0');
        $vars = ['origin' => $origin, 'base' => $origin.$spec['base_path'], 'api' => $origin.$spec['api_prefix']];

        $problems = array_fill_keys(self::STEPS, []);
        $failed = array_fill_keys(self::STEPS, []);
        $looked = array_fill_keys(self::STEPS, 0);
        $findings = [];
        $add = static function (string $check, ?string $twin, string $problem) use (&$problems, &$failed, &$findings): void {
            $problems[$check][] = ($twin === null ? '' : "{$twin} ").$problem;
            foreach ($twin === null ? self::TWINS : [$twin] as $t) {
                $failed[$check][$t] = true;
            }
            // Every scenario problem begins "<scenario id>: ".
            $findings[] = ['check' => $check, 'twin' => $twin ?? 'both',
                'scenario' => preg_match('/^([a-z0-9-]+): /', $problem, $m) === 1 ? $m[1] : null, 'text' => $problem];
        };

        // A check no scenario of this provider exercises is not applicable to
        // it (Bitbucket paginates by a body URL, so no Link scenario exists),
        // which is not the same as a check that looked and saw nothing.
        $applicable = ['base-url-routing' => true, 'cross-twin-parity' => true, 'versions' => true];
        foreach ($spec['scenarios'] as $s) {
            $applicable[(string) $s['check']] = true;
            if (($s['bounded'] ?? false) === true) {
                $applicable['redos-time-bounds'] = true;
            }
        }

        $counts = self::requestCounts((array) ($run['requests'] ?? []));

        foreach ($spec['scenarios'] as $s) {
            $id = (string) $s['id'];
            $check = (string) $s['check'];
            $expect = (array) $s['expect'];

            foreach ($twins as $twin) {
                $r = $run['twins'][$twin]['results'][$id] ?? null;
                $looked[$check]++;
                if (! is_array($r)) {
                    $add($check, $twin, "{$id}: never observed");
                    if (($s['bounded'] ?? false) === true) {
                        $add('redos-time-bounds', $twin, "{$id}: never observed");
                    }

                    continue;
                }
                $outcome = (string) ($r['outcome'] ?? '');

                // ---- the outcome against the expectation
                if (array_key_exists('result', $expect)) {
                    $want = self::canonical(GitAdapterScenarios::resolve($provider, $expect['result'], $vars, $version));
                    if ($outcome !== 'ok') {
                        $add($check, $twin, "{$id}: threw ".self::describe($r).', the contract gives a value');
                    } elseif (! self::sameJson($r['value'] ?? null, $want)) {
                        $add($check, $twin, "{$id}: returned ".self::short($r['value'] ?? null).', the contract gives '.self::short($want));
                    }
                } elseif (array_key_exists('walk', $expect)) {
                    $want = self::canonical(GitAdapterScenarios::resolve($provider, $expect['walk'], $vars, $version));
                    if ($outcome !== 'ok') {
                        $add($check, $twin, "{$id}: the walk threw ".self::describe($r));
                    } else {
                        $pages = (array) ($r['value']['pages'] ?? []);
                        $items = (array) ($r['value']['items'] ?? []);
                        if (! self::sameJson($items, $want['items'])) {
                            $add($check, $twin, "{$id}: walked ".count($items).' item(s) '.self::short(array_column($items, 'id')).', the server holds '.count($want['items']).' '.self::short(array_column($want['items'], 'id')));
                        }
                        if (count($pages) !== (int) $want['pages']) {
                            $add($check, $twin, "{$id}: the walk took ".count($pages).' page(s), the server has '.$want['pages']);
                        }
                        $last = end($pages);
                        if (is_array($last) && ($last['nextCursor'] ?? null) !== null) {
                            $add($check, $twin, "{$id}: the last page still reported a next cursor ".var_export($last['nextCursor'], true));
                        }
                    }
                } elseif (array_key_exists('error', $expect)) {
                    $code = $expect['error']['code'] ?? null;
                    if ($outcome !== 'error') {
                        $value = $r['value'] ?? null;
                        $n = is_array($value) && isset($value['items']) ? count((array) $value['items']) : null;
                        $add($check, $twin, "{$id}: returned ".($n === null ? self::short($value) : "{$n} item(s) as a complete list").' with no error'
                            .($check === 'no-silent-truncation' ? ': a truncated answer that reads as complete' : ''));
                    } elseif ($code !== null && ($r['error']['code'] ?? null) !== $code) {
                        $add($check, $twin, "{$id}: threw ".self::describe($r).", the fancy-git code is {$code}");
                    }
                }

                // ---- the requests the server received for it
                if (isset($expect['requests'])) {
                    $seen = $counts[$twin][$id] ?? [];
                    $want = (array) $expect['requests'];
                    foreach (array_unique([...array_keys($want), ...array_keys($seen)]) as $method) {
                        $n = $seen[$method] ?? 0;
                        if ($n !== (int) ($want[$method] ?? 0)) {
                            $add($check, $twin, "{$id}: the server received {$n} {$method} request(s), the scenario allows ".(int) ($want[$method] ?? 0)
                                .self::requestWhy($check, $method, $n, (int) ($want[$method] ?? 0)));
                        }
                    }
                }

                // ---- the time bound, on every hostile input
                if (($s['bounded'] ?? false) === true) {
                    $looked['redos-time-bounds']++;
                    $ms = $r['ms'] ?? null;
                    if (! is_int($ms)) {
                        $add('redos-time-bounds', $twin, "{$id}: the driver did not time the call");
                    } elseif ($ms > $bound) {
                        $add('redos-time-bounds', $twin, "{$id}: took {$ms} ms on a hostile input, over the {$bound} ms bound");
                    }
                }

                // ---- every request stays under the configured API root
                if (! isset($expect['any'])) {
                    $looked['base-url-routing']++;
                    foreach ((array) ($run['requests'] ?? []) as $q) {
                        if (($q['twin'] ?? null) === $twin && ($q['scenario'] ?? null) === $id && ($q['outside'] ?? false) === true) {
                            $add('base-url-routing', $twin, "{$id}: requested ".self::short((string) $q['path']).", outside the API root {$spec['api_prefix']}");
                            break;
                        }
                    }
                }
            }

            // ---- the same scenario, the same answer, from both twins
            if (count($twins) === 2 && ($s['parity'] ?? true) !== false) {
                $looked['cross-twin-parity']++;
                $js = $run['twins']['js']['results'][$id] ?? null;
                $php = $run['twins']['php']['results'][$id] ?? null;
                if (! is_array($js) || ! is_array($php)) {
                    $add('cross-twin-parity', null, "{$id}: never observed on ".(! is_array($js) ? 'js' : 'php'));
                } elseif (self::view($js) !== self::view($php) && ! self::sameJson(self::view($js), self::view($php))) {
                    $add('cross-twin-parity', null, "{$id}: js ".self::short(self::view($js)).', php '.self::short(self::view($php)));
                } elseif (($counts['js'][$id] ?? []) != ($counts['php'][$id] ?? [])) {
                    $add('cross-twin-parity', null, "{$id}: js sent ".self::short($counts['js'][$id] ?? []).', php sent '.self::short($counts['php'][$id] ?? []));
                }
            }
        }

        // ---- what ran
        foreach ($twins as $twin) {
            $looked['versions']++;
            $name = self::PACKAGE[$provider][$twin];
            $v = $run['twins'][$twin]['versions'][$name] ?? null;
            if (! is_string($v) || $v === '') {
                $add('versions', $twin, "the run did not record which {$name} it loaded");
            }
        }

        $steps = [];
        $failures = [];
        foreach (self::STEPS as $i => $call) {
            $na = ! isset($applicable[$call]) || ($call === 'cross-twin-parity' && count($twins) < 2);
            if (! $na && $looked[$call] === 0 && $problems[$call] === []) {
                $add($call, null, 'nothing was observed to check');
            }
            $pass = $problems[$call] === [];
            $steps[] = ['index' => $i, 'call' => $call, 'by' => 'lab', 'pass' => $pass,
                'twins' => array_combine($twins, array_map(static fn (string $t): bool => ! isset($failed[$call][$t]), $twins)),
                'problems' => array_slice($problems[$call], 0, 40),
                'text' => $na ? "not applicable to {$provider}: no scenario of this provider exercises it"
                    : ($pass ? "{$looked[$call]} observation(s) checked" : count($problems[$call]).' problem(s)')];
            if (! $pass) {
                $failures[] = ['check' => $call, 'step' => $i, 'detail' => implode('; ', array_slice($problems[$call], 0, 8))];
            }
        }
        foreach ((array) ($run['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'capture', 'step' => null, 'detail' => (string) $error];
        }
        foreach ($twins as $twin) {
            foreach ((array) ($run['twins'][$twin]['errors'] ?? []) as $error) {
                $failures[] = ['check' => 'capture', 'step' => null, 'detail' => "{$twin}: {$error}"];
            }
        }

        return ['steps' => $steps, 'failures' => $failures, 'findings' => $findings];
    }

    /**
     * Requests per twin, scenario and method, from the server's own log.
     *
     * @param  list<array<string,mixed>>  $requests
     * @return array<string, array<string, array<string,int>>>
     */
    public static function requestCounts(array $requests): array
    {
        $out = [];
        foreach ($requests as $q) {
            if (($q['kind'] ?? null) !== 'request' || ! is_string($q['twin'] ?? null) || ! is_string($q['scenario'] ?? null)) {
                continue;
            }
            $m = (string) $q['method'];
            $out[$q['twin']][$q['scenario']][$m] = ($out[$q['twin']][$q['scenario']][$m] ?? 0) + 1;
        }
        foreach ($out as &$byScenario) {
            foreach ($byScenario as &$byMethod) {
                ksort($byMethod);
            }
        }

        return $out;
    }

    /** Null and absent members are the same fact; member order does not matter. */
    public static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::canonical(...), $value);
        }
        $out = [];
        foreach ($value as $k => $v) {
            if ($v !== null) {
                $out[$k] = self::canonical($v);
            }
        }
        ksort($out);

        return $out;
    }

    /** What two twins are compared on: the value, or the error's fancy-git code. */
    private static function view(array $r): array
    {
        return ($r['outcome'] ?? null) === 'ok'
            ? ['ok' => $r['value'] ?? null]
            : ['error' => $r['error']['code'] ?? null];
    }

    private static function requestWhy(string $check, string $method, int $seen, int $want): string
    {
        return match (true) {
            $check === 'retry-semantics' && $method === 'POST' && $seen > $want => ': a POST was replayed, so the host may now hold two of what was created',
            $check === 'retry-semantics' && $method === 'GET' && $seen < $want => ': a transient 5xx on a GET was not retried',
            $check === 'retry-semantics' && $seen > $want => ': it retried when it should have surfaced the limit',
            $check === 'pagination-completeness' && $seen > $want => ': it asked for a page past the last',
            $check === 'pagination-completeness' && $seen < $want => ': it stopped before the last page',
            default => '',
        };
    }

    private static function describe(array $r): string
    {
        $e = (array) ($r['error'] ?? []);

        return ($e['class'] ?? 'an error').' (code '.var_export($e['code'] ?? null, true).', status '.var_export($e['status'] ?? null, true).'): '.self::short((string) ($e['message'] ?? ''));
    }

    /** Equal as JSON values: member order does not matter, list order does. */
    private static function sameJson(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            if (array_is_list($a) !== array_is_list($b) || count($a) !== count($b)) {
                return $a === [] && $b === [];
            }
            foreach ($a as $k => $v) {
                if (! array_key_exists($k, $b) || ! self::sameJson($v, $b[$k])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    private static function short(mixed $value): string
    {
        $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES);

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 199).'...' : $text;
    }
}
