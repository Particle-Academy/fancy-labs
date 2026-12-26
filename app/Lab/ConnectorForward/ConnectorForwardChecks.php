<?php

declare(strict_types=1);

namespace App\Lab\ConnectorForward;

/**
 * Judges one `connector-forward` capture (ConnectorForwardRunner::capture):
 * for every scenario, what each Inbox host (TypeScript `js`, PHP `php`)
 * STORED as the sender, the parse it acted on, and how long receive() took.
 *
 * Every expectation comes from lanes/connector-forward/scenarios.json, written
 * by hand; nothing is captured from a twin and replayed as the expectation.
 *
 * Each scenario belongs to ONE check (its `check`). Parity also looks across
 * every scenario, and the time bound applies to every `bounded` one. Each
 * finding names the twin that failed it, so a defect in one twin is never
 * charged to the other, and a scenario a twin never answered fails its check,
 * so a capture that lost a twin cannot pass.
 */
final class ConnectorForwardChecks
{
    public const TWINS = ['js', 'php'];

    public const STEPS = ['attribution', 'none-passthrough', 'trust', 'parity', 'hostile-time-bounds', 'versions'];

    /** What `none` must be: every field but the format null, never a guess. */
    public const NONE = ['format' => 'none', 'from' => null, 'date' => null, 'subject' => null, 'to' => null, 'cc' => null, 'body' => null, 'note' => null];

    /**
     * @param  array<string,mixed>  $run
     * @param  list<string>  $twins  the twins judged; parity needs both
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string}>, findings: list<array{check:string, twin:string, scenario:?string, text:string}>}
     */
    public static function evaluate(array $run, array $twins = self::TWINS): array
    {
        $doc = ConnectorForwardScenarios::load();
        $bound = (int) $doc['bound_ms'];
        $problems = array_fill_keys(self::STEPS, []);
        $failed = array_fill_keys(self::STEPS, []);
        $looked = array_fill_keys(self::STEPS, 0);
        $findings = [];
        $add = static function (string $check, ?string $twin, ?string $scenario, string $problem) use (&$problems, &$failed, &$findings): void {
            $text = ($scenario === null ? '' : "{$scenario}: ").$problem;
            $problems[$check][] = ($twin === null ? '' : "{$twin} ").$text;
            foreach ($twin === null ? self::TWINS : [$twin] as $t) {
                $failed[$check][$t] = true;
            }
            $findings[] = ['check' => $check, 'twin' => $twin ?? 'both', 'scenario' => $scenario, 'text' => $text];
        };

        foreach (ConnectorForwardScenarios::all() as $s) {
            $id = (string) $s['id'];
            $check = (string) $s['check'];
            $expect = (array) $s['expect'];
            $bounded = ($s['bounded'] ?? false) === true;

            foreach ($twins as $twin) {
                $r = $run['twins'][$twin]['results'][$id] ?? null;
                $looked[$check]++;
                if ($bounded && $check !== 'hostile-time-bounds') {
                    $looked['hostile-time-bounds']++;
                }
                if (! is_array($r)) {
                    $add($check, $twin, $id, 'never observed');
                    if ($bounded && $check !== 'hostile-time-bounds') {
                        $add('hostile-time-bounds', $twin, $id, 'never observed');
                    }

                    continue;
                }
                if (($r['outcome'] ?? null) !== 'ok') {
                    $add($check, $twin, $id, 'the host threw '.self::short(($r['error']['class'] ?? 'an error').': '.($r['error']['message'] ?? '')).', so nothing was recorded');

                    continue;
                }
                $record = $r['record'] ?? null;
                $forward = $r['forward'] ?? null;
                $format = is_array($forward) ? ($forward['format'] ?? null) : null;

                switch ($check) {
                    case 'attribution':
                        if ($format !== $expect['format']) {
                            $add($check, $twin, $id, 'parsed as '.var_export($format, true).", the client wrote a {$expect['format']} forward");
                        }
                        if (! self::sameJson($record, $expect['record'])) {
                            $add($check, $twin, $id, 'recorded '.self::who($record).', the original sender is '.self::who($expect['record']).self::diff($record, $expect['record']));
                        }
                        break;

                    case 'none-passthrough':
                        if (! self::sameJson($forward, self::NONE)) {
                            $add($check, $twin, $id, 'the parse was '.self::short($forward).', `none` with every other field null is the contract');
                        }
                        if (! self::sameJson($record, $expect['record'])) {
                            $add($check, $twin, $id, 'recorded '.self::who($record).', the envelope sender as it arrived is '.self::who($expect['record']).self::diff($record, $expect['record']));
                        }
                        break;

                    case 'trust':
                        if ($format !== $expect['format']) {
                            // Without a detected forward the host had nothing to refuse, so the scenario tested nothing.
                            $add($check, $twin, $id, 'the forward was not detected ('.var_export($format, true).", not {$expect['format']}), so trust was never exercised");
                        }
                        if (! self::sameJson($record, $expect['record'])) {
                            $add($check, $twin, $id, (is_array($record) && ($record['attributed'] ?? false) === true
                                ? 're-attributed a forward from an unknown sender to '.self::who($record)
                                : 'recorded '.self::who($record)).', the untrusted envelope sender is '.self::who($expect['record']).self::diff($record, $expect['record']));
                        }
                        break;

                    case 'hostile-time-bounds':
                        if (($expect['answered'] ?? false) === true && ! is_string($r['record_sha256'] ?? null)) {
                            $add($check, $twin, $id, 'the host stored nothing for a hostile input');
                        }
                        break;
                }

                if ($bounded) {
                    $ms = $r['ms'] ?? null;
                    if (! is_int($ms)) {
                        $add('hostile-time-bounds', $twin, $id, 'the driver did not time receive()');
                    } elseif ($ms > $bound) {
                        $add('hostile-time-bounds', $twin, $id, "took {$ms} ms on a hostile input, over the {$bound} ms bound");
                    }
                }
            }

            // ---- the same message, the same parse and the same record, from both twins
            if (count($twins) === 2) {
                $looked['parity']++;
                $js = $run['twins']['js']['results'][$id] ?? null;
                $php = $run['twins']['php']['results'][$id] ?? null;
                if (! is_array($js) || ! is_array($php)) {
                    $add('parity', null, $id, 'never observed on '.(! is_array($js) ? 'js' : 'php'));
                } elseif (($js['outcome'] ?? null) !== ($php['outcome'] ?? null)) {
                    $add('parity', null, $id, "js {$js['outcome']}, php {$php['outcome']}");
                } elseif (($js['outcome'] ?? null) === 'ok') {
                    foreach (['forward' => 'the parse', 'record' => 'the stored record'] as $part => $what) {
                        if (($js[$part.'_sha256'] ?? null) === null || ($js[$part.'_sha256'] ?? null) !== ($php[$part.'_sha256'] ?? null)) {
                            $add('parity', null, $id, "{$what} differs".(isset($js[$part], $php[$part]) ? self::diff($js[$part], $php[$part], 'js', 'php')
                                : ' (js '.($js[$part.'_bytes'] ?? '?').' bytes, php '.($php[$part.'_bytes'] ?? '?').' bytes)'));
                        }
                    }
                }
            }
        }

        // ---- what ran: both twins name a release, and it is the same one
        $looked['versions']++;
        $js = in_array('js', $twins, true) ? ($run['twins']['js']['versions'][ConnectorForwardPackages::NPM_NAME] ?? null) : null;
        $php = in_array('php', $twins, true) ? ($run['twins']['php']['versions']['release'] ?? null) : null;
        if (in_array('js', $twins, true) && (! is_string($js) || $js === '')) {
            $add('versions', 'js', null, 'the run did not record which '.ConnectorForwardPackages::NPM_NAME.' it loaded');
        }
        if (in_array('php', $twins, true) && (! is_string($php) || $php === '')) {
            $add('versions', 'php', null, 'the run did not record which '.ConnectorForwardPackages::COMPOSER_NAME.' release it loaded');
        }
        if (is_string($js) && $js !== '' && is_string($php) && $php !== '' && $js !== $php) {
            $add('versions', null, null, "the TypeScript twin loaded {$js} and the PHP tree is release {$php}: not one release");
        }

        $steps = [];
        $failures = [];
        foreach (self::STEPS as $i => $call) {
            $na = $call === 'parity' && count($twins) < 2;
            if (! $na && $looked[$call] === 0 && $problems[$call] === []) {
                $add($call, null, null, 'nothing was observed to check');
            }
            $pass = $problems[$call] === [];
            $steps[] = ['index' => $i, 'call' => $call, 'by' => 'lab', 'pass' => $pass,
                'twins' => array_combine($twins, array_map(static fn (string $t): bool => ! isset($failed[$call][$t]), $twins)),
                'problems' => array_slice($problems[$call], 0, 40),
                'text' => $na ? 'not applicable: one twin was judged' : ($pass ? "{$looked[$call]} observation(s) checked" : count($problems[$call]).' problem(s)')];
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

    private static function who(mixed $record): string
    {
        if (! is_array($record) || ! is_array($record['sender'] ?? null)) {
            return self::short($record);
        }
        $name = $record['sender']['name'] ?? null;
        $address = $record['sender']['address'] ?? null;

        return ($name === null ? '(no name)' : '"'.$name.'"').' <'.($address ?? 'no address').'>';
    }

    /** The members that differ, named, so a finding says what moved. */
    private static function diff(mixed $a, mixed $b, string $left = 'got', string $right = 'want'): string
    {
        if (! is_array($a) || ! is_array($b)) {
            return '';
        }
        $moved = [];
        foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $k) {
            if (! self::sameJson($a[$k] ?? null, $b[$k] ?? null)) {
                $moved[] = "{$k}: {$left} ".self::short($a[$k] ?? null).", {$right} ".self::short($b[$k] ?? null);
            }
        }

        return $moved === [] ? '' : ' ('.implode('; ', array_slice($moved, 0, 4)).')';
    }

    /** Equal as JSON values: member order does not matter, list order does. */
    public static function sameJson(mixed $a, mixed $b): bool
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
        $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return mb_strlen($text) > 160 ? mb_substr($text, 0, 159).'...' : $text;
    }
}
