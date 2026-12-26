<?php

declare(strict_types=1);

$app = require __DIR__.'/host-bootstrap.php';
$runDir = (string) getenv('ADVISOR_LAB_RUN_DIR');
$token = (string) getenv('ADVISOR_LAB_TOKEN');
if ($token === '' || ! hash_equals($token, (string) ($_SERVER['HTTP_X_ADVISOR_LAB'] ?? ''))) {
    http_response_code(403);
    exit;
}

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Advisor\AdvisorSecrets;
use App\Models\AdvisorChat;
use App\Models\AdvisorMessage;
use App\Models\AdvisorSpend;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\PrismHarness;

Route::middleware('web')->group(function (): void {
    Route::get('/__advisor_lab/session', fn () => response()->json(['csrf' => csrf_token()]));
    Route::post('/__advisor_lab/login/{id}', function (int $id) {
        abort_unless(in_array($id, [1, 2], true), 404);
        Auth::loginUsingId($id);
        request()->session()->regenerate();

        return response()->json(['csrf' => csrf_token()]);
    });
    Route::post('/__advisor_lab/prepare/{kind}', function (string $kind) {
        $user = request()->user();
        abort_if($user === null, 401);
        $chat = AdvisorChat::query()->create(['user_id' => $user->id]);
        $count = match ($kind) {
            'daily' => 30, 'chat' => 20, default => 0
        };
        // The lifetime chat boundary must not consume today's per-user allowance.
        $created = $kind === 'chat' ? now()->subDay() : now();
        for ($i = 0; $i < $count; $i++) {
            AdvisorMessage::query()->forceCreate(['user_id' => $user->id, 'advisor_chat_id' => $chat->id,
                'created_at' => $created]);
        }

        return response()->json(['thread' => $chat->thread_id]);
    });
    Route::get('/__advisor_lab/evidence/{thread}', function (string $thread) {
        $chat = AdvisorChat::ownedThread($thread, request()->user()?->getKey());
        abort_if($chat === null, 404);
        $session = app(PrismHarness::class)->forAgent('advisor')->session(request()->user(), 'advisor-'.$thread);
        $history = array_map(fn ($m) => $m->toArray(), iterator_to_array($session->thread()->messages(), false));
        $runIds = $session->thread()->storedMessages()->whereNotNull('run_id')->pluck('run_id')->all();
        $archived = ThreadMessage::query()->whereIn('run_id', $runIds)
            ->where('thread_id', '!=', $session->thread()->getKey())->get()
            ->map(fn ($row) => $row->toPrismMessage()->toArray())->all();
        $poll = app(FancyChat\FancyChat::class)->poll($thread, 0, 0);
        $snapshot = app(FancyChat\FancyChat::class)->snapshot($thread);

        return response()->json(['history' => $history, 'archived' => $archived, 'poll' => $poll, 'snapshot' => $snapshot,
            'spend' => AdvisorSpend::query()->where('provider', '!=', 'fixture')->get()->toArray()]);
    });
});

$request = Request::capture();
$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

// Observe only code the real HTTP request already loaded, after termination.
// Package-link requests can exercise MLM after the model-call request ended.
$receipt = ['schema' => 'flabs.advisor-late.v1', 'phase' => 'http-kernel-terminated',
    'request' => ['method' => $request->getMethod(), 'path' => $request->getPathInfo(), 'status' => $response->getStatusCode()],
    'proof' => [], 'deferred' => []];
try {
    $receipt = array_replace($receipt, AdvisorProvenance::afterHttp((string) getenv('ADVISOR_LAB_HOST')));
} catch (Throwable $error) {
    $receipt['error'] = AdvisorSecrets::text($error->getMessage(), (string) getenv('ANTHROPIC_API_KEY'));
}
if ($receipt['proof'] !== [] || $receipt['deferred'] !== [] || isset($receipt['error'])) {
    $line = json_encode($receipt, JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($runDir.'/candidate-provenance-shutdown.jsonl', $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
        throw new RuntimeException('Cannot retain advisor HTTP shutdown provenance.');
    }
}
