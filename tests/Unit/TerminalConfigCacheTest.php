<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Terminal\TerminalPackages;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Env;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/** No Laravel boot, database, dotenv file or process environment access. */
final class TerminalConfigCacheTest extends TestCase
{
    private Container $originalContainer;

    private mixed $originalEnvironment;

    private string $scratch;

    private int $databaseAttempts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalContainer = Container::getInstance();
        $this->originalEnvironment = (new ReflectionProperty(Env::class, 'repository'))->getValue();
        $this->scratch = sys_get_temp_dir().'/flabs-terminal-config-'.bin2hex(random_bytes(6));
        mkdir($this->scratch);
        $container = new class($this->scratch) extends Container
        {
            public function __construct(private readonly string $directory) {}

            public function storagePath(string $path = ''): string
            {
                return $this->directory.'/storage'.($path === '' ? '' : '/'.$path);
            }
        };
        $container->bind('db', function (): never {
            $this->databaseAttempts++;
            throw new RuntimeException('A pure config-cache test must never use a database.');
        });
        Container::setInstance($container);
        $this->environment([]);
    }

    protected function tearDown(): void
    {
        $this->assertSame(0, $this->databaseAttempts);
        (new ReflectionProperty(Env::class, 'repository'))->setValue(null, $this->originalEnvironment);
        Container::setInstance($this->originalContainer);
        $this->assertTrue(str_starts_with(realpath($this->scratch), realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR));
        foreach (scandir($this->scratch) as $name) {
            if ($name !== '.' && $name !== '..') {
                unlink($this->scratch.'/'.$name);
            }
        }
        rmdir($this->scratch);
        parent::tearDown();
    }

    public function test_nondefault_settings_survive_a_config_cache_after_the_environment_is_empty(): void
    {
        $overrides = ['root' => $this->scratch.'/consumer', 'timeout_ms' => 23456, 'poll_ms' => 47,
            'max_bytes' => 34567, 'max_resize_probes' => 3, 'max_command_bytes' => 177, 'max_requests' => 14,
            'max_coverage_files' => 9, 'max_coverage_bytes' => 234567, 'max_functions' => 1234, 'max_startup_files' => 12,
            'max_packed_files' => 23, 'max_packed_bytes' => 543210, 'build_timeout_seconds' => 37,
            'capture_timeout_seconds' => 41.5, 'max_receipt_bytes' => 123456,
            'parser_sizes' => [16, 32, 64], 'parser_rounds' => 3, 'parser_calibration_us' => 1234,
            'parser_max_iterations' => 16, 'parser_warmup_calls' => 2, 'parser_safety_cpu_us' => 123456,
            'parser_timeout_ms' => 4321, 'parser_growth_max' => 2.125];
        $this->environment($overrides);
        $captured = $this->terminalConfiguration();
        file_put_contents($this->scratch.'/config.php', '<?php return '.var_export($captured, true).';');
        $this->environment([]);
        Container::getInstance()->instance('config', new Repository(['lab' => ['terminal' => require $this->scratch.'/config.php']]));
        $this->assertNull(env('FLABS_TERMINAL_TIMEOUT_MS'));
        $limits = TerminalPackages::limits();
        $this->assertSame(23456, $limits['timeout_ms'], 'The non-default cap must come from the cached configuration.');
        foreach ($limits as $name => $value) {
            if ($name === 'parser') {
                foreach ($value as $key => $setting) {
                    $this->assertSame($overrides['parser_'.$key], $setting, 'parser_'.$key);
                }

                continue;
            }
            $this->assertSame($overrides[$name], $value, $name);
        }
        foreach (TerminalPackages::config() as $name => $value) {
            $this->assertSame($overrides[$name], $value, $name);
        }
        foreach ($overrides as $name => $value) {
            $this->assertSame($value, $captured[$name] ?? null, $name.' must be captured by config/lab.php');
        }
    }

    public function test_terminal_runtime_readers_do_not_call_env_outside_the_configuration_file(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['TerminalPackages.php', 'TerminalRunner.php', 'TerminalFixture.php', 'TerminalParser.php'] as $name) {
            $calls = array_filter(token_get_all(file_get_contents($root.'/app/Lab/Terminal/'.$name)),
                static fn ($token): bool => is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'env');
            $this->assertSame([], array_values($calls), $name.' must read the captured config only.');
        }
    }

    public function test_the_existing_default_driver_and_capture_bounds_are_preserved(): void
    {
        $config = $this->terminalConfiguration();
        Container::getInstance()->instance('config', new Repository(['lab' => ['terminal' => $config]]));
        $this->assertSame(['timeout_ms' => 20000, 'poll_ms' => 25, 'max_bytes' => 65536, 'max_resize_probes' => 10,
            'max_command_bytes' => 128, 'max_requests' => 20, 'max_coverage_files' => 64,
            'max_coverage_bytes' => 16777216, 'max_functions' => 200000, 'max_startup_files' => 64,
            'parser' => TerminalPackages::DEFAULT_PARSER], TerminalPackages::limits());
        foreach (['max_packed_files' => 4096, 'max_packed_bytes' => 134217728, 'build_timeout_seconds' => 180,
            'capture_timeout_seconds' => 180.0, 'max_receipt_bytes' => 2097152] as $name => $value) {
            $this->assertSame($value, $config[$name] ?? null, $name);
        }
    }

    private function environment(array $values): void
    {
        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
        foreach ($values as $name => $value) {
            $repository->set('FLABS_TERMINAL_'.strtoupper($name), is_array($value) ? implode(',', $value) : (string) $value);
        }
        (new ReflectionProperty(Env::class, 'repository'))->setValue(null, $repository);
    }

    private function terminalConfiguration(): array
    {
        // Evaluate only this owned section. No unrelated config or secret is read.
        $tokens = token_get_all(file_get_contents(dirname(__DIR__, 2).'/config/lab.php'));
        $found = false;
        $depth = 0;
        $expression = '';
        foreach ($tokens as $token) {
            if (! $found) {
                $found = is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && $token[1] === "'terminal'";

                continue;
            }
            if ($depth === 0 && $expression === '') {
                if ($token !== '[') {
                    continue;
                }
            }
            if ($token === '[') {
                $depth++;
            } elseif ($token === ']') {
                $depth--;
            }
            $expression .= is_array($token) ? $token[1] : $token;
            if ($depth === 0) {
                return eval('return '.$expression.';');
            }
        }

        throw new RuntimeException('No terminal configuration section was found.');
    }
}
