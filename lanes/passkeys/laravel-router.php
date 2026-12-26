<?php

/*
 * The `passkeys` benchmark's Laravel host, served by PHP's built-in server:
 * the host's own public/index.php, plus the application half that
 * particle-academy/fancy-passkeys leaves to its consumer. Run with the host
 * (App\Lab\Passkeys hosts: the starter kit + the fancy-passkeys candidate) as
 * the working directory:
 *
 *   php -d auto_prepend_file=<record-classes.php> -S 127.0.0.1:<port> laravel-router.php
 *
 * The relying party is the package's own configuration (PASSKEYS_RP_ID,
 * PASSKEYS_ORIGINS), set per phase by the driver. AUTH_MODEL names the user
 * model below, which is the host's own User with the package's HasPasskeys
 * trait (README step 3), declared here so the host's files stay untouched.
 *
 * The package's four routes are its own (`/passkeys/*`, the `web` group, CSRF
 * on, the `auth` middleware on enrolment). The routes added here:
 *
 *   GET  /lab/session               sign the account holder in (an enrolment needs a signed-in user)
 *   GET  /lab/logout                sign out
 *   GET  /lab/me                    who is signed in
 *   GET  /lab/health                the app booted
 *   GET  /lab/passkeys              the signed-in user's passkeys (PasskeySummary[])
 *   POST /lab/passkeys/{id}/revoke  delete one of them
 *
 * Every request is appended to PK_EVENTS as one JSON line.
 */

declare(strict_types=1);

use App\Models\User;
use FancyPasskeys\Laravel\Concerns\HasPasskeys;
use FancyPasskeys\Laravel\Facades\Passkeys;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

require getcwd().'/vendor/autoload.php';

final class LabPasskeyUser extends User
{
    use HasPasskeys;

    protected $table = 'users';

    /** The host's own column: Eloquent would otherwise derive it from this class's name. */
    public function getForeignKey(): string
    {
        return 'user_id';
    }
}

$app = require getcwd().'/bootstrap/app.php';

$app->booted(static function (): void {
    // The benchmark signs in many times a minute from one address; Fortify's
    // `login` limiter (5 a minute) would answer 429. PASSKEYS_RATE_LIMITER
    // names this one instead: a host choosing its own limiter, as the
    // package's config allows.
    RateLimiter::for('lab-passkeys', static fn () => Limit::perMinute(1000));

    Route::middleware('web')->group(static function (): void {
        Route::get('/lab/health', static fn () => response()->json(['ok' => true]));
        Route::get('/lab/session', static function () {
            $user = LabPasskeyUser::query()->firstOrCreate(['email' => 'ada@example.test'], ['name' => 'Ada', 'password' => bin2hex(random_bytes(16))]);
            Auth::login($user);
            request()->session()->regenerate();

            return response()->json(['user' => ['email' => $user->email]]);
        });
        Route::get('/lab/logout', static function () {
            Auth::logout();
            request()->session()->invalidate();
            request()->session()->regenerateToken();

            return response()->json(['user' => null]);
        });
        Route::get('/lab/me', static fn () => response()->json(['user' => Auth::user() === null ? null : ['email' => Auth::user()->email]]));

        Route::middleware('auth')->group(static function (): void {
            Route::get('/lab/passkeys', static function () {
                /** @var LabPasskeyUser $user */
                $user = Auth::user();

                return response()->json(['passkeys' => Passkeys::listPasskeys($user->passkeyUserHandle())])->header('Cache-Control', 'no-store');
            });
            Route::post('/lab/passkeys/{id}/revoke', static function (string $id) {
                /** @var LabPasskeyUser $user */
                $user = Auth::user();
                $deleted = $user->passkeys()->where('credential_id', $id)->delete();

                return $deleted === 0
                    ? response()->json(['error' => ['code' => 'not_found']], 404)
                    : response()->json(['revoked' => $id]);
            });
        });
    });
});

$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

$events = getenv('PK_EVENTS');
if (is_string($events) && $events !== '') {
    $body = json_decode((string) $response->getContent(), true);
    file_put_contents($events, json_encode([
        'at' => (int) (microtime(true) * 1000),
        'backend' => 'laravel',
        'type' => 'request',
        'method' => $request->getMethod(),
        'path' => '/'.ltrim($request->path(), '/'),
        'status' => $response->getStatusCode(),
        'code' => is_array($body) && is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null,
        // A 5xx keeps the exception's first line, for the IP-literal scenario.
        'error' => $response->getStatusCode() >= 500 && is_array($body) ? mb_substr((string) ($body['message'] ?? ''), 0, 300) : null,
    ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
}
