<?php

declare(strict_types=1);
use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Advisor\AdvisorSecrets;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\RunStepped;
use Psr\Http\Message\RequestInterface;

/** Included only by the lab router/seed, never copied into the showcase routes. */
$host = (string) getenv('ADVISOR_LAB_HOST');
$runDir = (string) getenv('ADVISOR_LAB_RUN_DIR');
$mode = (string) getenv('ADVISOR_LAB_MODE');
require_once dirname(__DIR__, 2).'/app/Lab/Advisor/AdvisorSecrets.php';
require_once dirname(__DIR__, 2).'/app/Lab/Advisor/AdvisorProvenance.php';
$credential = (string) getenv('ANTHROPIC_API_KEY');
if (! is_file($host.'/artisan') || ! is_dir($runDir) || ! in_array($mode, ['offline', 'paid'], true)) {
    throw new RuntimeException('Missing isolated advisor host context.');
}
require $host.'/vendor/autoload.php';
AdvisorProvenance::installed($host);
$app = require $host.'/bootstrap/app.php';
if (preg_match('/^[A-Za-z]:/', $runDir, $drive) === 1) {
    $app->addAbsoluteCachePathPrefix($drive[0]);
}
$app->instance('request', Request::capture());
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDriverName() !== 'sqlite'
    || realpath((string) config('database.connections.sqlite.database')) !== realpath($runDir.'/host.sqlite')) {
    throw new RuntimeException('Advisor host refuses a server/shared database.');
}
config(['inertia.ssr.enabled' => false, 'cache.default' => 'file', 'queue.default' => 'sync']);
if (config('advisor.model') !== 'claude-sonnet-5-5' || config('advisor.limits.turn_budget_usd') !== 0.5
    || config('advisor.limits.steps_per_turn') !== 8 || config('advisor.limits.messages_per_user_per_day') !== 30
    || config('advisor.limits.turns_per_chat') !== 20 || config('advisor.title.enabled', false) !== false) {
    throw new RuntimeException('Showcase advisor limits/model drifted from this approved test contract.');
}
if ($mode === 'offline') {
    foreach ((array) config('prism.providers', []) as $name => $_) {
        config(["prism.providers.{$name}.api_key" => '']);
    }
    Http::preventStrayRequests();
}
$phase = is_file($runDir.'/phase.json') ? json_decode((string) file_get_contents($runDir.'/phase.json'), true, flags: JSON_THROW_ON_ERROR) : ['id' => 'setup'];
$case = $phase['id'];
if ($case === 'monthly_before') {
    config(['advisor.limits.monthly_budget_usd' => 0.001]);
} elseif ($case === 'monthly_mid') {
    config(['advisor.limits.monthly_budget_usd' => (float) ($phase['monthly_budget_usd'] ?? 0)]);
}

// The stream event supplies the actual tool results, not an expected list.
Event::listen(RunStepped::class, function ($event) use ($runDir, $case, $credential): void {
    $step = $event->step->toArray();
    file_put_contents($runDir.'/steps.jsonl', json_encode(AdvisorSecrets::data(['case' => $case, 'step' => $step], $credential), JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
});

Http::globalRequestMiddleware(function (RequestInterface $request) use ($runDir, $case, $credential) {
    $body = json_decode((string) $request->getBody(), true);
    if (($body['model'] ?? null) === 'claude-sonnet-5-5') {
        file_put_contents($runDir.'/requests.jsonl', json_encode(AdvisorSecrets::data(['case' => $case, 'model' => $body['model'], 'messages' => $body['messages'] ?? []], $credential), JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    }

    return $request;
});

if ($mode === 'offline' || in_array($case, ['guard', 'prose'], true)) {
    require __DIR__.'/scripted-provider.php';
}
require __DIR__.'/broker-observer.php';
$app->instance(AdvisorBrokerObserver::class, new AdvisorBrokerObserver($runDir, $case, $mode === 'paid' && ! in_array($case, ['guard', 'prose'], true)));
config(['prism-harness.cost_observer' => AdvisorBrokerObserver::class]);

return $app;
