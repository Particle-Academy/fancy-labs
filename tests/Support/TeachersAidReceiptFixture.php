<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\LaravelHost\TeachersAidCandidate;
use App\Lab\LaravelHost\TeachersAidExecution;
use App\Lab\LaravelHost\TeachersAidUsage;
use Illuminate\Support\Facades\File;

/** Synthetic unit receipts: hand-written contract answers, never native execution evidence. */
final class TeachersAidReceiptFixture
{
    private static function plan(string $title, string $ref): array
    {
        return ['operations' => [['action' => 'create', 'entity' => 'course', 'attributes' => ['title' => $title], 'ref' => $ref]],
            'summary' => ['create course' => 1], 'count' => 1];
    }

    private static function observation(string $scenario, array $plan, array $rows): array
    {
        return ['status' => 200, 'body' => ['scenario' => $scenario, 'turn_id' => 1,
            'turn' => ['reply' => 'Ready for review.', 'completed' => true, 'finish_reason' => 'stop', 'steps' => 2, 'hit_step_limit' => false, 'plan' => $plan],
            'driver_calls' => 2, 'tool_calls' => [['name' => 'propose_course', 'arguments' => $plan['operations'][0]['attributes'] + ['ref' => $plan['operations'][0]['ref']], 'result' => 'Proposed: create course']],
            'before_calls' => [['plan' => ['operations' => [], 'summary' => [], 'count' => 0], 'rows' => $rows, 'business_writes' => 0], ['plan' => $plan, 'rows' => $rows, 'business_writes' => 0]],
            'after_tools' => [['plan' => $plan, 'rows' => $rows, 'business_writes' => 0]],
            'business_before' => $rows, 'business_after' => $rows, 'business_writes' => 0, 'case_before' => 0, 'case_after' => 1]];
    }

    public static function good(): array
    {
        $rows = [['id' => 1, 'title' => 'Normal reviewed course', 'is_published' => false]];
        $normal = self::observation('normal', self::plan('Normal reviewed course', 'normal-course'), []);
        $pending = self::plan('Pending course', 'pending-course');
        $unfinished = [];
        $cases = ['normal' => 1, 'refused' => 1, 'legacy' => 1];
        foreach (['refusal' => 'refusal', 'content-filter' => 'content-filter', 'length' => 'length', 'pause' => 'pause', 'error' => 'error', 'other' => 'other', 'unknown' => 'unknown', 'empty' => '', 'future' => 'future-ending'] as $id => $reason) {
            $capture = self::observation('bad-'.$id, $pending, $rows);
            $capture['body']['turn']['reply'] = 'This turn is unfinished: the provider did not complete its response.';
            $capture['body']['turn']['completed'] = false;
            $capture['body']['turn']['finish_reason'] = $reason;
            $capture['body']['turn_id'] = null;
            $capture['body']['case_after'] = 0;
            $unfinished[$id] = $capture;
            $cases['bad-'.$id] = 0;
        }
        $refused = self::observation('refused', $pending, $rows);
        $refused['body']['driver_calls'] = 3;
        $refused['body']['turn']['steps'] = 3;
        $refused['body']['tool_calls'][] = ['name' => 'propose_create', 'arguments' => ['entity' => 'outside', 'attributes' => ['title' => 'Must be refused']], 'result' => 'Refused: unknown entity outside'];
        $refused['body']['before_calls'][] = $refused['body']['before_calls'][1];
        $refused['body']['after_tools'][] = $refused['body']['after_tools'][0];
        $saved = ['reply' => 'An answer saved before finish metadata.', 'plan' => ['operations' => [], 'summary' => [], 'count' => 0], 'steps' => 1, 'hit_step_limit' => false];

        return ['fixture_visible' => true, 'host_boots' => ['status' => 200, 'health_page' => true], 'driver_exits' => ['live' => 0, 'inproc' => 0],
            'inproc' => ['versions' => ['teachers-aid' => ['installed' => true, 'changelog' => '0.3.0']]],
            'live' => ['normal' => $normal, 'no_review' => ['status' => 403, 'body' => ['rows' => [], 'business_writes' => 0]],
                'apply' => ['status' => 201, 'body' => ['refs' => ['normal-course' => 1], 'rows' => $rows, 'business_writes' => 1, 'state' => 'applied']],
                'unfinished' => $unfinished, 'refused' => $refused,
                'legacy' => ['status' => 200, 'body' => ['saved' => $saved, 'wire' => $saved, 'completed' => true, 'display' => 'ordinary', 'business_writes' => 0]]],
            'sqlite' => ['courses' => $rows, 'cases' => $cases, 'normal_state' => 'applied'],
            'execution' => ['kinds' => ['apply', 'legacy', 'respond', 'tool'], 'per_kind' => ['apply' => 1, 'legacy' => 1, 'respond' => 11, 'tool' => 12], 'records' => 25]];
    }

    public static function packed(array $value): array
    {
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = self::packed($child);
            }
        }
        if (array_key_exists('status', $value) && is_array($value['body'] ?? null)) {
            $value['body'] = json_encode($value['body'], JSON_THROW_ON_ERROR);
        }

        return $value;
    }

    public static function make(string $root, int $lane = 1): array
    {
        $path = $root.'/candidates/composer/teachers-aid-'.str_repeat('a', 12);
        File::ensureDirectoryExists($path);
        self::put($path.'/composer.json', ['name' => 'particle-academy/teachers-aid']);
        foreach (['Agent/TeachersAid', 'Agent/TurnResult', 'Agent/CourseAuthoringTools', 'Chat/ToolDefinition', 'Plan/PlanApplier'] as $name) {
            File::ensureDirectoryExists(dirname($path.'/src/'.$name.'.php'));
            File::put($path.'/src/'.$name.'.php', '<?php /* Synthetic method witness bytes; not native execution. */');
        }
        $entry = ['repo' => 'teachers-aid', 'kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/teachers-aid',
            'path' => $path, 'version' => '0.3.0', 'commit' => str_repeat('a', 40)];
        $entry['artifact'] = (new FixtureCandidateHistory($root.'/candidates'))->snapshot($entry);
        config(['lab.laravel_host.root' => $root, 'lab.certify.candidates' => $root.'/registry.json', 'lab.kit_site.root' => $root]);
        self::put($root.'/registry.json', ['teachers-aid' => $entry]);
        $selected = TeachersAidCandidate::selected();
        $host = $root.'/host';
        File::copyDirectory(base_path('lanes/laravel-host/teachers-aid/host'), $host);
        File::copyDirectory($path, $host.'/vendor/particle-academy/teachers-aid');
        File::ensureDirectoryExists($host.'/vendor/composer');
        $record = ['name' => 'particle-academy/teachers-aid', 'version' => 'dev-lab-candidate',
            'autoload' => ['psr-4' => ['ParticleAcademy\\TeachersAid\\' => 'src/']],
            'dist' => ['type' => 'path', 'url' => $path, 'reference' => 'fixture-path-reference']];
        self::put($host.'/composer.lock', ['packages' => [$record]]);
        self::put($host.'/vendor/composer/installed.json', ['packages' => [$record]]);
        self::put($host.'/lab-candidates.json', ['teachers-aid' => ['name' => $selected['name'], 'kind' => 'composer',
            'commit' => $selected['commit'], 'tree_sha256' => $selected['tree_sha256'], 'path' => $selected['path']]]);
        $directory = $root.'/runs/lane-'.$lane;
        File::ensureDirectoryExists($directory);
        File::put($directory.'/classes.log', "ParticleAcademy\\TeachersAid\\Agent\\TeachersAid\n");
        $job = TeachersAidUsage::prepare($host, $directory);
        $result = self::good();
        foreach (['normal', 'refused', 'apply', 'legacy'] as $scenario) {
            self::observe($result['live'][$scenario]['body'], $scenario, $host, $job['nonce']);
        }
        foreach ($result['live']['unfinished'] as $id => &$observation) {
            self::observe($observation['body'], 'bad-'.$id, $host, $job['nonce']);
        }
        unset($observation);
        $result = self::packed($result);
        $result['job_sha256'] = hash_file('sha256', $directory.'/teachers-job.json');
        $result['execution'] = TeachersAidExecution::verify($result['live'], $host, $selected, $job['nonce'], $job['trace_records']);
        self::save($directory, $result);

        return ['summary' => ['run_dir' => $directory, 'lane_id' => $lane, 'project_dir' => $host],
            'result' => $result, 'selected' => $selected, 'job' => $job];
    }

    /** Reseal a deliberately changed fixture so later guards, rather than checksum guards, are exercised. */
    public static function save(string $directory, array $result): void
    {
        self::put($directory.'/laravel-host-result.json', $result);
        self::put($directory.'/teachers-exit.json', ['driver_exits' => $result['driver_exits'],
            'job_sha256' => hash_file('sha256', $directory.'/teachers-job.json'),
            'result_sha256' => hash_file('sha256', $directory.'/laravel-host-result.json')]);
    }

    private static function observe(array &$body, string $scenario, string $host, string $nonce): void
    {
        $events = [];
        foreach ($body['tool_calls'] ?? [] as $tool) {
            $owner = $host.'/vendor/particle-academy/teachers-aid/src/Agent/CourseAuthoringTools.php';
            $events[] = self::witness('tool', 'Chat\ToolDefinition', 'run', 'Chat/ToolDefinition', $tool['result'], count($events), $scenario, $host, $nonce)
                + ['name' => $tool['name'], 'arguments' => $tool['arguments'], 'owner' => 'ParticleAcademy\TeachersAid\Agent\CourseAuthoringTools',
                    'owner_file' => $owner, 'owner_sha256' => hash_file('sha256', $owner)];
        }
        [$kind, $class, $method, $file, $value] = match ($scenario) {
            'apply' => ['apply', 'Plan\PlanApplier', 'apply', 'Plan/PlanApplier', $body['refs']],
            'legacy' => ['legacy', 'Agent\TurnResult', 'toArray', 'Agent/TurnResult', $body['wire']],
            default => ['respond', 'Agent\TeachersAid', 'respondTo', 'Agent/TeachersAid', $body['turn']],
        };
        $events[] = self::witness($kind, $class, $method, $file, $value, count($events), $scenario, $host, $nonce);
        $body['execution'] = $events;
    }

    private static function witness(string $kind, string $class, string $method, string $relative, mixed $value, int $index, string $scenario, string $host, string $nonce): array
    {
        $file = $host.'/vendor/particle-academy/teachers-aid/src/'.$relative.'.php';

        return ['kind' => $kind, 'class' => 'ParticleAcademy\\TeachersAid\\'.$class, 'method' => $method, 'file' => $file,
            'sha256' => hash_file('sha256', $file), 'returned' => $value, 'index' => $index, 'scenario' => $scenario, 'nonce_sha256' => hash('sha256', $nonce)];
    }

    public static function put(string $file, array $value): void
    {
        File::put($file, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
