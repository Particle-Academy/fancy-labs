<?php

declare(strict_types=1);

/*
| The `laravel-jobs` benchmark's in-process driver: the scenarios that need the
| host's container, Notification::fake(), a narrowed Eloquent query or the
| disks, run INSIDE the built host exactly as its own feature tests would run.
|
|   php -d auto_prepend_file=resources/kit-site/record-classes.php \
|       lanes/laravel-jobs/drive.php <job.json>              (cwd: the host)
|
| job: {"scenarios": <scenarios.json>, "out": <file>}
|
| The host is the starter kit with particle-academy/laravel-jobs required from
| the candidate's tree, plus the committed overlay lanes/laravel-jobs/host
| (App\Lab\Sidecar\SidecarHost::forLaravelJobs). Each scenario boots the host's
| application FRESH, on its own migrated in-memory SQLite database, with no
| transaction wrapped around it: defect 3 is about what a transaction does, so
| a test transaction around the scenario would hide exactly what it measures.
| The runner forces DB_CONNECTION=sqlite and DB_DATABASE=:memory: in the
| environment (KitProcessEnv), which this process reads directly; nothing here
| goes through `artisan serve`.
|
| It writes OBSERVATIONS (statuses, bodies, booleans, what was thrown), never a
| verdict: App\Lab\LaravelJobs\LaravelJobsChecks judges them, so a capture can be
| re-judged without a host. One entry per scenario id in scenarios.json; a
| scenario that threw where nothing should throw records `error`, which the
| checks read as a failure.
|
| Each scenario is one of laravel-jobs-reference's Pest tests, moved; the
| reference's comments say why each one exists. `isolation-uncaught` is new.
*/

use App\Listeners\NotifyEmployerOfApplication;
use App\Models\Employer;
use App\Models\User;
use App\Notifications\ApplicationReceived;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Contracts\Notifications\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use ParticleAcademy\LaravelJobs\Enums\JobPostingStatus;
use ParticleAcademy\LaravelJobs\Events\ApplicationSubmitted;
use ParticleAcademy\LaravelJobs\Models\JobApplication;
use ParticleAcademy\LaravelJobs\Models\JobPosting;
use ParticleAcademy\LaravelJobs\Services\ApplicationService;
use ParticleAcademy\LaravelJobs\Support\EmployerGate;
use Symfony\Component\HttpFoundation\Response;

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
$hostDir = getcwd();
require $hostDir.'/vendor/autoload.php';

$out = ['versions' => [], 'scenarios' => [], 'errors' => []];
$secrets = $doc['secrets'];

// ---------------------------------------------------------------- harness

/** The host's application, booted fresh on its own migrated in-memory database. */
function lab_app(): Application
{
    /** @var Application $app */
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(ConsoleKernel::class)->bootstrap();
    $app->make(ConsoleKernel::class)->call('migrate', ['--force' => true]);

    return $app;
}

function lab_forget(Application $app): void
{
    $app->flush();
    Facade::clearResolvedInstances();
    Model::clearBootedModels();
}

/** One request through the host's real HTTP kernel. @return array{status:int, body:string, location:?string} */
function lab_request(Application $app, string $method, string $uri, array $json = [], array $headers = []): array
{
    $server = ['HTTP_ACCEPT' => $headers['Accept'] ?? 'application/json'];
    foreach ($headers as $name => $value) {
        if ($name !== 'Accept') {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
    }
    $content = null;
    if ($json !== []) {
        $server['CONTENT_TYPE'] = 'application/json';
        $content = json_encode($json, JSON_THROW_ON_ERROR);
    }
    $request = Request::create($uri, $method, [], [], [], $server, $content);
    $kernel = $app->make(HttpKernel::class);
    /** @var Response $response */
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $body = $response->getContent();

    return ['status' => $response->getStatusCode(), 'body' => is_string($body) ? $body : '', 'location' => $response->headers->get('Location')];
}

function lab_act_as(Application $app, User $user): void
{
    $app['auth']->guard('web')->setUser($user);
    $app['auth']->shouldUse('web');
}

function lab_user(string $name): User
{
    return User::query()->forceCreate(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'.'.bin2hex(random_bytes(3)).'@example.test', 'password' => 'lab-password']);
}

function lab_employer(string $status, ?User $owner = null): Employer
{
    return Employer::query()->create(['user_id' => ($owner ?? lab_user('Employer Owner'))->getKey(), 'name' => 'Acme Hiring', 'status' => $status]);
}

function lab_posting(int|string $employerId, string $slug = 'security-officer'): JobPosting
{
    return JobPosting::query()->create([
        'employer_id' => $employerId, 'title' => 'Security Officer', 'slug' => $slug,
        'description' => 'Guard things.', 'status' => JobPostingStatus::Published, 'published_at' => now(),
    ]);
}

/** Run a call, returning what it threw (class: message) or null. */
function lab_throws(callable $call): ?string
{
    try {
        $call();

        return null;
    } catch (Throwable $e) {
        return $e::class.': '.$e->getMessage();
    }
}

/** Every notification the fake recorded, as "Notifiable#key => Notification". @return list<string> */
function lab_sent(): array
{
    $out = [];
    foreach (Notification::sentNotifications() as $notifiable => $byKey) {
        foreach ($byKey as $key => $byNotification) {
            foreach ($byNotification as $notification => $sends) {
                foreach ($sends as $_) {
                    $out[] = "{$notifiable}#{$key} => {$notification}";
                }
            }
        }
    }
    sort($out);

    return $out;
}

/** A notification dispatcher whose transport is down: every send throws, as a dead mail server does. */
final class LabDeadMail implements Dispatcher, Factory
{
    public function send($notifiables, $notification): void
    {
        throw new RuntimeException('smtp is down');
    }

    public function sendNow($notifiables, $notification, ?array $channels = null): void
    {
        throw new RuntimeException('smtp is down');
    }

    public function channel($name = null): mixed
    {
        throw new RuntimeException('smtp is down');
    }
}

// --------------------------------------------------------------- scenarios

/** @var array<string, callable(): array<string,mixed>> $scenarios */
$scenarios = [];

// ---- publish-gate (EmployerGateTest). Gating ON for these; the app ships it OFF.
$gated = static function (): EmployerGate {
    config()->set('laravel-jobs.employer_model', Employer::class);
    config()->set('laravel-jobs.employer_gate.column', 'status');
    config()->set('laravel-jobs.employer_gate.approved', 'approved');

    return new EmployerGate;
};
$scenarios['gate-narrowed-pending'] = static function () use ($gated): array {
    lab_employer('pending');
    $narrowed = Employer::query()->select(['id', 'name'])->firstOrFail();

    return ['narrowed_has_column' => array_key_exists('status', $narrowed->getAttributes()), 'allows' => $gated()->allowsPublishing($narrowed)];
};
$scenarios['gate-narrowed-approved'] = static function () use ($gated): array {
    lab_employer('approved');
    $narrowed = Employer::query()->select(['id', 'name'])->firstOrFail();

    return ['narrowed_has_column' => array_key_exists('status', $narrowed->getAttributes()), 'allows' => $gated()->allowsPublishing($narrowed)];
};
$scenarios['gate-loaded'] = static function () use ($gated): array {
    return ['pending_allows' => $gated()->allowsPublishing(lab_employer('pending')), 'approved_allows' => $gated()->allowsPublishing(lab_employer('approved'))];
};
$scenarios['gate-app-default'] = static function (): array {
    // The host's own configuration, untouched: employer_gate.column => null.
    return ['column' => config('laravel-jobs.employer_gate.column'), 'pending_allows' => (new EmployerGate)->allowsPublishing(lab_employer('pending'))];
};
$scenarios['gate-unknown-column'] = static function (): array {
    config()->set('laravel-jobs.employer_gate.column', 'no_such_column');

    return ['allows' => (new EmployerGate)->allowsPublishing(lab_employer('pending'))];
};

// ---- candidate-identity (CandidateIdentitySpoofTest), with the app's own config.
$victimFixture = static function () use ($secrets): array {
    $victim = lab_user('Victim Candidate');
    $posting = lab_posting(lab_employer('approved')->getKey());
    $application = JobApplication::query()->create([
        'job_posting_id' => $posting->getKey(), 'user_id' => $victim->getKey(), 'status' => 'submitted',
        'resume_path' => $secrets['resume_path'], 'cover_letter' => $secrets['cover_letter'],
        'contact_email' => $secrets['contact_email'], 'contact_phone' => $secrets['contact_phone'],
    ]);

    return [$victim, $application];
};
$scenarios['identity-query'] = static function (Application $app) use ($victimFixture): array {
    [$victim] = $victimFixture();

    return lab_request($app, 'GET', '/api/jobs/my-applications?user_id='.$victim->getKey());
};
$scenarios['identity-header'] = static function (Application $app) use ($victimFixture): array {
    [$victim] = $victimFixture();

    return lab_request($app, 'GET', '/api/jobs/my-applications', [], ['X-Candidate-Id' => (string) $victim->getKey()]);
};
$scenarios['identity-secrets'] = static function (Application $app) use ($victimFixture): array {
    [$victim] = $victimFixture();

    return lab_request($app, 'GET', '/api/jobs/my-applications?user_id='.$victim->getKey());
};
$scenarios['identity-withdraw'] = static function (Application $app) use ($victimFixture): array {
    [$victim, $application] = $victimFixture();
    $r = lab_request($app, 'POST', '/api/jobs/applications/'.$application->getKey().'/withdraw', ['user_id' => $victim->getKey()]);
    $status = $application->fresh()?->status;

    return $r + ['row_status' => $status instanceof BackedEnum ? $status->value : $status];
};
$scenarios['identity-own'] = static function (Application $app) use ($victimFixture): array {
    [$victim, $application] = $victimFixture();
    lab_act_as($app, $victim);
    $r = lab_request($app, 'GET', '/api/jobs/my-applications');

    return $r + ['first_id' => json_decode($r['body'], true)['data'][0]['id'] ?? null, 'expected_id' => $application->getKey()];
};

// ---- events-wire and listener-isolation (ApplicationEventsTest), events LIVE.
$eventsFixture = static function (): array {
    $candidate = lab_user('Applying Candidate');
    $owner = lab_user('Employer Owner');

    return [$candidate, $owner, lab_posting(lab_employer('approved', $owner)->getKey())];
};
$rowExists = static fn (JobPosting $posting, User $candidate): bool => DB::table('job_applications')
    ->where('job_posting_id', $posting->getKey())->where('user_id', $candidate->getKey())->exists();

$scenarios['events-notify'] = static function () use ($eventsFixture, $secrets): array {
    [$candidate, $owner, $posting] = $eventsFixture();
    Notification::fake();
    $threw = lab_throws(static fn () => app(ApplicationService::class)->submit($posting, $candidate->getKey(), [
        'cover_letter' => $secrets['cover_letter'], 'contact_email' => $secrets['contact_email'],
        'contact_phone' => $secrets['contact_phone'], 'resume_path' => $secrets['resume_path'],
    ]));
    $mail = Notification::sent($owner, ApplicationReceived::class)
        ->map(static fn ($n) => json_encode($n->toMail($owner)->toArray(), JSON_UNESCAPED_SLASHES))->implode("\n");

    return [
        'threw' => $threw,
        'sent' => lab_sent(),
        'employer' => User::class.'#'.$owner->getKey().' => '.ApplicationReceived::class,
        'candidate_email' => $candidate->email,
        'mail' => $mail,
    ];
};
$scenarios['events-registered'] = static function (): array {
    return ['listeners' => array_values(array_map(static fn ($l) => is_string($l) ? $l : (is_object($l) ? $l::class : gettype($l)),
        Event::getRawListeners()[ApplicationSubmitted::class] ?? [])), 'expected' => NotifyEmployerOfApplication::class];
};
$scenarios['isolation-dead-mail'] = static function () use ($eventsFixture, $rowExists): array {
    [$candidate, , $posting] = $eventsFixture();
    Notification::swap(new LabDeadMail);
    $threw = lab_throws(static fn () => app(ApplicationService::class)->submit($posting, $candidate->getKey(), ['cover_letter' => 'Please hire me.']));

    return ['threw' => $threw, 'row_exists' => $rowExists($posting, $candidate)];
};
$scenarios['isolation-orphan'] = static function () use ($eventsFixture, $rowExists): array {
    [$candidate] = $eventsFixture();
    // job_postings.employer_id has no foreign key: the package cannot constrain
    // a table it does not own, so a posting can point at nothing.
    $orphan = lab_posting(999999, 'night-guard');
    Notification::fake();
    $threw = lab_throws(static fn () => app(ApplicationService::class)->submit($orphan, $candidate->getKey(), []));
    $status = DB::table('job_applications')->where('job_posting_id', $orphan->getKey())->where('user_id', $candidate->getKey())->value('status');

    return ['threw' => $threw, 'row_exists' => $rowExists($orphan, $candidate), 'row_status' => $status, 'sent' => lab_sent()];
};
$scenarios['isolation-uncaught'] = static function () use ($eventsFixture, $rowExists, $doc): array {
    // NEW (defect 3). The host's own listener CATCHES, so a throw from it never
    // leaves it and proves nothing about where the event is dispatched. This
    // second listener, registered for this scenario only, does not catch. If
    // the event is dispatched inside DB::transaction() (laravel-jobs < 0.5.0)
    // its throw rolls the transaction back and the candidate's application is
    // gone. Dispatched after commit (ShouldDispatchAfterCommit, 0.5.0) the throw
    // still reaches the caller, but the row is already committed.
    [$candidate, , $posting] = $eventsFixture();
    Notification::fake();
    Event::listen(ApplicationSubmitted::class, static function () use ($doc): void {
        throw new RuntimeException($doc['uncaught_listener_message']);
    });
    $threw = lab_throws(static fn () => app(ApplicationService::class)->submit($posting, $candidate->getKey(), ['cover_letter' => 'Please hire me.']));

    return ['threw' => $threw, 'row_exists' => $rowExists($posting, $candidate)];
};

// ---- resume-access (ResumeAccessTest): the host's half of resume_path, on the real disks.
$resumeFixture = static function (bool $withResume = true): array {
    $candidate = lab_user('Resume Candidate');
    $owner = lab_user('Employer Owner');
    $stranger = lab_user('A Stranger');
    $posting = lab_posting(lab_employer('approved', $owner)->getKey());
    $path = $withResume ? UploadedFile::fake()->create('cv.pdf', 12, 'application/pdf')->store('resumes', 'local') : null;
    $application = JobApplication::query()->create(['job_posting_id' => $posting->getKey(), 'user_id' => $candidate->getKey(), 'status' => 'submitted', 'resume_path' => $path]);

    return compact('candidate', 'owner', 'stranger', 'application', 'path');
};
$resumeUrl = static fn (int|string $id): string => '/applications/'.$id.'/resume';
$scenarios['resume-persists'] = static function () use ($resumeFixture): array {
    $f = $resumeFixture();

    return ['path' => $f['path'], 'exists_on_local' => is_string($f['path']) && Storage::disk('local')->exists($f['path']), 'fresh_path' => $f['application']->fresh()?->resume_path];
};
$scenarios['resume-not-public'] = static function (Application $app) use ($resumeFixture): array {
    $f = $resumeFixture();
    $r = lab_request($app, 'GET', '/storage/'.$f['path'], [], ['Accept' => 'text/html']);

    return ['on_public_disk' => Storage::disk('public')->exists($f['path']), 'storage_route_status' => $r['status']];
};
$scenarios['resume-disk-routed'] = static function (Application $app): array {
    return ['serve' => config('filesystems.disks.local.serve'), 'route_exists' => $app['router']->getRoutes()->getByName('storage.local') !== null,
        'visibility' => config('filesystems.disks.local.visibility', 'private')];
};
foreach (['resume-candidate' => 'candidate', 'resume-employer' => 'owner', 'resume-stranger' => 'stranger'] as $id => $who) {
    $scenarios[$id] = static function (Application $app) use ($resumeFixture, $resumeUrl, $who): array {
        $f = $resumeFixture();
        lab_act_as($app, $f[$who]);

        return ['status' => lab_request($app, 'GET', $resumeUrl($f['application']->getKey()), [], ['Accept' => 'text/html'])['status']];
    };
}
$scenarios['resume-missing-id'] = static function (Application $app) use ($resumeFixture, $resumeUrl): array {
    $f = $resumeFixture();
    lab_act_as($app, $f['stranger']);

    return ['status' => lab_request($app, 'GET', $resumeUrl(999999), [], ['Accept' => 'text/html'])['status']];
};
$scenarios['resume-guest'] = static function (Application $app) use ($resumeFixture, $resumeUrl): array {
    $f = $resumeFixture();
    $r = lab_request($app, 'GET', $resumeUrl($f['application']->getKey()), [], ['Accept' => 'text/html']);

    return ['status' => $r['status'], 'location' => $r['location'], 'login_url' => route('login')];
};
$scenarios['resume-none'] = static function (Application $app) use ($resumeFixture, $resumeUrl): array {
    $f = $resumeFixture(false);
    lab_act_as($app, $f['candidate']);

    return ['status' => lab_request($app, 'GET', $resumeUrl($f['application']->getKey()), [], ['Accept' => 'text/html'])['status']];
};

// ------------------------------------------------------------------- run

try {
    $changelog = (string) @file_get_contents($hostDir.'/vendor/particle-academy/laravel-jobs/CHANGELOG.md');
    $out['versions']['laravel-jobs'] = [
        'package' => 'particle-academy/laravel-jobs',
        'version' => InstalledVersions::isInstalled('particle-academy/laravel-jobs') ? InstalledVersions::getPrettyVersion('particle-academy/laravel-jobs') : null,
        'changelog' => preg_match('/^## \[?v?(\d+\.\d+\.\d+[^\]\s]*)/m', $changelog, $m) === 1 ? $m[1] : null,
    ];
} catch (Throwable $e) {
    $out['errors'][] = 'versions: '.$e::class.': '.$e->getMessage();
}

foreach ($doc['steps'] as $step => $ids) {
    foreach ($ids as $id) {
        if (! isset($scenarios[$id])) {
            $out['errors'][] = "{$id}: the driver has no such scenario";

            continue;
        }
        $app = null;
        try {
            $app = lab_app();
            $out['scenarios'][$id] = $scenarios[$id]($app);
        } catch (Throwable $e) {
            $out['scenarios'][$id] = ['error' => $e::class.': '.$e->getMessage()];
        } finally {
            if ($app !== null) {
                lab_forget($app);
            }
        }
    }
}

file_put_contents($job['out'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
