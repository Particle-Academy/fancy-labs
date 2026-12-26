<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real HTTP drivers; these controlled replies are not package certification evidence. */
final class LaravelHostDocumentationFindingsTest extends TestCase
{
    public static function packages(): array
    {
        return ['courses' => ['laravel-courses'], 'seo' => ['fancy-seo']];
    }

    #[DataProvider('packages')]
    public function test_live_driver_does_not_repeat_a_hard_coded_documentation_allegation(string $lane): void
    {
        $root = storage_path('framework/testing/host-doc-findings-'.bin2hex(random_bytes(5)));
        $package = $root.'/host/vendor/particle-academy/'.$lane;
        foreach ([$root.'/storage', $root.'/host/public', $package] as $dir) {
            File::ensureDirectoryExists($dir);
        }
        File::put($package.'/AGENTS.md', "Routes default to ['api']; configure the host's session authentication. Remove public/robots.txt to let the package route answer.\n");
        File::put($package.'/README.md', "Remove the starter kit's public/robots.txt to use the generated route.\n");
        File::put($root.'/host/public/robots.txt', "User-agent: *\nDisallow: /\n");
        File::put($root.'/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/robots.txt') {
    header('Content-Type: text/plain');
    echo "User-agent: *\nDisallow: /\n";
} else {
    header('Content-Type: application/json');
    $list = $path === '/api/courses/courses' && $_SERVER['REQUEST_METHOD'] === 'GET';
    echo json_encode(['data' => $list ? [] : ['id'=>1,'user_id'=>2,'slug'=>'controlled','title'=>'Controlled'],'valid'=>false,'controlled'=>true]);
}
PHP);
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($socket, $error);
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $root.'/router.php'], $root, KitProcessEnv::make(':memory:'), null, null);
        try {
            $server->start();
            $ready = false;
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline && $server->isRunning()) {
                $probe = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 0.1);
                if ($probe !== false) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                usleep(20_000);
            }
            $this->assertTrue($ready, $server->getErrorOutput());
            $doc = json_decode(File::get(base_path('lanes/laravel-host/'.$lane.'/scenarios.json')), true, flags: JSON_THROW_ON_ERROR);
            if ($lane === 'laravel-courses') {
                $db = new PDO('sqlite:'.$root.'/host.sqlite');
                $db->exec('CREATE TABLE users(id INTEGER,email TEXT); CREATE TABLE courses(id INTEGER,slug TEXT); CREATE TABLE enrollments(id INTEGER,user_id INTEGER,enrollable_id INTEGER); CREATE TABLE lessons(id INTEGER,slug TEXT); CREATE TABLE tests(id INTEGER,slug TEXT)');
                $q = $db->prepare('INSERT INTO users VALUES(?,?)');
                $q->execute([1, $doc['live']['victim_email']]);
                $q->execute([2, $doc['live']['learner_email']]);
                $q = $db->prepare('INSERT INTO courses VALUES(?,?)');
                $q->execute([1, $doc['live']['published_slug']]);
                $q->execute([2, $doc['live']['priced_slug']]);
                $q = $db->prepare('INSERT INTO lessons VALUES(1,?)');
                $q->execute(['live-lesson-one']);
                $q = $db->prepare('INSERT INTO tests VALUES(1,?)');
                $q->execute([$doc['live']['test_slug']]);
                unset($db, $q);
            }
            $out = $root.'/result.json';
            $job = ['base' => 'http://127.0.0.1:'.$port, 'storage' => $root.'/storage', 'host_dir' => $root.'/host', 'scenarios' => base_path('lanes/laravel-host/'.$lane.'/scenarios.json'), 'out' => $out];
            File::put($root.'/job.json', json_encode($job, JSON_THROW_ON_ERROR));
            $driver = new Process([PHP_BINARY, base_path('lanes/laravel-host/'.$lane.'/live.php'), $root.'/job.json'], base_path(), KitProcessEnv::make(':memory:'), null, 20);
            $driver->run();
            $this->assertSame(0, $driver->getExitCode(), $driver->getErrorOutput());
            $result = json_decode(File::get($out), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([], $result['errors']);
            $this->assertNotEmpty($lane === 'laravel-courses' ? $result['catalogue'] : $result['pages']);
            $this->assertSame([], $result['findings'], 'Documentation claims must not be invented independently of the package docs.');
        } finally {
            $server->stop(1);
            File::deleteDirectory($root);
        }
    }
}
