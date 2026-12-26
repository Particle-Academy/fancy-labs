<?php

declare(strict_types=1);

/*
| The fancy-mlm benchmark's client leg: the served host, driven over real
| HTTP the way a visitor's browser drives it.
|
|   php lanes/laravel-host/fancy-mlm/live.php <job.json>          (cwd: the lab)
|
| A visitor follows a sponsor's referral link (and refreshes it, and later
| follows a second sponsor's), registers through the starter kit's own
| Fortify POST /register, which signs them in and migrates their session, and
| then completes the host's onboarding, which attributes them. A second
| visitor registers without ever following a link. Every request carries a
| distinctive User-Agent and an X-Forwarded-For, and afterwards the run's
| database is read back to show neither was stored. Observations only:
| FancyMlmChecks judges them.
*/

require __DIR__.'/../common/client.php';

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
$live = $doc['live'];

lab_live($job, static function () use ($job, $live): array {
    $headers = ['User-Agent' => $live['user_agent'], 'X-Forwarded-For' => $live['forwarded_for']];
    $json = static fn (array $r): ?array => is_array($d = json_decode($r['body'], true)) ? $d : null;
    $keep = static fn (array $r): array => ['status' => $r['status'], 'body' => $json($r) ?? substr($r['body'], 0, 500)];

    $sponsors = $json((new LabClient($job['base'], $headers))->request('GET', '/lab-mlm/fixture'))['sponsors'] ?? [];
    $byName = array_column($sponsors, null, 'name');
    $alpha = $byName['lab-mlm-sponsor-alpha'] ?? null;
    $beta = $byName['lab-mlm-sponsor-beta'] ?? null;
    if (! is_array($alpha) || ! is_array($beta) || ! is_string($alpha['code'] ?? null) || ! is_string($beta['code'] ?? null)) {
        throw new RuntimeException('The seeded sponsors and their codes are not listed at /lab-mlm/fixture.');
    }
    $out = ['sponsors' => ['alpha' => $alpha['member_id'], 'beta' => $beta['member_id']]];

    // The referred visitor: alpha's link, a refresh, then beta's link, then sign-up.
    $v = new LabClient($job['base'], $headers);
    $out['scan_first'] = $keep($v->request('GET', '/lab-mlm/r/'.$alpha['code']));
    $out['scan_repeat'] = $keep($v->request('GET', '/lab-mlm/r/'.$alpha['code']));
    $out['scan_second'] = $keep($v->request('GET', '/lab-mlm/r/'.$beta['code']));
    $out['scan_unknown'] = $keep($v->request('GET', '/lab-mlm/r/'.$live['unknown_code']));
    $out['register'] = $keep($v->request('POST', '/register', ['name' => 'Referred Visitor', 'email' => 'referred@example.test',
        'password' => $live['password'], 'password_confirmation' => $live['password']]));
    $out['onboard'] = $keep($v->request('POST', '/lab-mlm/onboard'));
    $out['onboard_again'] = $keep($v->request('POST', '/lab-mlm/onboard'));

    // A visitor who never followed a link.
    $w = new LabClient($job['base'], $headers);
    $w->request('GET', '/lab-mlm/csrf');
    $out['unreferred_register'] = $keep($w->request('POST', '/register', ['name' => 'Walk In', 'email' => 'walk-in@example.test',
        'password' => $live['password'], 'password_confirmation' => $live['password']]));
    $out['unreferred_onboard'] = $keep($w->request('POST', '/lab-mlm/onboard'));

    // What the run's database holds afterwards, in every fancy-mlm table.
    $pdo = new PDO('sqlite:'.dirname($job['storage']).'/host.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $dump = [];
    foreach ($pdo->query("select name from sqlite_master where type = 'table' and name like 'mlm_%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $dump[$table] = $pdo->query('select * from "'.$table.'"')->fetchAll(PDO::FETCH_ASSOC);
    }
    $out['db'] = $dump;

    return $out;
});
