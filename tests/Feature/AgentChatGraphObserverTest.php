<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class AgentChatGraphObserverTest extends TestCase
{
    #[DataProvider('callPaths')]
    public function test_successful_sql_records_the_package_method_but_loading_and_other_queries_do_not(bool $closure): void
    {
        $root = storage_path('framework/testing/graph-observer-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root);
        $source = <<<'PHP'
<?php
namespace Prism\Graph\Storage;
final class PdoGraphStore {
    public function __construct(private \PDO $pdo) {}
    public function storeSource(): void { STORE_BODY }
    private function transaction(callable $work): void { $work(); }
}
PHP;
        $source = str_replace('STORE_BODY', $closure
            ? '$this->transaction(function (): void { $this->pdo->prepare(\'select 1\')->execute(); });'
            : '$this->pdo->prepare(\'select 1\')->execute();', $source);
        File::put($root.'/store.php', $source);
        $script = <<<'PHP'
<?php
require $argv[1];
require $argv[2];
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [App\Lab\AgentChat\GraphExecutionStatement::class, [$argv[3], 10000, 10, 64]]);
$store = new Prism\Graph\Storage\PdoGraphStore($pdo);
$pdo->prepare('select 2')->execute();
if (is_file($argv[3])) exit(11);
$store->storeSource();
$events = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($argv[3], FILE_IGNORE_NEW_LINES));
$rows = array_values(array_filter($events, static fn (array $event): bool => $event['method'] === 'storeSource'));
if (count($rows) !== 1) exit(14);
$row = $rows[0];
if ($row['method'] !== 'storeSource' || $row['class'] !== $store::class || $row['sha256'] !== hash_file('sha256', $argv[2])) exit(12);
if (str_contains(file_get_contents($argv[3]), 'select')) exit(13);
echo "observed one real store SQL operation; no SQL or arguments saved\n";
PHP;
        File::put($root.'/run.php', $script);
        try {
            $process = new Process([PHP_BINARY, $root.'/run.php', app_path('Lab/AgentChat/GraphExecutionStatement.php'), $root.'/store.php', $root.'/profile.ndjson']);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
            $events = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($root.'/profile.ndjson', FILE_IGNORE_NEW_LINES));
            $this->assertSame(1, count(array_filter($events, static fn (array $event): bool => $event['method'] === 'storeSource')));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public static function callPaths(): array
    {
        return ['direct SQL' => [false], 'SQL inside the store transaction closure' => [true]];
    }
}
