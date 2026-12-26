<?php

declare(strict_types=1);

require __DIR__.'/../common/client.php';
$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, flags: JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, flags: JSON_THROW_ON_ERROR);
lab_live($job, static function () use ($job, $doc): array {
    $tenants = [];
    foreach ($doc['live']['accounts'] as $tenant => $email) {
        $client = new LabClient($job['base']);
        $failed = $client->login('/__lab/audit-log', $email, 'wrong-fixture-password');
        $failed_business = $client->request('POST', '/__lab/audit-log/business', []);
        $login = $client->login('/__lab/audit-log', $email, $doc['live']['password']);
        $business = $client->request('POST', '/__lab/audit-log/business', []);
        $unbound = $client->request('GET', '/__lab/audit-log/unbound/'.$tenant);
        $events = $client->request('GET', '/__lab/audit-log/events/'.$tenant);
        $foreign = $client->request('GET', '/__lab/audit-log/events/'.($tenant === 'tenant-a' ? 'tenant-b' : 'tenant-a'));
        $tenants[$tenant] = compact('failed', 'failed_business', 'login', 'business', 'unbound', 'events', 'foreign');
    }

    return ['tenants' => $tenants];
});
