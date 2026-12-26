<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LabModelCallAudit;

final class LabModelsUseHarnessTest extends TestCase
{
    /**
     * A lexical architectural guard for ordinary construction/access paths.
     * Deliberate indirection such as call_user_func('prism') or concatenated
     * class names is outside its scope; this is not dynamic taint analysis.
     */
    public function test_runtime_model_authority_has_no_harness_bypass(): void
    {
        self::assertSame([], LabModelCallAudit::workspace(dirname(__DIR__, 2)));
    }

    public function test_advisor_transport_allows_only_its_exact_file_and_single_key(): void
    {
        $path = 'app/Lab/Advisor/AdvisorProviderEnvironment.php';
        $php = '<?php $key = config("prism.providers.anthropic.api_key");';
        self::assertSame([], LabModelCallAudit::sources([$path => $php], []));
        self::assertNotEmpty(LabModelCallAudit::sources(['app/Other.php' => $php], []));
        self::assertNotEmpty(LabModelCallAudit::sources([$path => $php.$php], []));
        foreach ([
            'config("prism.providers.anthropic.url");',
            'config("prism.providers.openai.api_key");',
            'new \\Prism\\Prism\\Prism;',
            'file_get_contents("https://api.anthropic.com/v1/messages");',
            'env("ANTHROPIC_API_KEY");',
        ] as $forbidden) {
            self::assertNotEmpty(LabModelCallAudit::sources([$path => '<?php '.$forbidden], ['api.anthropic.com'], ['ANTHROPIC_API_KEY']));
        }
    }

    #[DataProvider('bypassFixtures')]
    public function test_each_sdk_and_http_bypass_is_detected(string $php): void
    {
        $hosts = LabModelCallAudit::providerHosts(dirname(__DIR__, 2).'/config/prism.php');
        self::assertNotEmpty(LabModelCallAudit::source('<?php '.$php, $hosts, ['ANTHROPIC_URL', 'ANTHROPIC_API_KEY']));
    }

    public static function bypassFixtures(): array
    {
        return [
            'facade' => ['use Prism\\Prism\\Facades\\Prism; Prism::text();'],
            'facade alias' => ['use Prism\\Prism\\Facades\\Prism as Model; Model::text();'],
            'factory' => ['new \\Prism\\Prism\\Prism;'],
            'factory namespace alias' => ['use Prism\\Prism as SDK; (new SDK\\Prism)->text();'],
            'grouped factory import' => ['use Prism\\Prism\\{Prism as Factory}; new Factory;'],
            'manager' => ['use Prism\\Prism\\PrismManager; app(PrismManager::class)->resolve("anthropic");'],
            'text pending' => ['new \\Prism\\Prism\\Text\\PendingRequest;'],
            'structured pending' => ['new \\Prism\\Prism\\Structured\\PendingRequest;'],
            'embedding pending' => ['new \\Prism\\Prism\\Embeddings\\PendingRequest;'],
            'images pending' => ['new \\Prism\\Prism\\Images\\PendingRequest;'],
            'audio pending' => ['new \\Prism\\Prism\\Audio\\PendingRequest;'],
            'moderation pending' => ['new \\Prism\\Prism\\Moderation\\PendingRequest;'],
            'fim pending' => ['new \\Prism\\Prism\\Fim\\PendingRequest;'],
            'batch pending' => ['new \\Prism\\Prism\\Batch\\PendingRequest;'],
            'files pending' => ['new \\Prism\\Prism\\Files\\PendingRequest;'],
            'future pending namespace alias' => ['use Prism\\Prism as SDK; new SDK\\FutureKind\\PendingRequest;'],
            'images pending class string' => ['$request = "Prism\\\\Prism\\\\Images\\\\PendingRequest"; new $request;'],
            'pending class string' => ['app("Prism\\\\Prism\\\\Text\\\\PendingRequest");'],
            'provider' => ['use Prism\\Prism\\Providers\\Anthropic\\Anthropic; new Anthropic("key");'],
            'provider namespace alias' => ['use Prism\\Prism as SDK; new SDK\\Providers\\OpenAI\\OpenAI("key");'],
            'helper' => ['prism()->text();'],
            'qualified helper' => ['\\prism()->structured();'],
            'namespaced helper fallback' => ['namespace App; prism()->text();'],
            'helper alias' => ['use function prism as model; model()->text();'],
            'prism container' => ['app("prism")->text();'],
            'manager container' => ['resolve("prism-manager")->resolve("anthropic");'],
            'container variable' => ['$binding = "prism"; app()->make($binding)->text();'],
            'application instance binding' => ['$this->app->make("prism")->text();'],
            'global application alias binding' => ['\\App::make("prism")->text();'],
            'application alias binding' => ['App::make("prism")->text();'],
            'container contract binding' => ['use Illuminate\\Contracts\\Container\\Container; function send(Container $container) { $container->get("prism")->text(); }'],
            'container manager contract binding' => ['use Psr\\Container\\ContainerInterface; function send(ContainerInterface $container) { $container->get("prism-manager"); }'],
            'binding passed as value' => ['$container->get($binding = "prism");'],
            'http' => ['use Illuminate\\Support\\Facades\\Http; Http::post("https://api.anthropic.com/v1/messages");'],
            'http alias' => ['use Illuminate\\Support\\Facades\\Http as Client; Client::post("https://api.openai.com/v1/responses");'],
            'http variable' => ['use Illuminate\\Support\\Facades\\Http; $url = "https://api.groq.com/openai/v1"; Http::post($url);'],
            'http interpolated path' => ['use Illuminate\\Support\\Facades\\Http; Http::post("https://api.openai.com/v1/{$endpoint}");'],
            'http bare host' => ['use Illuminate\\Support\\Facades\\Http; Http::post("https://"."api.openai.com"."/v1/responses");'],
            'http provider config' => ['use Illuminate\\Support\\Facades\\Http; Http::post(config("prism.providers.anthropic.url"));'],
            'guzzle provider origin' => ['$client = new \\GuzzleHttp\\Client; $client->post("https://api.anthropic.com/v1/messages");'],
            'injected http factory origin' => ['function send(\\Illuminate\\Http\\Client\\Factory $client) { $client->post("https://api.openai.com/v1/responses"); }'],
            'native provider origin' => ['file_get_contents("https://api.anthropic.com/v1/messages");'],
            'provider origin variable without facade' => ['$url = "https://api.openai.com/v1/responses"; $client->post($url);'],
            'http provider environment' => ['use Illuminate\\Support\\Facades\\Http; Http::post(env("ANTHROPIC_URL"));'],
            'native provider environment' => ['file_get_contents(env("ANTHROPIC_URL"));'],
            'provider key environment' => ['$key = env("ANTHROPIC_API_KEY");'],
            'provider configuration array access' => ['$url = config("prism.providers.anthropic")["url"];'],
            'provider configuration key' => ['$key = config("prism.providers.openai.api_key");'],
            'provider configuration variable' => ['$path = "prism.providers.anthropic.url"; $url = config($path);'],
            'container class' => ['use Illuminate\\Container\\Container; Container::getInstance()->make("prism");'],
            'grouped facade' => ['use Prism\\Prism\\Facades\\{Prism as Models, Tool}; Models::text();'],
            'trait alias must not shadow namespace import' => ['use Prism\\Prism as SDK; class Example { use A { method as SDK; } } new SDK\\Prism;'],
        ];
    }

    #[DataProvider('scopeFixtures')]
    public function test_every_runtime_scope_is_guarded(string $path): void
    {
        self::assertNotEmpty(LabModelCallAudit::sources([$path => '<?php \\Prism\\Prism\\Facades\\Prism::text();'], []));
    }

    public static function scopeFixtures(): array
    {
        return array_map(static fn (string $path): array => [$path], ['app/Example.php', 'routes/web.php', 'database/seeders/Example.php', 'bootstrap/app.php', 'config/example.php', 'config/nested/example.php', 'config/prism.php']);
    }

    public function test_configuration_code_cannot_make_provider_calls_or_read_provider_configuration(): void
    {
        foreach ([
            'return ["reply" => file_get_contents("https://api.anthropic.com/v1/messages")];',
            'return ["key" => config("prism.providers.anthropic.api_key")];',
            'return ["reply" => Http::post(env("ANTHROPIC_URL"))];',
        ] as $php) {
            self::assertNotEmpty(LabModelCallAudit::sources(['config/example.php' => '<?php '.$php], ['api.anthropic.com'], ['ANTHROPIC_URL']));
        }
    }

    public function test_provider_defaults_cannot_be_redeclared_in_arbitrary_configuration(): void
    {
        $php = '<?php return ["providers" => ["anthropic" => ["url" => env("ANTHROPIC_URL", "https://api.anthropic.com/v1")]]];';
        self::assertNotEmpty(LabModelCallAudit::sources(['config/arbitrary.php' => $php], ['api.anthropic.com'], ['ANTHROPIC_URL']));
    }

    public function test_canonical_provider_configuration_can_declare_its_defaults(): void
    {
        $php = '<?php return ["providers" => ["anthropic" => ["url" => env("ANTHROPIC_URL", "https://api.anthropic.com/v1"), "api_key" => env("ANTHROPIC_API_KEY")]]];';
        self::assertSame([], LabModelCallAudit::sources(['config/prism.php' => $php], ['api.anthropic.com'], ['ANTHROPIC_URL', 'ANTHROPIC_API_KEY']));
    }

    public function test_services_style_configuration_indirection_cannot_hide_provider_authority(): void
    {
        $sources = [
            'config/judge.php' => '<?php return ["url" => "https://api.anthropic.com/v1", "key" => env("ANTHROPIC_API_KEY")];',
            'app/Judge.php' => '<?php use Illuminate\\Support\\Facades\\Http; Http::withToken(config("judge.key"))->post(config("judge.url"));',
        ];
        $failures = implode("\n", LabModelCallAudit::sources($sources, ['api.anthropic.com'], ['ANTHROPIC_API_KEY']));
        self::assertStringContainsString('config/judge.php:1:HTTP provider origin', $failures);
        self::assertStringContainsString('config/judge.php:1:provider environment', $failures);
    }

    public function test_every_configured_provider_origin_is_guarded_without_a_handwritten_host_list(): void
    {
        $hosts = LabModelCallAudit::providerHosts(dirname(__DIR__, 2).'/config/prism.php');
        self::assertNotEmpty($hosts);
        foreach ($hosts as $host) {
            self::assertNotEmpty(LabModelCallAudit::source('<?php \\Illuminate\\Support\\Facades\\Http::post("https://'.$host.'/call");', $hosts), $host);
        }
    }

    public function test_dtos_tools_metadata_and_prompt_examples_are_not_model_calls(): void
    {
        $php = <<<'PHP'
        <?php
        use Prism\Harness\AgentRuntime;
        use Prism\Prism\Facades\Tool;
        use Prism\Prism\ValueObjects\Usage;
        use Prism\Prism as SDK;
        use Illuminate\Support\Facades\Http;
        // prism()->text(); new \Prism\Prism\Prism;
        $example = 'prism()->text()';
        $metadata = ['prism' => ['name' => 'particle-academy/prism']];
        $thing->prism();
        $usage = new SDK\ValueObjects\Usage(1, 1);
        Http::post('http://localhost:4139/mcp/flow');
        PHP;
        self::assertSame([], LabModelCallAudit::source($php, ['localhost:11434']));
    }
}
