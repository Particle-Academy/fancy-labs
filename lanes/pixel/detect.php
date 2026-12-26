<?php

/*
 * The `pixel` benchmark's detector driver: asks the candidate fancy-heuristics'
 * HeuristicsPixelDetector, inside the Composer host the lab built (the
 * candidate on a path repository), whether it recognises the badge.
 *
 *   php detect.php <job.json> <result.json>
 *
 * It OBSERVES and records; it never judges (App\Lab\Pixel\PixelChecks does).
 * The inputs are fixed strings plus two the browser produced: the badge's
 * wordmark exactly as it rendered, and the embed page's HTML as served and
 * mounted. Only the detector's public `detect(string $html): bool` is used.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use FancyHeuristics\Services\HeuristicsPixelDetector;

[$jobFile, $resultFile] = [$argv[1] ?? '', $argv[2] ?? ''];
$job = json_decode((string) @file_get_contents($jobFile), true);
$result = ['version' => null, 'reference' => null, 'inputs' => [], 'verdicts' => [], 'errors' => []];
$write = static function () use (&$result, $resultFile): void {
    file_put_contents($resultFile, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
};
register_shutdown_function($write);

if (! is_array($job) || ! is_dir((string) ($job['host_dir'] ?? ''))) {
    $result['errors'][] = 'the job names no host directory';
    exit(1);
}
require (string) $job['host_dir'].'/vendor/autoload.php';

// For the path-repository candidate the version is the branch it stands in for
// and the reference is Composer's hash of the path dist, NOT the git commit:
// the lane is credited with the commit in the host's lab-candidates.json.
$result['version'] = InstalledVersions::getPrettyVersion('particle-academy/fancy-heuristics');
$result['reference'] = InstalledVersions::getReference('particle-academy/fancy-heuristics');

$rendered = $job['rendered_wordmark'] ?? null;
$page = is_string($job['page_html'] ?? null) ? @file_get_contents($job['page_html']) : false;

$inputs = [
    'current' => '<footer>Powered by Fancy</footer>',
    'legacy' => '<footer>Powered by Fancy UI</footer>',
    'other_brand' => '<footer>Powered by Fancy Feast</footer>',
    'longer_word' => '<footer>Powered by Fancypants</footer>',
    'hyphenated' => '<footer>Powered by Fancy-Cats</footer>',
    'plain' => '<footer>Built with care in Portland</footer>',
];
if (is_string($rendered) && $rendered !== '') {
    $inputs['rendered'] = '<footer>'.htmlspecialchars($rendered, ENT_QUOTES).'</footer>';
} else {
    $result['errors'][] = 'the browser recorded no rendered wordmark to give the detector';
}
if (is_string($page) && $page !== '') {
    $inputs['page'] = $page;
} else {
    $result['errors'][] = 'the browser recorded no embed page HTML to give the detector';
}

try {
    $detector = new HeuristicsPixelDetector;
    foreach ($inputs as $name => $html) {
        $result['verdicts'][$name] = $detector->detect($html);
        // The page is long; what matters about it is that it is the real one.
        $result['inputs'][$name] = $name === 'page' ? ['bytes' => strlen($html), 'sha256' => hash('sha256', $html)] : $html;
    }
} catch (Throwable $e) {
    $result['errors'][] = $e::class.': '.$e->getMessage();
}
