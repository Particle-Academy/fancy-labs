<?php

declare(strict_types=1);
use Composer\InstalledVersions;
use FancyGit\Bitbucket\BitbucketProvider;
use FancyGit\Error\GitException;
use FancyGit\GitHub\GitHubProvider;
use FancyGit\GitLab\GitLabProvider;
use GuzzleHttp\Client;

/*
| The `git-adapter` benchmark's PHP twin driver: the candidate adapter, loaded
| through the benchmark's own Composer host's autoloader exactly as a consumer
| loads it, driven through every scenario of one provider against the lab's
| fake provider server. The TypeScript twin (drive.mjs) runs the same scenarios.
|
|   php -d curl.cainfo=<ca> -d openssl.cafile=<ca> lanes/git-adapter/drive.php <job.json>
|
| job: {"scenarios", "provider", "host", "control", "out"}
|
| The run's throwaway certificate is trusted through php.ini (curl.cainfo,
| openssl.cafile), which is where a consumer's PHP gets its trust from: no
| adapter is handed a client configured by the lab, except Bitbucket's, whose
| constructor takes the Guzzle client a consumer passes (a default one here).
|
| Per scenario it records the outcome (a value, or an error with its fancy-git
| code) and how long the call took. A value is written canonically: JSON, with
| null members dropped (an optional field is the same fact either way).
*/

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 512, JSON_THROW_ON_ERROR);
$spec = $doc['providers'][$job['provider']];
$out = ['twin' => 'php', 'provider' => $job['provider'], 'versions' => [], 'results' => [], 'errors' => []];

$packages = [
    'github' => 'particle-academy/fancy-git-github',
    'gitlab' => 'particle-academy/fancy-git-gitlab',
    'bitbucket' => 'particle-academy/fancy-git-bitbucket',
];

$text = static function (mixed $value, array $vars) use (&$text): string {
    if (is_array($value) && array_is_list($value)) {
        return implode('', array_map(static fn (mixed $part): string => $text($part, $vars), $value));
    }
    if (is_array($value) && is_string($value['repeat'] ?? null)) {
        return str_repeat($value['repeat'], (int) $value['count']);
    }

    return str_replace(['{origin}', '{base}', '{api}'], [$vars['origin'], $vars['base'], $vars['api']], (string) $value);
};

$fill = static function (mixed $value, array $vars) use (&$fill, $text): mixed {
    if (is_array($value)) {
        return array_map(static fn (mixed $v): mixed => $fill($v, $vars), $value);
    }

    return is_string($value) ? $text($value, $vars) : $value;
};

$canonical = static function (mixed $value) use (&$canonical): mixed {
    if (is_object($value)) {
        $value = json_decode((string) json_encode($value), true);
    }
    if (! is_array($value)) {
        return $value;
    }
    if (array_is_list($value)) {
        return array_map($canonical, $value);
    }
    $o = [];
    ksort($value);
    foreach ($value as $k => $v) {
        if ($v !== null) {
            $o[$k] = $canonical($v);
        }
    }

    return $o;
};

$failure = static function (Throwable $e): array {
    $code = null;
    $status = null;
    if ($e instanceof GitException) {
        $code = $e->errorCode->value;
        $status = $e->getCode() !== 0 ? $e->getCode() : null;
    }

    return ['code' => $code, 'status' => $status, 'class' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)];
};

$begin = static function (string $id) use ($job): array {
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "content-type: application/json\r\n",
        'content' => json_encode(['twin' => 'php', 'provider' => $job['provider'], 'id' => $id]), 'ignore_errors' => true, 'timeout' => 10]]);
    $answer = @file_get_contents('http://127.0.0.1:'.$job['control'].'/scenario', false, $context);
    $vars = is_string($answer) ? json_decode($answer, true) : null;
    if (! is_array($vars) || ! isset($vars['base'])) {
        throw new RuntimeException("the fake provider does not know {$job['provider']} {$id}");
    }

    return $vars;
};

$make = static function (string $baseUrl) use ($job, $doc): object {
    return match ($job['provider']) {
        'github' => GitHubProvider::withToken($doc['token'], $baseUrl),
        'gitlab' => GitLabProvider::withToken($doc['token'], $baseUrl),
        'bitbucket' => new BitbucketProvider(new Client, $doc['token'], $baseUrl),
    };
};

$walk = static function (object $provider, string $method, array $ref, int $limit) use ($doc): array {
    $pages = [];
    $items = [];
    $cursor = null;
    for ($i = 0; $i < (int) $doc['max_walk_pages']; $i++) {
        $page = $provider->{$method}($ref, ['limit' => $limit] + ($cursor === null ? [] : ['cursor' => $cursor]));
        $next = $page['nextCursor'] ?? null;
        $pages[] = ['count' => count($page['items']), 'nextCursor' => $next === '' ? null : $next];
        array_push($items, ...$page['items']);
        if ($next === null || $next === '') {
            break;
        }
        $cursor = $next;
    }

    return ['pages' => $pages, 'items' => $items];
};

try {
    require $job['host'].'/vendor/autoload.php';
    $name = $packages[$job['provider']];
    $out['versions'][$name] = InstalledVersions::isInstalled($name) ? InstalledVersions::getPrettyVersion($name) : null;
    $out['versions']['particle-academy/fancy-git'] = InstalledVersions::isInstalled('particle-academy/fancy-git') ? InstalledVersions::getPrettyVersion('particle-academy/fancy-git') : null;

    foreach ($spec['scenarios'] as $s) {
        try {
            $vars = $begin($s['id']);
        } catch (Throwable $e) {
            $out['errors'][] = "{$s['id']}: ".$e->getMessage();

            continue;
        }
        $baseUrl = isset($s['base']) ? $text($s['base'], $vars) : $vars['base'];
        $ref = $fill($spec['ref'], $vars);
        $a = $s['args'] ?? [];
        $t0 = hrtime(true);
        try {
            $provider = $make($baseUrl);
            $value = match ($s['op']) {
                'identify' => $provider->identify($a['remote']),
                'repository' => $provider->repository($ref),
                'getReview' => $provider->getReview($ref, (int) $a['number']),
                'createReview' => $provider->createReview($ref, $a['input']),
                'compare' => $provider->compare($ref, $a['base'], $a['head']),
                'checks' => $provider->checks($ref, $a['revision']),
                'getIssue' => $provider->getIssue($ref, (int) $a['number']),
                'createIssue' => $provider->createIssue($ref, $a['input']),
                'walkReviews' => $walk($provider, 'listReviews', $ref, (int) $a['limit']),
                'walkIssues' => $walk($provider, 'listIssues', $ref, (int) $a['limit']),
            };
            $out['results'][$s['id']] = ['outcome' => 'ok', 'value' => $canonical($value), 'ms' => (int) round((hrtime(true) - $t0) / 1e6)];
        } catch (Throwable $e) {
            $out['results'][$s['id']] = ['outcome' => 'error', 'error' => $failure($e), 'ms' => (int) round((hrtime(true) - $t0) / 1e6)];
        }
    }
} catch (Throwable $e) {
    $out['errors'][] = 'the driver failed: '.$e::class.': '.$e->getMessage();
}

file_put_contents($job['out'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
