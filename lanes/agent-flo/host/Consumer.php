<?php

declare(strict_types=1);

namespace LabAgentFlo;

use AgentFlo\AgentFlo;
use AgentFlo\Authorization\Authorizer;
use AgentFlo\Authorization\CallbackAuthorizer;
use AgentFlo\FloScope;
use AgentFlo\Laravel\AgentFloServiceProvider;
use AgentFlo\Store\FancyFlowPhpStore;
use AgentFlo\Store\FlowStore;
use AgentFlo\Store\InMemoryStore;
use AgentFlo\Store\RunStore;
use FancyFlow\Laravel\FancyFlowServiceProvider;
use Illuminate\Auth\AuthServiceProvider;
use Illuminate\Bus\BusServiceProvider;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\NullHandler;
use Prism\Harness\PrismHarnessServiceProvider;
use Prism\Prism\PrismManager;
use Prism\Prism\PrismServiceProvider;
use Prism\Prism\Providers\Anthropic\Anthropic;
use RuntimeException;

/** A local application's kernel; no environment loader, web server or fake harness. */
final class Consumer
{
    public static function database(string $root): string
    {
        $real = realpath($root);
        $normal = static fn (string $p): string => PHP_OS_FAMILY === 'Windows'
            ? strtolower(str_replace('\\', '/', $p)) : $p;
        if ($real === false || ! is_dir($real) || is_link($root) || $normal($real) !== $normal(rtrim($root, '/\\'))) {
            throw new RuntimeException('Agent-flo needs an independent runtime directory.');
        }
        $file = $real.'/consumer.sqlite';
        if (! file_exists($file) && file_put_contents($file, '') !== 0) {
            throw new RuntimeException('Cannot create the agent-flo private SQLite file.');
        }
        clearstatcache(true, $file);
        $stat = stat($file);
        if (is_link($file) || ! is_file($file) || $normal((string) realpath($file)) !== $normal($file)
            || $stat === false || ($stat['nlink'] ?? 0) !== 1) {
            throw new RuntimeException('The agent-flo database must be its own physical SQLite file.');
        }

        return $file;
    }

    public static function configuration(string $root, int $steps): array
    {
        if ($steps < 1) {
            throw new RuntimeException('The agent-flo child step limit must be positive.');
        }

        return [
            'app' => ['key' => 'base64:'.base64_encode(str_repeat('f', 32)), 'cipher' => 'AES-256-CBC', 'env' => 'testing', 'debug' => false],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => [
                'driver' => 'sqlite', 'database' => self::database($root), 'prefix' => '', 'foreign_key_constraints' => true]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]]],
            'queue' => ['default' => 'sync', 'connections' => ['sync' => ['driver' => 'sync']]],
            'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'monolog', 'handler' => NullHandler::class]]],
            'auth' => ['defaults' => ['guard' => 'web'], 'guards' => [], 'providers' => []],
            'fancy-flow-mcp' => ['local' => ['enabled' => false], 'store' => ['driver' => 'array']],
            'agent-flo' => ['dangerously_disable_approvals' => false, 'max_steps' => $steps],
            'prism-harness' => ['context' => [], 'agent' => ['provider' => 'agent-flo-script', 'model' => 'lab-scripted',
                'default' => 'assistant', 'modes' => ['assistant' => [
                    'system_prompt' => 'You are the local consumer assistant.', 'tools' => ['ops_agent'], 'skills' => [],
                    'max_steps' => $steps, 'requires_approval' => ['ops_agent'], 'subagents' => []]]]],
        ];
    }

    /** Boot fresh over the same file to test actual persistence, not a cached container. */
    public static function boot(string $host, string $root, string $backend, int $steps, array $vocabulary = [], ?EffectLedger $effects = null): Application
    {
        if (! in_array($backend, ['memory', 'sqlite'], true)) {
            throw new RuntimeException('Unknown agent-flo store fixture.');
        }
        foreach (['config', 'bootstrap/cache', 'storage/framework/cache/data'] as $name) {
            if (! is_dir($root.'/'.$name) && ! mkdir($root.'/'.$name, 0777, true)) {
                throw new RuntimeException('Cannot create the private agent-flo kernel directory.');
            }
        }
        $app = new Application($root);
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $config = new Repository(self::configuration($root, $steps));
        $config->set('agent-flo.vocabulary', $vocabulary);
        $config->set('prism-harness.agent.modes.assistant.subagents', AgentFlo::subagents('ops_agent', $vocabulary, $steps));
        $app->instance('config', $config);
        $app->singleton(Kernel::class, \Illuminate\Foundation\Console\Kernel::class);
        foreach ([FilesystemServiceProvider::class,
            DatabaseServiceProvider::class, CacheServiceProvider::class,
            BusServiceProvider::class, QueueServiceProvider::class,
            AuthServiceProvider::class, PrismServiceProvider::class,
            PrismHarnessServiceProvider::class, FancyFlowServiceProvider::class,
            AgentFloServiceProvider::class] as $provider) {
            $app->register($provider);
        }
        Model::unguard();
        self::migrate($app, $host);
        $app->instance(Authorizer::class, new CallbackAuthorizer(static fn (FloScope $scope, string $ability): bool => $ability !== 'approve'
            || in_array([$scope->actor, $scope->tenantKey()], [['ada', 'acme'], ['bob', 'globex']], true)));
        $store = $backend === 'memory' ? new InMemoryStore : FancyFlowPhpStore::scopedBy(
            static function (Builder $query, FloScope $scope, string $what): void {
                $what === 'flows'
                    ? $query->where(static fn ($q) => $q->whereNull('tenant')->orWhere('tenant', $scope->tenantKey()))
                    : $query->where('tenant', $scope->tenantKey());
            },
            static fn (Model $flow, FloScope $scope) => $flow->setAttribute('tenant', $scope->tenantKey()),
        );
        $effects ??= new EffectLedger;
        $effects->attach($app);
        $app->instance(EffectLedger::class, $effects);
        $app->instance(FlowStore::class, new MeasuredFlowStore($store, $effects));
        $app->instance(RunStore::class, $store);
        $app->make(PrismManager::class)->extend('agent-flo-script',
            static fn () => new Anthropic('test-only-agent-flo', '2023-06-01', ScriptedTransport::URL));
        $app->boot();

        return $app;
    }

    private static function migrate(Application $app, string $host): void
    {
        if (! Schema::hasTable('consumer_migrations')) {
            Schema::create('consumer_migrations', static fn (Blueprint $table) => $table->string('name')->primary());
        }
        foreach (['prism-harness', 'fancy-flow-php', 'agent-flo'] as $package) {
            $files = glob($host.'/vendor/particle-academy/'.$package.'/database/migrations/*.php') ?: [];
            sort($files);
            if ($files === []) {
                throw new RuntimeException('Missing agent-flo consumer migrations: '.$package.'.');
            }
            foreach ($files as $file) {
                $name = $package.'/'.basename($file);
                if (! $app['db']->table('consumer_migrations')->where('name', $name)->exists()) {
                    $app['db']->transaction(static function () use ($app, $file, $name): void {
                        (require $file)->up();
                        $app['db']->table('consumer_migrations')->insert(['name' => $name]);
                    });
                }
            }
        }
        if (! Schema::hasTable('participants')) {
            Schema::create('participants', static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->timestamps();
            });
        }
        foreach (['fancy_flow_workflows', 'fancy_flow_workflow_runs'] as $table) {
            if (! Schema::hasColumn($table, 'tenant')) {
                Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->string('tenant')->nullable());
            }
        }
    }
}
