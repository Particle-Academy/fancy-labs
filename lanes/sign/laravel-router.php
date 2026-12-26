<?php

/*
 * The `sign` benchmark's Laravel host, served by PHP's built-in server: the
 * host's own public/index.php path through the kernel, plus the application
 * half that particle-academy/fancy-sign leaves to its consumer. Run with the
 * host (App\Lab\Sign\SignHost: the starter kit + the fancy-sign and fine-print
 * candidates) as the working directory:
 *
 *   php -d auto_prepend_file=<record-classes.php> -S 127.0.0.1:<port> laravel-router.php
 *
 * The package's own routes are untouched (`/fancy-sign/*`, the default
 * `sender_middleware` of web + auth, so CSRF and sign-in apply to the sender
 * exactly as in a consumer's app). What a consumer supplies, and this file
 * supplies:
 *
 *   - a SenderPolicy naming the sender's organisation (`org-lab`), and an
 *     OrgAdminPolicy naming its admin, the package's two extension points;
 *   - the seal key (FANCY_SIGN_SEAL_KEY) and the signer page URL
 *     (FANCY_SIGN_SIGNER_URL), from the driver;
 *   - the mail: the package sends through Laravel's own mailer (the `array`
 *     transport here), and every message is appended to SIGN_MAIL as one JSON
 *     line, the lab's stand-in for the signer's inbox.
 *
 * Lab routes:
 *
 *   GET /lab/health    the app booted
 *   GET /lab/session   sign the sender in (the org admin)
 *   GET /lab/me        who is signed in
 *
 * Every request is appended to SIGN_EVENTS as one JSON line.
 */

declare(strict_types=1);

use App\Models\User;
use FancySign\Events\EnvelopeEventRecorded;
use FancySign\Laravel\OrgAdminPolicy;
use FancySign\Laravel\SenderPolicy;
use FancySign\Listener\SignListener;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

require getcwd().'/vendor/autoload.php';

const LAB_SENDER = 'sam@example.test';

final class LabSenderPolicy implements SenderPolicy
{
    public function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return $id === null ? null : 'user:'.$id;
    }

    public function orgId(Request $request): ?string
    {
        return $request->user() === null ? null : 'org-lab';
    }

    public function allows(Request $request, array $envelope): bool
    {
        return $request->user() !== null && ($envelope['org_id'] ?? null) === 'org-lab';
    }
}

final class LabOrgAdmins implements OrgAdminPolicy
{
    public function isAdmin(Request $request, string $orgId): bool
    {
        return $orgId === 'org-lab' && $request->user()?->email === LAB_SENDER;
    }
}

$app = require getcwd().'/bootstrap/app.php';

$app->booted(static function () use ($app): void {
    $app->instance(SenderPolicy::class, new LabSenderPolicy);
    $app->instance(OrgAdminPolicy::class, new LabOrgAdmins);

    // The host hook (fancy-sign 0.2.0): a SignListener appending every
    // delivered event to SIGN_HOOK, so the checks can hold it to the chain.
    $hook = getenv('SIGN_HOOK');
    if (interface_exists(SignListener::class) && is_string($hook) && $hook !== '') {
        $app->instance(SignListener::class, new class($hook) implements SignListener
        {
            public function __construct(private readonly string $file) {}

            public function recorded(EnvelopeEventRecorded $event): void
            {
                file_put_contents($this->file, json_encode($event->toArray() + ['dedupe_key' => $event->dedupeKey()], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
            }
        });
    }

    $mail = getenv('SIGN_MAIL');
    Event::listen(MessageSending::class, static function (MessageSending $e) use ($mail): void {
        if (! is_string($mail) || $mail === '') {
            return;
        }
        file_put_contents($mail, json_encode([
            'at' => (int) (microtime(true) * 1000),
            'to' => array_map(static fn ($a) => $a->getAddress(), $e->message->getTo()),
            'subject' => $e->message->getSubject(),
            'text' => $e->message->getTextBody(),
        ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
    });

    Route::middleware('web')->group(static function (): void {
        Route::get('/lab/health', static fn () => response()->json(['ok' => true]));
        Route::get('/lab/session', static function () {
            $user = User::query()->firstOrCreate(['email' => LAB_SENDER], ['name' => 'Sam Sender', 'password' => bin2hex(random_bytes(16))]);
            Auth::login($user);
            request()->session()->regenerate();

            return response()->json(['user' => ['email' => $user->email]]);
        });
        Route::get('/lab/me', static fn () => response()->json(['user' => Auth::user() === null ? null : ['email' => Auth::user()->email]]));
    });
});

$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

$events = getenv('SIGN_EVENTS');
if (is_string($events) && $events !== '') {
    $body = json_decode((string) $response->getContent(), true);
    // The kit-wide error envelope: a 422 carries the fancy-sign code as its one item.
    $code = null;
    if (is_array($body) && is_string($body['error'] ?? null)) {
        $code = $body['error'] === 'validation_failed' ? ($body['errors'][0]['error'] ?? null) : $body['error'];
    }
    file_put_contents($events, json_encode([
        'at' => (int) (microtime(true) * 1000),
        'type' => 'request',
        'method' => $request->getMethod(),
        'path' => '/'.ltrim($request->path(), '/'),
        'status' => $response->getStatusCode(),
        'code' => $code,
        'request_id' => $response->headers->get('x-request-id'),
        'error' => $response->getStatusCode() >= 500 && is_array($body) ? mb_substr((string) ($body['message'] ?? ''), 0, 300) : null,
    ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
}
