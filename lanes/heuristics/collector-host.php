<?php

declare(strict_types=1);

// Finite loopback bridge to the installed PHP consumer. No lab application or environment file boots.
use FancyHeuristics\Http\Middleware\HandleHeuristicsCors;
use FancyHeuristics\Models\HeuristicsEvent;
use FancyHeuristics\Models\HeuristicsSession;
use FancyHeuristics\Services\EventCollector;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;

$job = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
ini_set('display_errors', 'stderr');
require $job['host'].'/vendor/autoload.php';
$container = new Container;
Container::setInstance($container);
$container->instance('config', new Repository(['heuristics' => require $job['host'].'/vendor/particle-academy/fancy-heuristics/config/heuristics.php']));
Facade::setFacadeApplication($container);
$database = $job['out'].'/analytics.sqlite';
if (file_exists($database)) {
    throw new RuntimeException('Existing private collector database is preserved.');
}
touch($database);
$capsule = new Capsule($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true]);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$container->instance('db', $capsule->getDatabaseManager());
$container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
$container->instance('validator', new Factory(new Translator(new ArrayLoader, 'en'), $container));
config(['heuristics.routes.cors.allowed_origins' => [$job['origin']]]);
foreach (glob($job['host'].'/vendor/particle-academy/fancy-heuristics/database/migrations/*.php') as $file) {
    (require $file)->up();
}
$installed = json_decode(file_get_contents($job['host'].'/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
$serverPackage = array_values(array_filter($installed['packages'] ?? $installed, fn ($p) => $p['name'] === 'particle-academy/fancy-heuristics'))[0] ?? [];
$requests = [];
$state = static fn (): array => ['events' => HeuristicsEvent::query()->orderBy('id')->get()->toArray(),
    'sessions' => HeuristicsSession::query()->orderBy('id')->get()->toArray(), 'requests' => $GLOBALS['requests'],
    'server' => array_intersect_key($GLOBALS['serverPackage'], array_flip(['name', 'version', 'source', 'dist']))];
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    throw new RuntimeException('Cannot bind the private collector bridge.');
}
stream_set_blocking($server, false);
stream_set_blocking(STDIN, false);
echo json_encode(['listening' => (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1)], JSON_THROW_ON_ERROR)."\n";
fflush(STDOUT);
try {
    $running = true;
    while ($running) {
        $read = [$server];
        $write = $except = [];
        if (stream_select($read, $write, $except, $job['poll_timeout']) === 0) {
            continue;
        }
        $client = stream_socket_accept($server, 0);
        if ($client === false) {
            usleep(10000);

            continue;
        }
        stream_set_blocking($client, true);
        stream_set_timeout($client, $job['poll_timeout']);
        try {
            $line = fgets($client, 8192);
            if ($line === false && feof($client)) {
                continue; // Browsers may open and abandon a speculative connection.
            }
            if (! is_string($line) || ! preg_match('~^(GET|POST|OPTIONS) (/[^ ]*) HTTP/1\.[01]\r\n$~D', $line, $match)) {
                throw new RuntimeException('Invalid bridge request line.');
            }
            [, $method, $path] = $match;
            $headers = [];
            $headerBytes = strlen($line);
            while (($line = fgets($client, 8192)) !== false && $line !== "\r\n") {
                $headerBytes += strlen($line);
                if ($headerBytes > $job['max_body_bytes'] || ! str_contains($line, ':')) {
                    throw new RuntimeException('Invalid bridge headers.');
                }
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }
            $length = (int) ($headers['content-length'] ?? 0);
            if ($length < 0 || $length > $job['max_body_bytes']) {
                throw new RuntimeException('Bridge body limit exceeded.');
            }
            $body = '';
            while (strlen($body) < $length && ! feof($client)) {
                $chunk = fread($client, $length - strlen($body));
                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException('Incomplete bridge body.');
                }
                $body .= $chunk;
            }
            if ($path === '/lab/state' && $method === 'GET') {
                $response = new JsonResponse($state());
            } elseif ($path === '/lab/shutdown' && $method === 'POST') {
                $running = false;
                $response = new JsonResponse(['closed' => true]);
            } else {
                $request = Request::create($path, $method, server: array_combine(array_map(fn ($key) => 'HTTP_'.strtoupper(str_replace('-', '_', $key)), array_keys($headers)), array_values($headers)), content: $body);
                $response = (new HandleHeuristicsCors)->handle($request, static function () use ($method, $path, $body): JsonResponse {
                    if ($method !== 'POST' || $path !== '/heuristics/collect') {
                        return new JsonResponse(['error' => 'unknown fixture endpoint'], 404);
                    }
                    $batch = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

                    return new JsonResponse((new EventCollector)->ingest($batch, public: true)->toResponse(), 202);
                });
                $requests[] = ['method' => $method, 'path' => $path, 'body' => $body, 'status' => $response->getStatusCode(),
                    'response' => json_decode($response->getContent(), true), 'origin' => $headers['origin'] ?? null];
            }
            $content = $response->getContent();
            fwrite($client, 'HTTP/1.1 '.$response->getStatusCode()." OK\r\nConnection: close\r\nContent-Length: ".strlen($content)."\r\n");
            foreach ($response->headers->all() as $name => $values) {
                foreach ($values as $value) {
                    fwrite($client, $name.': '.$value."\r\n");
                }
            }
            fwrite($client, "\r\n".$content);
        } finally {
            fclose($client);
        }
    }
} finally {
    fclose($server);
    file_put_contents($job['out'].'/collector-state.json', json_encode($state(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
