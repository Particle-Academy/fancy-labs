<?php

declare(strict_types=1);

/*
| The fancy-live benchmark's client leg: the served host, driven over real
| HTTP the way a browser's Pusher client and the host's own pages drive it.
|
|   php lanes/laravel-host/fancy-live/live.php <job.json>        (cwd: the lab)
|
| job: {"base": <host>, "aux_log": <fake Pusher request log>, "scenarios": ..., "out": ..., "storage": <the run's storage>}
|
| A guest and a signed-in owner (through the starter kit's own Fortify POST
| /login, with the CSRF cookie a page sets) ask /broadcasting/auth for
| channels; the owner then touches a room, which the host broadcasts, and the
| request the fake Pusher API received is reported verbatim. Observations
| only: FancyLiveChecks verifies the signatures itself.
*/

require __DIR__.'/../common/client.php';

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
$live = $doc['live'];

lab_live($job, static function () use ($job, $live): array {
    $out = ['rooms' => null, 'guest' => null, 'login' => null, 'private_own' => null, 'private_jsonp' => null, 'private_other' => null,
        'encrypted' => null, 'bad_socket' => null, 'presence' => null, 'touch' => null, 'touch_requests' => [], 'bodies' => [], 'log' => null];

    $rooms = json_decode((new LabClient($job['base']))->request('GET', '/lab-live/rooms')['body'], true)['rooms'] ?? [];
    $byName = array_column($rooms, null, 'name');
    $alpha = $byName['lab-live-room-alpha'] ?? null;
    $beta = $byName['lab-live-room-beta'] ?? null;
    $out['rooms'] = ['alpha' => $alpha, 'beta' => $beta];
    if ($alpha === null || $beta === null) {
        throw new RuntimeException('The seeded rooms are not listed at /lab-live/rooms.');
    }
    $keep = static function (array $r) use (&$out): array {
        $out['bodies'][] = $r['body'];

        return ['status' => $r['status'], 'body' => $r['body'], 'type' => $r['type'], 'location' => $r['location']];
    };
    $auth = static fn (LabClient $c, string $channel, array $extra = []): array => $keep($c->request('POST', '/broadcasting/auth',
        ['socket_id' => $live['socket_id'], 'channel_name' => $channel] + $extra));

    // A guest, with a valid CSRF cookie, asks for the owner's room.
    $guest = new LabClient($job['base']);
    $guest->request('GET', '/lab-live/csrf');
    $out['guest'] = $auth($guest, 'private-room.'.$alpha['id']);

    // The owner signs in through Fortify, as the login form does.
    $owner = new LabClient($job['base']);
    $out['login'] = $keep($owner->login('/lab-live/csrf', $live['owner_email'], $live['password']));
    $out['private_own'] = $auth($owner, 'private-room.'.$alpha['id']);
    $out['private_jsonp'] = $auth($owner, 'private-room.'.$alpha['id'], ['callback' => 'lab_jsonp_probe']);
    $out['private_other'] = $auth($owner, 'private-room.'.$beta['id']);
    $out['encrypted'] = $auth($owner, 'private-encrypted-room.'.$alpha['id']);
    $out['bad_socket'] = $keep($owner->request('POST', '/broadcasting/auth', ['socket_id' => 'not-a-socket', 'channel_name' => 'private-room.'.$alpha['id']]));
    $out['presence'] = $auth($owner, 'presence-lobby.'.$alpha['id'], ['user_id' => $live['spoofed_user_id']]);

    // The owner changes the room; the host broadcasts the revision to others.
    $before = count(lab_aux_requests($job['aux_log']));
    $out['touch'] = $keep($owner->request('POST', '/lab-live/rooms/'.$alpha['id'].'/touch', ['revision' => $live['revision']], ['X-Socket-ID' => $live['sender_socket']]));
    usleep(200_000);
    $out['touch_requests'] = array_slice(lab_aux_requests($job['aux_log']), $before);
    $out['window'] = ['from' => time() - 600, 'to' => time() + 60];

    // Whatever the host logged while it served all of that.
    $logFile = $job['storage'].'/logs/laravel.log';
    $out['log'] = is_file($logFile) ? substr((string) file_get_contents($logFile), -20000) : '';

    return $out;
});
