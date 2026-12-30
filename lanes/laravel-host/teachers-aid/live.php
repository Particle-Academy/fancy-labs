<?php

declare(strict_types=1);

require __DIR__.'/../common/client.php';
$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, flags: JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, flags: JSON_THROW_ON_ERROR);
$proof = json_decode((string) file_get_contents(dirname($job['storage']).'/teachers-job.json'), true, flags: JSON_THROW_ON_ERROR);
lab_live($job, static function () use ($job, $doc, $proof): array {
    $client = new LabClient($job['base'], ['X-Lab-Run' => $proof['nonce']]);
    $normal = $client->request('POST', '/__lab/teachers-aid/turn', ['scenario' => 'normal']);
    $id = json_decode($normal['body'], true)['turn_id'] ?? 0;
    $no_review = $client->request('POST', '/__lab/teachers-aid/apply/'.$id, ['approved' => false]);
    $apply = $client->request('POST', '/__lab/teachers-aid/apply/'.$id, ['approved' => true]);
    $unfinished = [];
    foreach ($doc['live']['endings'] as $id => $reason) {
        $unfinished[$id] = $client->request('POST', '/__lab/teachers-aid/turn', ['scenario' => 'bad-'.$id, 'reason' => $reason]);
    }
    $refused = $client->request('POST', '/__lab/teachers-aid/turn', ['scenario' => 'refused']);
    $legacy = $client->request('GET', '/__lab/teachers-aid/legacy');

    return compact('normal', 'no_review', 'apply', 'unfinished', 'refused', 'legacy');
});
