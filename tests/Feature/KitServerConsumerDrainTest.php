<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\Judging\Artifacts\KitSiteCollector;
use App\Lab\KitSite\KitCopilotRunner;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\KitSiteRunner;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real callers, PHP/SSR and consumer children. No browser verdict or package credit is fabricated. */
final class KitServerConsumerDrainTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private mixed $previousNodeOptions;

    private mixed $previousFixtureRoot;

    private array $previousEnvironmentStores;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->root = storage_path('framework/testing/kit-consumer-drain-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        $this->previousNodeOptions = getenv('NODE_OPTIONS');
        $this->previousFixtureRoot = getenv('FLABS_TEST_KIT_LOG_ROOT');
        $this->previousEnvironmentStores = [];
        foreach ([
            'NODE_OPTIONS' => '--import=file:///'.ltrim(str_replace('\\', '/', base_path('tests/Fixtures/kit-log-consumer.mjs')), '/'),
            'FLABS_TEST_KIT_LOG_ROOT' => $this->root,
        ] as $name => $value) {
            $this->previousEnvironmentStores[$name] = [
                'env_has' => array_key_exists($name, $_ENV), 'env' => $_ENV[$name] ?? null,
                'server_has' => array_key_exists($name, $_SERVER), 'server' => $_SERVER[$name] ?? null,
            ];
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        config([
            'lab.kit_site.root' => $this->root.'/cache', 'lab.kit_site.channel' => 'fixture-no-browser',
            'lab.kit_site.server_log_max_bytes' => 32768, 'lab.kit_site.server_poll_ms' => 10,
            'lab.kit_site.diagnostics' => ['max_entries' => 2, 'max_text_chars' => 61, 'summary_entries' => 1, 'hydration_timeout_ms' => 333],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['NODE_OPTIONS' => $this->previousNodeOptions, 'FLABS_TEST_KIT_LOG_ROOT' => $this->previousFixtureRoot] as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
            $previous = $this->previousEnvironmentStores[$name];
            if ($previous['env_has']) {
                $_ENV[$name] = $previous['env'];
            } else {
                unset($_ENV[$name]);
            }
            if ($previous['server_has']) {
                $_SERVER[$name] = $previous['server'];
            } else {
                unset($_SERVER[$name]);
            }
        }
        if (! $this->status()->isFailure() && ! $this->status()->isError()) {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        } else {
            fwrite(STDERR, 'Retained native consumer fixture: '.$this->root.PHP_EOL);
        }
        parent::tearDown();
    }

    public function test_the_site_runner_drains_both_servers_while_its_inspector_is_alive(): void
    {
        [$lane, $test] = $this->lane('saas-landing-kit-v1', 'kit-v1');
        $report = (new KitSiteRunner($this->host()))->run($lane, $test);
        File::put($this->root.'/site-report.json', json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        self::assertFalse($report->isClean(), 'The test consumer deliberately refuses a benchmark verdict.');
        self::assertSame([], $report->toArray()['coverage']['used']);
        $this->assertProof($this->root.'/cache/runs/lane-'.$lane.'/inspect-pump-proof.json', true);
    }

    public function test_failure_diagnostics_keep_bounded_observation_fields_and_both_server_metadata(): void
    {
        $directory = $this->root.'/diagnostic';
        File::ensureDirectoryExists($directory);
        $proof = ['server_run' => $directory, 'observed_while_alive' => false, 'seen_before' => 31, 'seen_after' => 31,
            'complete_before_exit' => false, 'ssr_observed_while_alive' => true, 'ssr_seen_before' => 17, 'ssr_seen_after' => 99,
            'ssr_complete_before_exit' => false, 'token' => str_repeat('proof-tail-', 1000), 'unneeded' => 'DO_NOT_PRINT_THIS_FIELD'];
        foreach (['php' => 145, 'ssr' => 299] as $server => $seen) {
            File::put($directory.'/'.$server.'-server.log.meta.json', json_encode(['seen_bytes' => $seen, 'complete' => true,
                'streams' => ['out' => ['seen_bytes' => 50], 'err' => ['seen_bytes' => $seen - 50]], 'write_error' => str_repeat('metadata-tail-', 1000)], JSON_THROW_ON_ERROR));
        }

        $message = $this->failureContext($directory, $proof);
        $context = json_decode(substr($message, strlen('Owned fixture consumer diagnostics: ')), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('proof', $context);
        self::assertStringContainsString('observed_while_alive', $context['proof']);
        self::assertStringContainsString('seen_before', $context['proof']);
        self::assertStringContainsString('ssr_seen_after', $context['proof']);
        self::assertStringNotContainsString('DO_NOT_PRINT_THIS_FIELD', $message);
        foreach (['php' => 145, 'ssr' => 299] as $server => $seen) {
            self::assertStringContainsString('"seen_bytes":'.$seen, $context[$server.'_server_log_metadata']);
            self::assertStringContainsString('"complete":true', $context[$server.'_server_log_metadata']);
            self::assertStringContainsString('[truncated]', $context[$server.'_server_log_metadata']);
            self::assertLessThanOrEqual((int) (getenv('FLABS_TEST_KIT_CONSUMER_DIAGNOSTIC_CHARS') ?: 4000) + 32, strlen($context[$server.'_server_log_metadata']));
        }
        self::assertLessThanOrEqual((int) (getenv('FLABS_TEST_KIT_CONSUMER_DIAGNOSTIC_CHARS') ?: 4000) + 32, strlen($context['proof']));
    }

    public function test_the_copilot_runner_drains_both_servers_while_its_driver_is_alive(): void
    {
        [$lane, $test] = $this->lane('copilot-content-reaction-v1', 'copilot-v1');
        $report = (new KitCopilotRunner($this->host()))->run($lane, $test);
        File::put($this->root.'/copilot-report.json', json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        self::assertFalse($report->isClean());
        self::assertSame([], $report->toArray()['coverage']['used']);
        $this->assertProof($this->root.'/cache/runs/lane-'.$lane.'/copilot-pump-proof.json', false);
    }

    public static function collectorConsumers(): array
    {
        return [['inspect'], ['gates']];
    }

    #[DataProvider('collectorConsumers')]
    public function test_the_collector_drains_both_servers_while_each_consumer_is_alive(string $consumer): void
    {
        $result = (new KitSiteCollector($this->host()))->collect(['pages' => [], 'media' => []], ['acceptance' => []], $this->root.'/collection');
        File::put($this->root.'/collector-report.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        self::assertTrue($result['collection']['served']);
        self::assertContains('FIXTURE_ONLY_LOG_CONSUMER', $result['inspection']['errors'], $this->failureContext($this->root.'/collection'));
        self::assertContains('FIXTURE_ONLY_LOG_CONSUMER', $result['measures']['errors'], $this->failureContext($this->root.'/collection'));
        $this->assertProof($this->root.'/collection/'.$consumer.'-pump-proof.json', $consumer === 'inspect');
    }

    private function assertProof(string $path, bool $inspector): void
    {
        self::assertFileExists($path, is_file($path) ? '' : $this->failureContext(dirname($path)));
        $proof = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        $run = $proof['server_run'];
        $context = $this->failureContext(dirname($path), $proof);
        // Verify actual shutdown before the intended live-collection assertion.
        $ports = [(int) parse_url($proof['origin'], PHP_URL_PORT), (int) File::get($run.'/ssr-port.txt')];
        foreach ($ports as $port) {
            $probe = new Process([(string) config('lab.lanes.node'), '-e',
                'const s=require("node:net").connect({host:"127.0.0.1",port:Number(process.argv[1])});s.on("connect",()=>{s.destroy();process.exit(1)});s.on("error",e=>process.exit(e.code==="ECONNREFUSED"?0:2));s.setTimeout(2000,()=>process.exit(3));', (string) $port],
                base_path(), KitProcessEnv::make($run.'/site.sqlite'), null, 5);
            $probe->run();
            self::assertSame(0, $probe->getExitCode(), $probe->getErrorOutput());
        }
        foreach (['php', 'ssr'] as $server) {
            $meta = json_decode(File::get($run.'/'.$server.'-server.log.meta.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($meta['complete']);
        }
        self::assertSame([], glob($this->root.'/cache/servers/*.json') ?: []);
        self::assertTrue($proof['fixture_application_only']);
        self::assertSame(0, $proof['paid_calls']);
        self::assertTrue($proof['observed_while_alive'], 'The native child timed out waiting for its own server output to reach the log BEFORE it exited. '.$context);
        self::assertFalse($proof['complete_before_exit'], $context);
        self::assertTrue($proof['ssr_observed_while_alive'], 'Both SSR stdout and stderr must reach the log while the native consumer is alive. '.$context);
        self::assertFalse($proof['ssr_complete_before_exit'], $context);
        if ($inspector) {
            self::assertSame(config('lab.kit_site.diagnostics'), $proof['diagnostics'], 'The actual caller must forward the configured Inspector limits.');
        }
    }

    private function failureContext(string $run, ?array $proof = null): string
    {
        $limit = (int) (getenv('FLABS_TEST_KIT_CONSUMER_DIAGNOSTIC_CHARS') ?: 4000);
        self::assertGreaterThan(0, $limit);
        $context = [
            'php' => PHP_VERSION,
            'base' => base_path(),
            'base_realpath' => realpath(base_path()),
            'node' => config('lab.lanes.node'),
            // These two values are set by this test, never owner credentials.
            'fixture_preload' => getenv('NODE_OPTIONS'),
            'fixture_root' => getenv('FLABS_TEST_KIT_LOG_ROOT'),
        ];
        if ($proof !== null) {
            $selected = [];
            foreach (['fixture_application_only', 'observed_while_alive', 'seen_before', 'seen_after', 'complete_before_exit',
                'ssr_observed_while_alive', 'ssr_seen_before', 'ssr_seen_after', 'ssr_complete_before_exit', 'paid_calls', 'origin', 'token'] as $field) {
                if (array_key_exists($field, $proof)) {
                    $value = $proof[$field];
                    $selected[$field] = is_scalar($value) || $value === null ? $value : get_debug_type($value);
                }
            }
            $text = json_encode($selected, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $context['proof'] = mb_strcut($text, 0, $limit, 'UTF-8').(strlen($text) > $limit ? ' [truncated]' : '');
        }
        $serverRun = (new SafePaths($this->root))->contained((string) ($proof['server_run'] ?? $run));
        foreach (['php', 'ssr'] as $server) {
            $file = $serverRun === null ? null : $serverRun.'/'.$server.'-server.log.meta.json';
            if ($file !== null && is_file($file) && ! is_link($file)) {
                $text = @file_get_contents($file, false, null, 0, $limit + 1);
                $context[$server.'_server_log_metadata'] = $text === false ? 'unreadable metadata'
                    : mb_strcut(mb_scrub($text, 'UTF-8'), 0, $limit, 'UTF-8').(strlen($text) > $limit ? ' [truncated]' : '');
            }
        }
        foreach (['inspect.log', 'copilot.log', 'gates.log', 'server-pump-error.json'] as $name) {
            if (is_file($run.'/'.$name)) {
                $text = mb_scrub(File::get($run.'/'.$name), 'UTF-8');
                $half = intdiv($limit, 2);
                $context[$name] = mb_strlen($text, 'UTF-8') <= $limit ? $text
                    : mb_substr($text, 0, $half, 'UTF-8')."\n[fixture diagnostic middle omitted]\n".mb_substr($text, -($limit - $half), null, 'UTF-8');
            }
        }
        foreach (['site-report.json', 'copilot-report.json', 'collector-report.json'] as $name) {
            if (is_file($this->root.'/'.$name)) {
                $context[$name] = mb_substr(mb_scrub(File::get($this->root.'/'.$name), 'UTF-8'), -$limit, null, 'UTF-8');
            }
        }

        return 'Owned fixture consumer diagnostics: '.json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function lane(string $slug, string $reference): array
    {
        $row = (new LabTests)->findBySlug($slug);
        self::assertNotNull($row);
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => $reference]], reviewPolicy: 'checks');

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function host(): KitSiteHost
    {
        $host = $this->root.'/host';
        foreach (['public', 'database', 'bootstrap/ssr', 'vendor/composer', 'vendor/laravel/framework/src/Illuminate/Foundation/resources'] as $directory) {
            File::ensureDirectoryExists($host.'/'.$directory);
        }
        File::put($host.'/composer.json', '{"name":"fixture/log-host"}');
        File::put($host.'/composer.lock', '{"packages":[]}');
        File::put($host.'/vendor/composer/installed.json', '{"packages":[]}');
        File::put($host.'/package.json', '{"type":"module"}');
        File::put($host.'/package-lock.json', '{"lockfileVersion":3,"packages":{}}');
        $database = new \PDO('sqlite:'.$host.'/database/template.sqlite');
        unset($database);
        $php = <<<'PHP'
<?php
$dir = getenv('KIT_SITE_DATA');
file_put_contents(__ROOT__.'/active-run.json', json_encode(['dir' => $dir, 'origin' => getenv('APP_URL')]));
if (str_starts_with($_SERVER['REQUEST_URI'], '/emit?')) {
    $token = $_GET['token'] ?? '';
    if (preg_match('/^[a-z0-9-]+$/D', $token) !== 1) { http_response_code(400); exit; }
    file_put_contents('php://stderr', $token.str_repeat('x', 2048).PHP_EOL);
}
header('Content-Type: application/json');
echo '{}';
PHP;
        File::put($host.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php', str_replace('__ROOT__', var_export(str_replace('\\', '/', $this->root), true), $php));
        $ssr = <<<'JS'
import http from 'node:http';import fs from 'node:fs';
const port=Number(process.env.KIT_SITE_SSR_PORT);
fs.writeFileSync(process.env.KIT_SITE_DATA+'/ssr-port.txt',String(port));
process.stdout.write('FIXTURE_SSR_OUT\n');process.stderr.write('FIXTURE_SSR_ERR\n');
const server=http.createServer((request,response)=>{
  if(request.url.startsWith('/emit?')){
    const token=new URL(request.url,'http://fixture').searchParams.get('token');
    if(!/^[a-z0-9-]+$/.test(token??'')){response.statusCode=400;response.end();return}
    process.stdout.write(token+'-out'+'o'.repeat(2048));process.stderr.write(token+'-err'+'e'.repeat(2048));
  }
  response.end('ok');if(request.url==='/shutdown')setTimeout(()=>server.close(()=>process.exit(0)),10);
});
server.listen(port,'127.0.0.1');
JS;
        File::put($host.'/bootstrap/ssr/ssr.js', $ssr);

        return new class($this->root.'/cache', $host) extends KitSiteHost
        {
            public function __construct(string $root, private readonly string $fixture)
            {
                parent::__construct($root);
            }

            public function ensure(?callable $say = null, bool $refresh = false): array
            {
                return ['dir' => $this->fixture, 'key' => 'fixture-only', 'starter_commit' => str_repeat('a', 40), 'built_at' => 'fixture', 'candidates' => []];
            }
        };
    }
}
