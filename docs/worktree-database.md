# Worktree databases

The live application is the canonical `repos/fancy-labs` path registered in the
envelope's `project.json`. The application resolves its own bootstrap base;
the shell directory, Git branch, `APP_ENV` and config cache cannot authorize a
different checkout. Without that registration a checkout is restricted too.

Every other checkout permits SQLite `:memory:` or an absolute file inside its
own canonical `storage` directory. Relative paths, shared files, SQLite URIs,
junctions escaping storage, server drivers, pooled connections and custom PDO
options/pragmas are refused. Inherited `DB_CONNECTION=pgsql` therefore fails
before providers run, even for `artisan list` or `config:clear`. There is no
allow-live flag. An unused server connection definition may remain in config;
trying to use it by name, `--database`, `DB::build`, reconnect or a factory fails.

Use the launcher for local work:

```sh
php scripts/worktree-artisan.php migrate
php scripts/worktree-artisan.php test
```

It clears all inherited `DB_*` variables and `FLABS_DB_DATABASE` in the process,
`$_SERVER` and `$_ENV`, pins SQLite to `storage/worktree.sqlite`, and creates that
file after the path check. The app still validates loaded/cached configuration
immediately after `LoadConfiguration` and checks each connection. A stale server
config cache must be removed from this checkout before using the launcher.
Do not point cache or storage paths at the primary checkout.

For `composer test` or another wrapper that invokes Artisan, start with an
isolated environment too: clear inherited database variables and explicitly set
`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` and an empty `DB_URL`. The suite's
`phpunit.xml` forces SQLite once Pest starts; Composer's earlier `config:clear`
also needs that safe environment.

This prevents accidental Laravel connections, including configuration changed
after boot and deferred PDO creation. It does not sandbox arbitrary PHP, SQL or
filesystem changes by a process with live credentials. Genie must enforce the
separate credential boundary: worktree processes receive no live database grants.
The guard has no environment bypass and makes no database repairs or migrations.
