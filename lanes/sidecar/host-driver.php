<?php

/*
 * The `sidecar-auth` benchmark's Laravel side: runs INSIDE the sidecar host (a
 * Laravel app built from the starter kit, App\Lab\Sidecar\SidecarHost) and
 * calls the sidecar with the host's own HTTP client and
 * particle-academy/fancy-service-token, as the package's README tells a
 * consumer to.
 *
 *   php -d auto_prepend_file=<record-classes.php> host-driver.php <job.json> <result.json>
 *
 * Run with the host as the working directory. The signing configuration is the
 * package's own environment (FANCY_SERVICE_TOKEN_*); the previous key, used
 * only for the rotation scenarios, is LAB_FST_PREVIOUS_KID / _SECRET. None of
 * them is in the job file, and nothing this writes into the result carries a
 * token or a secret: every token it sent or minted goes to LAB_TOKENS_SCRATCH,
 * OUTSIDE the run directory, so the runner can search the run's artifacts for
 * them and then delete it.
 *
 * Scenarios, in order (each sends exactly one request, tagged ?scenario=):
 *
 *   rotation-previous-in-window   signed with the PREVIOUS key, before its accept_until
 *   valid                         an incoming request with X-Request-Id calls the sidecar
 *   unsafe-request-id             the incoming request id is unsafe: a UUID goes instead
 *   missing                       no token
 *   tampered                      a real token with its exp pushed out, signature kept
 *   wrong-audience                signed correctly, for another sidecar
 *   expired                       signed two minutes ago (a stale, queued call)
 *   replayed                      the token the `valid` call sent, sent again
 *   rotation-current              signed with the current key
 *   (wait until accept_until has passed)
 *   rotation-previous-held-after-window   a previous-key token minted in the window, sent after it
 *   rotation-previous-fresh-after-window  a previous-key token minted after the window
 *   rotation-current-after-window         the current key still works
 */

declare(strict_types=1);

use FancyServiceToken\Facades\ServiceToken;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

[$self, $jobFile, $resultFile] = $argv + [null, null, null];
$job = json_decode((string) file_get_contents((string) $jobFile), true, flags: JSON_THROW_ON_ERROR);
$result = ['scenarios' => [], 'errors' => []];
$sent = [];

$write = static function () use (&$result, &$sent, $resultFile): void {
    file_put_contents((string) $resultFile, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $scratch = getenv('LAB_TOKENS_SCRATCH');
    if (is_string($scratch) && $scratch !== '') {
        file_put_contents($scratch, json_encode(array_values(array_unique($sent))));
    }
};

try {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $result['laravel'] = $app->version();

    $url = (string) $job['sidecar_url'];
    $audience = (string) $job['audience'];
    $header = ServiceToken::header();
    $pages = array_map(static fn (int $i): string => str_repeat(chr(97 + $i % 26), 300), range(0, (int) ($job['pages'] ?? 200) - 1));
    $body = static fn (string $scenario): array => ['document' => 'invoice-'.$scenario, 'pages' => $pages];

    $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $unb64 = static fn (string $s): string => (string) base64_decode(strtr($s, '-_', '+/'), true);
    $fields = static fn (string $token): array => explode("\n", $unb64(explode('.', $token)[1] ?? ''));

    $record = static function (string $scenario, ClientResponse|Throwable $response, array $extra = []) use (&$result, &$sent, $header, $fields): ?string {
        $row = ['name' => $scenario, 'sent_at' => time()] + $extra;
        if ($response instanceof Throwable) {
            $row['error'] = $response::class.': '.mb_substr($response->getMessage(), 0, 300);
            $result['scenarios'][] = $row;

            return null;
        }
        $token = $response->transferStats?->getRequest()->getHeaderLine($header);
        if (is_string($token) && $token !== '') {
            $sent[] = $token;
            $f = $fields($token);
            $row['token'] = ['kid' => $f[0] ?? null, 'iat' => isset($f[3]) ? (int) $f[3] : null, 'exp' => isset($f[4]) ? (int) $f[4] : null, 'rid' => $f[5] ?? null];
        } else {
            $row['token'] = null;
        }
        $row['request_bytes'] = strlen((string) $response->transferStats?->getRequest()->getBody());
        $row['response'] = [
            'status' => $response->status(),
            'json' => $response->json(),
            'www_authenticate' => $response->header('WWW-Authenticate') ?: null,
            'cache_control' => $response->header('Cache-Control') ?: null,
        ];
        $result['scenarios'][] = $row;

        return $token ?: null;
    };

    $send = static function (string $scenario, callable $make) use ($record, $url, $body): ?string {
        try {
            return $record($scenario, $make()->timeout(15)->post($url.'?scenario='.$scenario, $body($scenario)));
        } catch (Throwable $e) {
            return $record($scenario, $e);
        }
    };

    // The app's own code path: an incoming request, whose controller calls the
    // sidecar. Registered after boot, outside every middleware group.
    $captured = [];
    $app['router']->post('/lab/sidecar/{scenario}', static function (string $scenario) use ($send, $audience, &$captured) {
        $captured[$scenario] = $send($scenario, static fn () => Http::withServiceToken($audience));

        return response()->json(['done' => $scenario]);
    });
    $ingress = static function (string $scenario, string $requestId) use ($kernel, &$result): void {
        $request = Request::create('/lab/sidecar/'.$scenario, 'POST', server: ['HTTP_X_REQUEST_ID' => $requestId]);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $result['ingress'][$scenario] = ['status' => $response->getStatusCode(), 'request_id' => $requestId];
    };

    $current = ['id' => (string) config('fancy-service-token.key.id'), 'secret' => (string) config('fancy-service-token.key.secret')];
    $previous = ['id' => (string) getenv('LAB_FST_PREVIOUS_KID'), 'secret' => (string) getenv('LAB_FST_PREVIOUS_SECRET')];
    $signWith = static function (array $key): void {
        config(['fancy-service-token.key.id' => $key['id'], 'fancy-service-token.key.secret' => $key['secret']]);
    };
    $prefix = (string) $job['request_id_prefix'];

    // Rotation, before the switch: this app still signs with the previous key.
    $signWith($previous);
    $send('rotation-previous-in-window', static fn () => Http::withServiceToken($audience, $prefix.'-rot-prev'));
    $held = ServiceToken::sign($audience, $prefix.'-rot-held');
    $sent[] = $held;
    $signWith($current);

    $ingress('valid', $prefix.'-valid');
    $ingress('unsafe-request-id', 'not a safe id; <script>');

    $send('missing', static fn () => Http::withHeaders([]));

    $real = ServiceToken::sign($audience, $prefix.'-tampered');
    $sent[] = $real;
    [$p, $payload, $signature] = explode('.', $real);
    $f = $fields($real);
    $f[4] = (string) ((int) $f[4] + 30);
    $tampered = $p.'.'.$b64(implode("\n", $f)).'.'.$signature;
    $sent[] = $tampered;
    $send('tampered', static fn () => Http::withHeaders([$header => $tampered]));

    $send('wrong-audience', static fn () => Http::withServiceToken((string) $job['other_audience'], $prefix.'-other'));

    $stale = ServiceToken::signer()->sign($audience, $prefix.'-expired', now: time() - 120);
    $sent[] = $stale;
    $send('expired', static fn () => Http::withHeaders([$header => $stale]));

    $again = $captured['valid'] ?? null;
    if ($again === null) {
        $result['errors'][] = 'the valid call sent no token to replay';
    } else {
        $send('replayed', static fn () => Http::withHeaders([$header => $again]));
    }

    $send('rotation-current', static fn () => Http::withServiceToken($audience, $prefix.'-rot-cur'));

    // Past the previous key's grace window (accept_until is inclusive).
    $until = (int) $job['accept_until'];
    while (time() <= $until) {
        usleep(250_000);
    }
    $result['window_closed_at'] = time();

    $send('rotation-previous-held-after-window', static fn () => Http::withHeaders([$header => $held]));
    $signWith($previous);
    $send('rotation-previous-fresh-after-window', static fn () => Http::withServiceToken($audience, $prefix.'-rot-late'));
    $signWith($current);
    $send('rotation-current-after-window', static fn () => Http::withServiceToken($audience, $prefix.'-rot-cur-late'));
} catch (Throwable $e) {
    // The message is kept so the lane can be debugged; the run's leak scan
    // searches this file like every other artifact.
    $result['errors'][] = $e::class.': '.mb_substr($e->getMessage(), 0, 400).' at '.basename($e->getFile()).':'.$e->getLine();
} finally {
    $write();
}
