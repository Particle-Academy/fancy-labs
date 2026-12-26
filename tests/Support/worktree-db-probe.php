<?php

use Illuminate\Database\Connectors\ConnectorInterface;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

// Child process: every possible connector is a counter + isolated memory PDO.
// This probe never possesses or uses the parent's database credentials.
foreach (array_unique(array_merge(array_keys(getenv()), array_keys($_ENV), array_keys($_SERVER))) as $key) {
    if (str_starts_with(strtoupper($key), 'DB_') || in_array(strtoupper($key), ['FLABS_DB_DATABASE', 'APP_CONFIG_CACHE', 'LARAVEL_STORAGE_PATH', 'APP_BASE_PATH'], true)) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
}
require $argv[1].'/vendor/autoload.php';
$fixture = $argv[2];
$case = $argv[3];
$base = $fixture.(in_array($case, ['primary', 'case-normalized-primary'], true) ? '/repos/fancy-labs' : '/sandbox/worktree');
$set = function (string $key, string $value): void {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
};
$set('APP_ENV', $case === 'testing-env' ? 'testing' : 'production');
$set('DB_CONNECTION', 'sqlite');
$set('DB_DATABASE', ':memory:');
$pg = ['driver' => 'pgsql', 'host' => 'never.invalid', 'database' => 'flabs', 'username' => 'fixture', 'password' => 'secret-fixture'];
$local = ['driver' => 'sqlite', 'database' => ':memory:'];
if (in_array($case, ['inherited-flabs', 'inherited-workspace', 'testing-env', 'absolute-artisan', 'primary', 'case-normalized-primary', 'missing-registry'], true)) {
    $set('DB_CONNECTION', 'pgsql');
    $set('DB_DATABASE', $case === 'inherited-workspace' ? '01kex8dep28vm4awnsv3h8avd3' : 'flabs');
}
if ($case === 'missing-registry') {
    unlink($fixture.'/project.json');
}
if ($case === 'case-normalized-primary' && PHP_OS_FAMILY === 'Windows') {
    $base = strtoupper($base);
}
if ($case === 'url') {
    $set('DB_URL', 'postgres://fixture:secret-fixture@never.invalid/flabs');
}
if ($case === 'sqlserver-dsn') {
    $set('DB_URL', 'sqlsrv:Server=never.invalid;Database=flabs;UID=fixture;PWD=secret-fixture');
}
if ($case === 'owned-sqlite') {
    $set('DB_DATABASE', $base.'/storage/local.sqlite');
}
if ($case === 'default-sqlite') {
    foreach (['DB_CONNECTION', 'DB_DATABASE'] as $key) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
}
if ($case === 'shared-sqlite') {
    $set('DB_DATABASE', $fixture.'/repos/fancy-labs/storage/local.sqlite');
}
if ($case === 'relative-sqlite') {
    $set('DB_DATABASE', '../../repos/fancy-labs/storage/local.sqlite');
}
if ($case === 'sqlite-uri') {
    $set('DB_DATABASE', 'file:'.$fixture.'/repos/fancy-labs/storage/local.sqlite?mode=rw');
}
$links = [];
$makeLink = function (string $link, string $target) use (&$links): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $linkProcess = new Process(['cmd.exe', '/d', '/c', 'mklink', '/J', str_replace('/', '\\', $link), str_replace('/', '\\', $target)]);
        $linkProcess->mustRun();
    } else {
        symlink($target, $link);
    }
    $links[] = $link;
};
if (in_array($case, ['storage-junction', 'storage-root-junction', 'file-junction'], true)) {
    $link = $base.'/storage'.match ($case) {
        'file-junction' => '/shared', 'storage-root-junction' => '', default => '/framework/shared'
    };
    $target = $fixture.'/repos/fancy-labs/storage';
    if ($case === 'storage-root-junction') {
        unlink($base.'/storage/local.sqlite');
        rmdir($base.'/storage/framework');
        rmdir($base.'/storage');
    }
    $makeLink($link, $target);
    $set('DB_DATABASE', $link.'/local.sqlite');
}
$connectors = $extensions = 0;
$providers = false;
try {
    $app = require $base.'/bootstrap/app.php';
    if ($case === 'cached') {
        $cache = $base.'/bootstrap/cache/unsafe.php';
        file_put_contents($cache, '<?php return '.var_export(['database' => ['default' => 'pgsql', 'connections' => ['pgsql' => $pg]], 'app' => ['env' => 'testing']], true).';');
        $set('APP_CONFIG_CACHE', 'bootstrap/cache/unsafe.php');
    }
    $app->bootstrapWith([LoadEnvironmentVariables::class, LoadConfiguration::class]);
    $providers = true;
    $app->register(DatabaseServiceProvider::class);
    foreach (['sqlite', 'pgsql', 'mysql', 'mariadb', 'sqlsrv'] as $driver) {
        $app->instance('db.connector.'.$driver, new class($connectors) implements ConnectorInterface
        {
            public function __construct(private int &$count) {}

            public function connect(array $config): PDO
            {
                $this->count++;

                return new PDO('sqlite::memory:');
            }
        });
    }
    $db = $app['db'];
    $name = null;
    if (in_array($case, ['named', 'read-name', 'write-name', 'direct-name', 'extension', 'migration-option'], true)) {
        $app['config']->set('database.connections.secondary', $pg);
        $name = 'secondary'.match ($case) {
            'read-name' => '::read', 'write-name' => '::write', 'direct-name' => '::direct', default => ''
        };
        if ($case === 'extension') {
            $db->extend('secondary', function () use (&$extensions) {
                $extensions++;

                return new SQLiteConnection(new PDO('sqlite::memory:'));
            });
        }
    }
    if ($case === 'late-config') {
        $app['config']->set('database.connections.sqlite', $pg);
    }
    if ($case === 'reconnect') {
        $db->connection(); // Lazy, no connector yet.
        $app['config']->set('database.connections.sqlite', $pg);
        $db->reconnect();
    }
    if ($case === 'cached-return') {
        $db->connection();
        $app['config']->set('database.connections.sqlite', $pg);
    }
    if ($case === 'migration-option') {
        $repository = new DatabaseMigrationRepository($db, 'migrations');
        $migrator = new Migrator($repository, $db, new Filesystem, $app['events']);
        $command = new MigrateCommand($migrator, $app['events']);
        $command->setLaravel($app);
        $command->run(new ArrayInput(['--database' => 'secondary', '--force' => true]), new BufferedOutput);
    }
    if ($case === 'late-junction') {
        mkdir($base.'/storage/later');
        touch($base.'/storage/later/local.sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => $base.'/storage/later/local.sqlite']);
        $db->connection();
        unlink($base.'/storage/later/local.sqlite');
        rmdir($base.'/storage/later');
        $makeLink($base.'/storage/later', $fixture.'/repos/fancy-labs/storage');
    }
    if (in_array($case, ['read', 'read-list', 'write', 'direct', 'pooled', 'safe-read-write', 'sqlite-options', 'sqlite-pragmas', 'file-junction'], true)) {
        $config = $local;
        if ($case === 'safe-read-write') {
            $config += ['read' => $local, 'write' => $local];
        } elseif ($case === 'pooled') {
            $config += ['pooled' => true, 'direct' => $pg];
        } elseif ($case === 'sqlite-options') {
            $config['options'] = [PDO::ATTR_PERSISTENT => true];
        } elseif ($case === 'sqlite-pragmas') {
            $config['pragmas'] = ['journal_mode' => "WAL; ATTACH DATABASE 'outside' AS other"];
        } elseif ($case === 'file-junction') {
            $config['database'] = $base.'/storage/shared/local.sqlite';
        } else {
            $config[$case === 'read-list' ? 'read' : $case] = $case === 'read-list' ? [$local, $pg] : $pg;
        }
        $app['config']->set('database.connections.sqlite', $config);
    }
    $connection = match ($case) {
        'dynamic' => $db->build($pg),
        'dynamic-url' => $db->build($local + ['url' => 'postgres://fixture:secret-fixture@never.invalid/flabs']),
        'connect-using' => $db->connectUsing('dynamic', $pg),
        'factory' => $app['db.factory']->make($pg),
        default => $db->connection($name),
    };
    $connection->select('select 1');
    $output = ['database' => $connection->getDatabaseName()];
    $exit = 0;
} catch (Throwable $error) {
    $output = ['error' => get_class($error), 'message' => $error->getMessage(), 'cached' => isset($app) && $app->bound('config_loaded_from_cache') && $app['config_loaded_from_cache']];
    $exit = get_class($error) === 'App\\Support\\Database\\WorktreeDatabaseViolation' ? 23 : 24;
}
// Junction removal belongs to this probe, before PHPUnit's recursive fixture cleanup.
foreach (array_reverse($links) as $link) {
    rmdir($link);
}
echo json_encode($output + compact('connectors', 'extensions', 'providers'));
exit($exit);
