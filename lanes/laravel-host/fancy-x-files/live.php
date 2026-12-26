<?php

declare(strict_types=1);

require __DIR__.'/../common/client.php';
$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
lab_live($job, static function () use ($job, $doc): array {
    $client = new LabClient($job['base']);
    $out = ['fetched_at' => time(), 'files' => [], 'policies' => [], 'lines' => []];
    foreach (['robots' => '/robots.txt', 'security' => '/.well-known/security.txt', 'llms' => '/llms.txt', 'sitemap' => '/sitemap.xml'] as $name => $path) {
        $out['files'][$name] = $client->request('GET', $path);
    }
    $ask = static function (array $input) use ($client): array {
        $response = $client->request('POST', '/__lab/x-files/policy', $input);

        return ['status' => $response['status'], 'answer' => json_decode($response['body'], true)];
    };
    foreach (['*', 'ResearchBot', 'UnknownCrawler'] as $agent) {
        foreach (['/admin', '/admin/users', '/internal', '/internal/key', '/docs'] as $path) {
            $out['protected'][$agent][$path] = $ask(['robots' => $out['files']['robots']['body'], 'agent' => $agent, 'path' => $path]);
        }
    }
    $repeat = static fn (array $parts): string => implode('', array_map(static fn (array $part): string => str_repeat($part[0], $part[1]), $parts));
    foreach ($doc['live']['policies'] as $id => $case) {
        $out['policies'][$id] = $ask(['robots' => "User-agent: *\nDisallow: ".$repeat($case['pattern'])."\n", 'path' => $repeat($case['path'])]);
    }
    foreach ($doc['live']['newline_fields'] as $field) {
        foreach ($doc['live']['breaks'] as $id => $break) {
            $response = $client->request('POST', '/__lab/x-files/line', ['field' => $field, 'value' => 'alpha'.$break.'Injected: yes']);
            $out['lines'][$field][$id] = ['status' => $response['status'], 'answer' => json_decode($response['body'], true)];
        }
    }

    return $out;
});
