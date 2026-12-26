<?php

/*
 * The `template` benchmark's driver: a quote with a page per pricing model,
 * rendered through the candidate fancy-template and written by fine-print,
 * inside the Composer host the lab built (the candidate on a path repository,
 * fine-print from Packagist), exactly as a consumer installs both.
 *
 *   php quote.php <job.json> <result.json>
 *
 * It OBSERVES and records; it never judges. Every step writes what the
 * packages answered into `observations.<step>`, and App\Lab\Template\TemplateChecks
 * compares those with what the use case says must happen. A step that throws
 * records its error and the run goes on, so one defect cannot hide the others.
 *
 * The template, its control and the data are lanes/template/quote.json. Only
 * the packages' public API is used: Template::inspect, Template::render and
 * fine-print's Agent (validate, lint, toBytes, read).
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use FancyTemplate\Template;
use FinePrint\Agent;

[$jobFile, $resultFile] = [$argv[1] ?? '', $argv[2] ?? ''];
$job = json_decode((string) @file_get_contents($jobFile), true);
$result = ['version' => null, 'reference' => null, 'fine_print' => null, 'observations' => [], 'errors' => []];
$write = static function () use (&$result, $resultFile): void {
    file_put_contents($resultFile, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
};
register_shutdown_function($write);

if (! is_array($job) || ! is_dir((string) ($job['host_dir'] ?? ''))) {
    $result['errors'][] = 'the job names no host directory';
    exit(1);
}
require (string) $job['host_dir'].'/vendor/autoload.php';

// What Composer says it installed. For the path-repository candidate the
// version is the branch it stands in for and the reference is Composer's hash
// of the path dist, NOT the git commit: the lane is credited with the commit
// in the host's lab-candidates.json (UsedPackages::projectUsage).
$result['version'] = InstalledVersions::getPrettyVersion('particle-academy/fancy-template');
$result['reference'] = InstalledVersions::getReference('particle-academy/fancy-template');
$result['fine_print'] = InstalledVersions::getPrettyVersion('particle-academy/fine-print');

$case = json_decode((string) file_get_contents(__DIR__.'/quote.json'), true, 512, JSON_THROW_ON_ERROR);
$template = $case['template'];
$data = $case['data'];

/** Record one step; a throw is recorded as that step's error, never fatal. */
$observe = static function (string $step, callable $fn) use (&$result): mixed {
    try {
        $value = $fn();
        $result['observations'][$step] = $value;

        return $value;
    } catch (Throwable $e) {
        $code = property_exists($e, 'errorCode') ? ' ['.$e->errorCode.(property_exists($e, 'path') ? ' at '.$e->path : '').']' : '';
        $result['observations'][$step] = ['error' => $e::class.$code.': '.$e->getMessage()];

        return null;
    }
};

/** Every run's text in a block, joined. */
$text = static function (array $block): string {
    return implode('', array_map(static fn (array $r): string => (string) ($r['text'] ?? ''), $block['runs'] ?? []));
};
/** A table as rows of cell texts. */
$rows = static function (array $table) use ($text): array {
    return array_map(static fn (array $row): array => array_map(
        static fn (array $cell): string => implode(' ', array_map($text, $cell['blocks'] ?? [])),
        $row['cells'] ?? [],
    ), $table['rows'] ?? []);
};

$editorBefore = json_encode($template['editor'] ?? null, JSON_THROW_ON_ERROR);

// ---------------------------------------------------------------- at save time
$observe('inspect-clean', static function () use ($template): array {
    $out = Template::inspect($template);

    return ['ok' => $out['ok'], 'issues' => array_map(static fn (array $i): string => $i['code'].' '.$i['path'], $out['issues'])];
});

$observe('editor-bounded', static function () use ($template): array {
    $out = Template::inspect($template, ['limits' => ['editorBytes' => 16]]);

    return ['issues' => array_map(static fn (array $i): string => $i['code'].' '.$i['path'], $out['issues'])];
});

// ------------------------------------------------------------------ the render
$doc = null;
$observe('rendered', static function () use ($template, $data, &$doc): array {
    $doc = Template::render($template, $data);

    return ['keys' => array_keys($doc)];
});

$need = static function () use (&$doc): array {
    if (! is_array($doc)) {
        throw new RuntimeException('the template did not render (see `rendered`)');
    }

    return $doc;
};

$observe('block-order', static fn (): array => array_map(static fn (array $b): string => (string) ($b['type'] ?? '?'), $need()['blocks']));
$observe('headings', static fn (): array => array_values(array_map($text, array_filter($need()['blocks'], static fn (array $b): bool => ($b['type'] ?? null) === 'heading'))));
$observe('tables', static fn (): array => array_values(array_map($rows, array_filter($need()['blocks'], static fn (array $b): bool => ($b['type'] ?? null) === 'table'))));
$observe('paragraphs', static fn (): array => array_values(array_map($text, array_filter($need()['blocks'], static fn (array $b): bool => ($b['type'] ?? null) === 'paragraph'))));

// `rendered` here: a template that never rendered leaves its editor alone
// trivially, so the step only counts when the render happened.
$observe('editor-untouched', static function () use ($template, $editorBefore, &$doc): array {
    return [
        'rendered' => is_array($doc),
        'unchanged' => json_encode($template['editor'] ?? null, JSON_THROW_ON_ERROR) === $editorBefore,
        'in_output' => is_array($doc) && array_key_exists('editor', $doc),
    ];
});

// The same template without `editor`: isolates $spread, so a release that
// refuses the editor key cannot hide whether it can spread.
$observe('spread-alone', static function () use ($template, $data): array {
    unset($template['editor']);

    return array_map(static fn (array $b): string => (string) ($b['type'] ?? '?'), Template::render($template, $data)['blocks']);
});

// ------------------------------------------------- a release-independent control
$observe('control-each', static function () use ($case, $rows): array {
    $control = Template::render($case['control'], ['lines' => $case['data']['models'][0]['lines']]);

    return $rows($control['blocks'][0]);
});

// --------------------------------------------------------- written by fine-print
$observe('fine-print-accepts', static function () use ($need): array {
    $d = $need();
    $lintErrors = array_values(array_filter(Agent::lint($d), static fn (array $f): bool => ($f['severity'] ?? null) === 'error'));

    return ['validate' => count(Agent::validate($d)), 'lint_errors' => count($lintErrors)];
});

$observe('read-back', static function () use ($need): array {
    $read = Agent::read(Agent::toBytes($need()));

    return ['pageCount' => $read['pageCount'], 'pages' => array_map(
        static fn (array $p): string => str_replace("\r\n", "\n", (string) $p['text']),
        $read['pages'],
    )];
});
