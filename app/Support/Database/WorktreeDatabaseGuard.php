<?php

namespace App\Support\Database;

use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\ConfigurationUrlParser;
use Throwable;

/** An accidental-access boundary; Genie must separately withhold live credentials. */
final class WorktreeDatabaseGuard
{
    private readonly string $base;

    private readonly bool $primary;

    public function __construct(string $applicationBase)
    {
        $this->base = self::canonical($applicationBase) ?? throw new WorktreeDatabaseViolation('Cannot resolve the application base.');
        $this->primary = $this->isRegisteredPrimary();
    }

    public static function register(Application $app): void
    {
        // Capture the actual bootstrap base, before config/env can change paths.
        $guard = new self($app->basePath());
        $app->instance(self::class, $guard);
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($guard): void {
            $name = $app['config']->get('database.default');
            $guard->validate($app['config']->get('database.connections.'.$name, []));
        });

        // Extenders survive the framework provider's subsequent singleton bindings.
        // Install before RegisterProviders: a provider's register() can use DB too.
        $app->extend('db.factory', static fn ($factory, $app) => new GuardedConnectionFactory($app, $guard));
        $app->alias('db.factory', ConnectionFactory::class);
        $app->extend('db', static fn ($manager, $app) => new GuardedDatabaseManager($app, $app['db.factory'], $guard));
    }

    public function isPrimary(): bool
    {
        return $this->primary;
    }

    public function localDatabase(): string
    {
        return $this->base.'/storage/worktree.sqlite';
    }

    /** Return the effective URL-parsed config; never expose a URL/credential in errors. */
    public function validate(array|string $config, int $depth = 0): array
    {
        if ($this->primary) {
            return (new ConfigurationUrlParser)->parseConfiguration($config);
        }
        if ($depth > 4) {
            $this->refuse();
        }
        try {
            $config = (new ConfigurationUrlParser)->parseConfiguration($config);
        } catch (Throwable) {
            $this->refuse();
        }
        if (($config['driver'] ?? null) !== 'sqlite' || ! empty($config['pooled']) || ! empty($config['options']) || ! empty($config['pragmas'])) {
            $this->refuse();
        }
        $database = $config['database'] ?? null;
        if ($database !== ':memory:') {
            // Reject URI/relative/DSN syntax; SQLite's file: URI can reach anywhere.
            if (! is_string($database) || ! preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~', $database) || preg_match('~[?\x00]|(?:^|[/\\\\])\.\.(?:[/\\\\]|$)~', $database)) {
                $this->refuse();
            }
            $storage = self::canonical($this->base.'/storage');
            $path = self::canonical($database);
            if ($storage === null || ! self::inside($storage, $this->base) || $path === null || ! self::inside($path, $storage)) {
                $this->refuse();
            }
            // SQLite treats ':' as URI/ADS syntax outside the drive letter.
            $withoutDrive = preg_replace('~^[A-Za-z]:~', '', $database);
            if (str_contains($withoutDrive, ':') || (is_file($database) && (stat($database)['nlink'] ?? 1) > 1)) {
                $this->refuse();
            }
        }
        foreach (['read', 'write', 'direct'] as $type) {
            if (! isset($config[$type])) {
                continue;
            }
            if (! is_array($config[$type])) {
                $this->refuse();
            }
            $base = array_diff_key($config, array_flip(['read', 'write', 'direct']));
            foreach (array_is_list($config[$type]) ? $config[$type] : [$config[$type]] as $endpoint) {
                if (! is_array($endpoint)) {
                    $this->refuse();
                }
                $this->validate(array_replace($base, $endpoint), $depth + 1);
            }
        }

        return $config;
    }

    private function isRegisteredPrimary(): bool
    {
        // The envelope registry, not Git branch/CWD/APP_ENV, designates live code.
        // A standalone clone or missing registry is restricted, with no env bypass.
        for ($directory = $this->base; ; $directory = dirname($directory)) {
            $manifest = $directory.'/project.json';
            if (is_file($manifest)) {
                $registry = json_decode(file_get_contents($manifest), true);
                foreach (is_array($registry['repos'] ?? null) ? $registry['repos'] : [] as $repo) {
                    if (($repo['name'] ?? null) === 'fancy-labs' && ($repo['path'] ?? null) === 'repos/fancy-labs') {
                        return self::canonical($directory.'/repos/fancy-labs') === $this->base;
                    }
                }
            }
            if (dirname($directory) === $directory) {
                return false;
            }
        }
    }

    private static function canonical(string $path): ?string
    {
        clearstatcache(true);
        $resolved = realpath($path);
        if ($resolved === false && is_dir(dirname($path))) {
            $parent = realpath(dirname($path));
            $resolved = $parent === false ? false : $parent.'/'.basename($path);
        }
        if ($resolved === false) {
            return null;
        }
        $resolved = rtrim(str_replace('\\', '/', $resolved), '/');

        return PHP_OS_FAMILY === 'Windows' ? strtolower($resolved) : $resolved;
    }

    private static function inside(string $path, string $directory): bool
    {
        return str_starts_with($path, $directory.'/');
    }

    private function refuse(): never
    {
        // Do not print raw connection config: DSNs can contain usernames/passwords.
        throw new WorktreeDatabaseViolation('Worktree database access refused. Only :memory: or SQLite inside this application\'s own storage is allowed. Use php scripts/worktree-artisan.php; server/shared connections have no override.');
    }
}
